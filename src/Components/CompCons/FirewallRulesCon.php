<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons;

use FernleafSystems\Utilities\Logic\ExecOnce;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\{
	CompiledStore,
	Compiler,
	Inspector,
	Outcome,
	PathNormaliser,
	Reports\Sender,
	RuleSetClient,
	RuleSetStore,
	Schema,
	SelfTest,
	VisitorLevel
};
use FernleafSystems\Wordpress\Plugin\Shield\Crons\PluginCronsConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Events\StatsWriter;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Rules\Responses\FirewallRulesResponse;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\SignedFiles\SignedFileRefused;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\SignedFiles\TrustedKeys;
use FernleafSystems\Wordpress\Services\Services;
use Kanopi\Crs\CrsConfig;

/**
 * The firewall rules: keeps the signed rule set fresh and compiled on the hourly cron, and inspects requests.
 *
 * Everything slow happens on the cron. A request with something to inspect reads one compiled file and runs the
 * engine; a request with nothing to inspect costs nothing.
 */
class FirewallRulesCon {

	use ExecOnce;
	use PluginControllerConsumer;
	use PluginCronsConsumer;

	/**
	 * The request headers the rules see, by the `$_SERVER` key PHP gives each.
	 */
	private const HEADERS = [
		'Host'              => 'HTTP_HOST',
		'User-Agent'        => 'HTTP_USER_AGENT',
		'Referer'           => 'HTTP_REFERER',
		'Accept'            => 'HTTP_ACCEPT',
		'Accept-Charset'    => 'HTTP_ACCEPT_CHARSET',
		'Accept-Encoding'   => 'HTTP_ACCEPT_ENCODING',
		'Accept-Language'   => 'HTTP_ACCEPT_LANGUAGE',
		'Connection'        => 'HTTP_CONNECTION',
		'Content-Encoding'  => 'HTTP_CONTENT_ENCODING',
		'Content-Length'    => 'CONTENT_LENGTH',
		'Content-Type'      => 'CONTENT_TYPE',
		'Expect'            => 'HTTP_EXPECT',
		'Origin'            => 'HTTP_ORIGIN',
		'Range'             => 'HTTP_RANGE',
		'Request-Range'     => 'HTTP_REQUEST_RANGE',
		'Transfer-Encoding' => 'HTTP_TRANSFER_ENCODING',
	];

	private const MAX_COUNTED_RULES = 10;

	private ?Outcome $outcome = null;

	private bool $inspected = false;

	private ?string $jsonBody = null;

	/**
	 * A change to the site's overrides or allows is compiled as it's saved. That runs inside the save, before its
	 * values are gathered to store, so the save itself stores the compiled set's state. Reports switched on in a save
	 * start from the next whole day.
	 */
	protected function run() {
		$this->setupCronHooks();
		add_action( self::con()->prefix( 'pre_options_store' ), function () :void {
			$opts = self::con()->opts;
			if ( $opts->optChanged( 'fw_rule_overrides' ) || $opts->optChanged( 'fw_rule_allows' ) ) {
				$this->compileAndWrite();
			}
			if ( $opts->optChanged( 'fw_rules_reports' ) && $this->reportsEnabled() ) {
				( new Sender() )->passOverToday();
			}
		} );
	}

	public function isEnabled() :bool {
		return self::con()->opts->optIs( 'fw_rules_enabled', 'Y' );
	}

	/**
	 * The site's own consent to the daily reports, separate from the plugin's usage data. A false positive the admin
	 * ticks is sent whatever this says.
	 */
	public function reportsEnabled() :bool {
		return self::con()->opts->optIs( 'fw_rules_reports', 'Y' );
	}

	public function runHourlyCron() {
		$online = is_main_network() && !( new TrustedKeys( Schema::PRODUCTION_KEYS ) )->isEmpty();
		if ( $this->isEnabled() ) {
			if ( $online && $this->canUseDownloads() ) {
				$this->download();
			}
			$this->compileAndStore();
		}
		// Also while the firewall rules are off: the reports say so, along with any changes the site made.
		if ( $online ) {
			( new Sender() )->run();
		}
	}

	/**
	 * Rule updates are used only once this site has shown it can check their signatures.
	 */
	private function canUseDownloads() :bool {
		return ( new SelfTest() )->passes();
	}

	public function download() :void {
		$envelope = ( new RuleSetClient() )->fetch( self::con()->cfg->version() );
		if ( $envelope !== null ) {
			try {
				( new RuleSetStore() )->storeDownload( $envelope );
			}
			catch ( SignedFileRefused $e ) {
				// A refused set is never used: the site keeps the one it has.
			}
		}
		$opts = self::con()->opts;
		$state = $opts->optGet( 'fw_rules_state' );
		$state[ 'last_download_at' ] = Services::Request()->ts();
		$opts->optSet( 'fw_rules_state', $state )->store();
	}

	public function compileAndStore() :?array {
		$compiled = $this->compileAndWrite();
		self::con()->opts->store();
		return $compiled;
	}

	private function compileAndWrite() :?array {
		$compiled = $this->compile();
		if ( $compiled !== null ) {
			( new CompiledStore() )->write( $compiled );
		}
		return $compiled;
	}

	/**
	 * The first compile after the upgrade, on the cron or on a request, carries the old firewall's settings over first,
	 * so no request runs the rules without them.
	 */
	public function compile() :?array {
		$this->carryOverOldFirewall();
		$set = ( new RuleSetStore() )->current();
		if ( $set === null ) {
			return null;
		}
		$con = self::con();
		return ( new Compiler() )->compile(
			$set,
			$con->opts->optGet( 'fw_rule_overrides' ),
			$con->opts->optGet( 'fw_rule_allows' ),
			$con->caps->hasCap( 'firewall_rules_pro' )
		);
	}

	/**
	 * Carries the old firewall's whitelisted parameters over, once: each page and parameter becomes an allow for every
	 * rule, matched as the old firewall did. They're the site's own fixes for requests that were wrongly blocked, and
	 * the same requests would be blocked again. Nothing else carries over: every rule starts with our action for it.
	 */
	private function carryOverOldFirewall() :void {
		$opts = self::con()->opts;
		$state = $opts->optGet( 'fw_rules_state' );
		if ( !empty( $state[ 'migrated' ] ) ) {
			return;
		}

		$allows = $opts->optGet( 'fw_rule_allows' );
		foreach ( self::con()->comps->opts_lookup->getFirewallParametersWhitelist() as $page => $params ) {
			foreach ( $params as $param ) {
				if ( $param !== '' ) {
					$allows[] = [
						'rule'   => 0,
						'path'   => (string)$page,
						'param'  => $param,
						'legacy' => true,
					];
				}
			}
		}

		$state[ 'migrated' ] = Services::Request()->ts();
		$opts->optSet( 'fw_rule_allows', $allows )
			 ->optSet( 'fw_rules_state', $state );
	}

	/**
	 * Whether the request carries anything the rules inspect: query or form arguments, or a JSON body.
	 */
	public function requestHasSomethingToInspect() :bool {
		return !empty( $_GET ) || !empty( $_POST ) || $this->jsonBody() !== '';
	}

	/**
	 * Whether a firewall rule matched this request. A match is recorded as condition meta, which the response, the
	 * block page and the email alert read.
	 */
	public function inspectAndRecord() :bool {
		$outcome = $this->inspect();
		$matched = $outcome !== null && $outcome->action !== '';
		if ( $matched ) {
			$this->recordMeta( $outcome );
		}
		return $matched;
	}

	/**
	 * Inspects this request once. A missing compiled set is rebuilt straight away from the stored rule set and the
	 * site's settings, so a cleaned cache never drops the site's allows or the kill switch.
	 */
	private function inspect() :?Outcome {
		if ( !$this->inspected ) {
			$this->inspected = true;
			$compiled = ( new CompiledStore() )->read() ?? $this->compileAndStore();
			if ( $compiled !== null ) {
				try {
					$this->outcome = ( new Inspector( $compiled, [ VisitorLevel::class, 'current' ] ) )->inspect( $this->requestFacts() );
				}
				catch ( \Throwable $e ) {
					$this->outcome = null;
				}
				if ( $this->outcome !== null && !empty( $this->outcome->hits ) ) {
					do_action( StatsWriter::ACTION_ADD, self::counterKeys( $this->outcome ) );
				}
			}
		}
		return $this->outcome;
	}

	/**
	 * The event-stat keys that count each rule this request hit, `fwr:<rule>:<action taken>:<visitor level>`, for at most
	 * the 10 strongest rules. Most Log hits aren't written to the activity log, so these counters are their record.
	 *
	 * @return string[]
	 */
	public static function counterKeys( Outcome $outcome ) :array {
		return \array_map(
			fn( array $hit ) => \sprintf( 'fwr:%d:%s:%s', $hit[ 'id' ], $hit[ 'action' ], $outcome->level ),
			\array_slice( $outcome->hits, 0, self::MAX_COUNTED_RULES )
		);
	}

	/**
	 * REST requests are inspected once WordPress has authenticated them, because Application Password requests look
	 * anonymous until then. This runs after WordPress's own cookie check, which treats a cookie sent without a REST
	 * nonce as anonymous, and before any endpoint callback.
	 */
	public function inspectRestOnceAuthenticated() :void {
		add_filter( 'rest_authentication_errors', function ( $result ) {
			if ( $this->inspectAndRecord() ) {
				( new FirewallRulesResponse() )
					->setThisRequest( self::con()->this_req )
					->execResponse();
			}
			return $result;
		}, 101 );
	}

	/**
	 * Only WordPress's front controller serves REST requests. A request to any other script, such as admin-ajax.php,
	 * is inspected straight away, whatever it carries, since WordPress never authenticates it for REST. On the front
	 * controller, a request is REST as WordPress routes it: a `rest_route` argument, or a path that is the REST prefix
	 * or under it. A page whose path only starts with the same letters, such as `/wp-jsonx`, is not, and is inspected
	 * straight away.
	 */
	public function isRestRequest() :bool {
		$script = \is_string( $_SERVER[ 'SCRIPT_NAME' ] ?? null ) ? $_SERVER[ 'SCRIPT_NAME' ] : '';
		if ( is_admin() || \basename( $script ) !== 'index.php' ) {
			return false;
		}
		if ( !empty( $_REQUEST[ 'rest_route' ] ) ) {
			return true;
		}
		// Without pretty permalinks the REST address is `/?rest_route=`, with no path of its own.
		$prefix = \trim( (string)\wp_parse_url( get_rest_url(), \PHP_URL_PATH ), '/' );
		$path = \trim( (string)self::con()->this_req->path, '/' );
		return $prefix !== '' && ( $path === $prefix || \str_starts_with( $path, $prefix.'/' ) );
	}

	private function normalisedPath() :string {
		return PathNormaliser::normalise(
			(string)self::con()->this_req->path,
			\is_string( $_REQUEST[ 'action' ] ?? null ) ? $_REQUEST[ 'action' ] : '',
			$this->isRestRequest() ? (string)Services::Rest()->getRoute() : '',
			(string)\wp_parse_url( \site_url(), \PHP_URL_PATH )
		);
	}

	/**
	 * The outcome as condition meta, in the fields the block page, the email alert and the firewall events read.
	 */
	private function recordMeta( Outcome $outcome ) :void {
		$top = $outcome->hits[ 0 ];
		$meta = self::con()->rules->getConditionMeta();
		$meta->match_name = $top[ 'name' ];
		$meta->match_pattern = \substr( $top[ 'excerpt' ], 0, 200 );
		// The field it matched in, which can be deeper than the argument an allow names.
		$meta->match_request_param = $top[ 'param' ] !== '' ? Inspector::argFromVar( $top[ 'var' ] ) : $top[ 'var' ];
		$meta->fw_arg = $top[ 'param' ];
		$meta->match_request_value = \substr( $top[ 'value' ] !== '' ? $top[ 'value' ] : $top[ 'excerpt' ], 0, 200 );
		$meta->match_category = $top[ 'family' ];
		$meta->match_type = 'crs';
		$meta->fw_rule_id = $top[ 'id' ];
		$meta->fw_action = $outcome->action;
		$meta->fw_level = $outcome->level;
		$meta->fw_path = $this->normalisedPath();
		$meta->fw_others = \implode( ',', \array_slice( \array_column( \array_slice( $outcome->hits, 1 ), 'id' ), 0, 5 ) );
	}

	/**
	 * The request as the engine reads it. WordPress adds slashes to query and form values before `init`, so they're
	 * removed again here: the rules must see what the visitor sent.
	 *
	 * The standard request headers are passed, as some rules act on one that's missing, such as a POST without a
	 * Content-Length. Headers a proxy or host adds, such as one repeating the URL, are left out, and so are cookies
	 * and credentials, which must never appear in what a rule records.
	 */
	private function requestFacts() :array {
		$req = self::con()->this_req;
		$body = $this->jsonBody();
		$headers = [];
		foreach ( self::HEADERS as $name => $key ) {
			if ( \is_string( $_SERVER[ $key ] ?? null ) && $_SERVER[ $key ] !== '' ) {
				$headers[ $name ] = $_SERVER[ $key ];
			}
		}
		$query = \is_string( $_SERVER[ 'QUERY_STRING' ] ?? null ) ? $_SERVER[ 'QUERY_STRING' ] : '';
		$uri = \is_string( $_SERVER[ 'REQUEST_URI' ] ?? null ) ? $_SERVER[ 'REQUEST_URI' ] : (string)$req->path;
		return [
			'method'         => \strtoupper( (string)$req->method ),
			'uri'            => $uri,
			'query'          => $query,
			'path'           => $this->normalisedPath(),
			'args_get'       => wp_unslash( $_GET ),
			'args_post'      => wp_unslash( $_POST ),
			'headers'        => $headers,
			'body'           => $body,
			'body_processor' => $body === '' ? null : 'JSON',
			'ip'             => (string)$req->ip,
		];
	}

	private function jsonBody() :string {
		if ( $this->jsonBody === null ) {
			$this->jsonBody = '';
			$type = \is_string( $_SERVER[ 'CONTENT_TYPE' ] ?? null ) ? \strtolower( $_SERVER[ 'CONTENT_TYPE' ] ) : '';
			if ( \str_contains( $type, 'json' ) ) {
				// One byte over the engine's limit, so the engine sees an oversized body as oversized, not as broken JSON.
				$body = \file_get_contents( 'php://input', false, null, 0, CrsConfig::DEFAULT_MAX_REQUEST_BODY_BYTES + 1 );
				$this->jsonBody = \is_string( $body ) ? \trim( $body ) : '';
			}
		}
		return $this->jsonBody;
	}
}
