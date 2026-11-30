<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Search\SearchResultsList;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Search\SearchRanker;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;

/**
 * What search can find outside Configure: Shield's pages and tools, integrations with other plugins, and links
 * elsewhere; and the IP addresses Shield knows that match what's typed.
 *
 * @phpstan-import-type SearchDestination from SearchRanker
 * @phpstan-import-type SearchListResult from SearchResultsList
 * @phpstan-import-type IpAction from IpLookupAnswer
 */
class SelectSearchData {

	use PluginControllerConsumer;

	public const IP_LIMIT = 10;

	/**
	 * @param string|null $mode only the pages listed under this part of Shield's menu, or every page
	 * @return list<SearchDestination>
	 */
	public function pageDestinations( ?string $mode = null ) :array {
		$destinations = [];
		foreach ( StaticToolDefinitions::forSearch() as $definition ) {
			if ( $mode === null || \in_array( $mode, $definition[ 'modes' ], true ) ) {
				$destinations[] = $this->destination(
					'page:'.$definition[ 'id' ],
					'page',
					$this->toolSearchText( $definition ),
					(string)( $definition[ 'search_tokens' ] ?? '' ),
					$definition[ 'id' ] === 'tool_guidedsetup'
						? self::con()->plugin_urls->setupGuide()
						: self::con()->plugin_urls->adminTopNav( $definition[ 'nav' ], $definition[ 'subnav' ] )
				);
			}
		}
		return $destinations;
	}

	/**
	 * Each plugin Shield checks forms for. MainWP has a setting of its own, which search finds in Configure.
	 * @return list<SearchDestination>
	 */
	public function integrationDestinations() :array {
		$con = self::con();
		$destinations = [];
		foreach ( [
			'user_form_providers' => 'integration login form bots',
			'form_spam_providers' => 'contact integration form forms spam',
		] as $optionKey => $words ) {
			foreach ( $con->opts->optDef( $optionKey )[ 'value_options' ] as $item ) {
				$destinations[] = $this->destination(
					'integration:'.$item[ 'value_key' ],
					'integration',
					/* translators: %s: name of another plugin */
					sprintf( __( 'Integration with %s', 'wp-simple-firewall' ), $item[ 'text' ] ),
					$words,
					$con->plugin_urls->cfgForOpt( $optionKey )
				);
			}
		}
		return $destinations;
	}

	/**
	 * @return list<SearchDestination>
	 */
	public function linkDestinations() :array {
		$links = new ExternalLinks();
		$name = self::con()->labels->Name;
		$destinations = [];
		foreach ( [
			[ 'external_helpdesk', __( 'Helpdesk and Knowledge Base', 'wp-simple-firewall' ), ExternalLinks::HELPDESK, 'help docs helpdesk support knowledge base doc' ],
			/* translators: %s: plugin name */
			[ 'external_getshieldhome', sprintf( __( '%s Home Page', 'wp-simple-firewall' ), $name ), ExternalLinks::HOME, 'homepage home website site' ],
			/* translators: %s: plugin name */
			[ 'external_gopro', sprintf( __( 'Get %s!', 'wp-simple-firewall' ), $name ), ExternalLinks::GOPRO, 'pro premium upgrade' ],
			/* translators: %s: plugin name */
			[ 'external_trial', sprintf( __( '%s Free Trial', 'wp-simple-firewall' ), $name ), ExternalLinks::FREE_TRIAL, 'pro premium free trial' ],
			[ 'external_review', __( 'Leave A Review', 'wp-simple-firewall' ), ExternalLinks::REVIEW, 'review reviews stars' ],
			[ 'external_testimonials', __( 'Read Customer Testimonials', 'wp-simple-firewall' ), ExternalLinks::TESTIMONIALS, 'review reviews testimonial testimonials' ],
			[ 'external_crowdsec', __( 'CrowdSec Home', 'wp-simple-firewall' ), ExternalLinks::CROWDSEC, 'crowdsec' ],
		] as [ $id, $label, $link, $words ] ) {
			$destinations[] = $this->destination( 'link:'.$id, 'link', $label, $words, $links->url( $link ), true );
		}
		return $destinations;
	}

	/**
	 * What search knows of the IP addresses typed, each opening its analysis. A whole address is answered, blocked
	 * or not, whether or not Shield has a record of it; part of one finds at most IP_LIMIT recorded addresses that
	 * contain it.
	 * @return list<SearchListResult>
	 */
	public function ipResults( string $search ) :array {
		$search = \strtolower( \trim( sanitize_text_field( $search ) ) );
		$answer = ( new IpLookupAnswer() )->forSearch( $search );
		if ( $answer !== null ) {
			return [
				$this->ipResult(
					$answer[ 'ip' ],
					$answer[ 'detail' ],
					$answer[ 'status' ],
					[ $answer[ 'is_blocked' ] ? 'is-blocked' : 'is-not-blocked' ],
					$answer[ 'unblock' ]
				),
			];
		}
		return \array_map(
			fn( string $ip ) :array => $this->ipResult( $ip ),
			( new IpLookupSearch() )->findMatchingIps( $search, self::IP_LIMIT )
		);
	}

	/**
	 * @param list<string> $classes
	 * @param ?IpAction    $action
	 * @return SearchListResult
	 */
	private function ipResult( string $ip, string $summary = '', string $value = '', array $classes = [], ?array $action = null ) :array {
		return [
			'label'       => $ip,
			'type_label'  => '',
			'path'        => '',
			'summary'     => $summary,
			'value'       => $value,
			'is_pro_only' => false,
			'href'        => self::con()->plugin_urls->ipAnalysis( $ip ),
			'is_external' => false,
			'classes'     => \array_merge( [ 'offcanvas_ip_analysis' ], $classes ),
			'attributes'  => [ 'data-ip' => $ip ],
			'action'      => $action,
		];
	}

	/**
	 * @return SearchDestination
	 */
	private function destination( string $id, string $kind, string $label, string $words, string $href, bool $isExternal = false ) :array {
		return [
			'id'           => $id,
			'kind'         => $kind,
			'weight_class' => 'normal',
			'label'        => $label,
			'context'      => '',
			'summary'      => '',
			'body'         => $words,
			'configure'    => null,
			'link'         => [
				'href'        => $href,
				'is_external' => $isExternal,
			],
		];
	}

	/**
	 * @param array{id:string,title:string,search_text?:string} $definition
	 */
	private function toolSearchText( array $definition ) :string {
		if ( $definition[ 'id' ] === 'tool_license' ) {
			/* translators: %s: plugin name */
			return sprintf( __( 'Activate %s License', 'wp-simple-firewall' ), self::con()->labels->Name );
		}
		return (string)( $definition[ 'search_text' ] ?? $definition[ 'title' ] );
	}
}
