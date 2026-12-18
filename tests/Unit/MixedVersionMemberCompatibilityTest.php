<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

class MixedVersionMemberCompatibilityTest extends TestCase {

	public function testBotTrack404PriorityDoesNotRequireV22HookTimingsConstant() :void {
		$output = $this->runPhp( <<<'PHP'
namespace FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin {
	class HookTimings {
		public const INIT_DEFAULT_RULES_HOOK = -2000;
	}
}

namespace {
	require 'vendor/autoload.php';

	$rule = new \FernleafSystems\Wordpress\Plugin\Shield\Rules\Build\Core\BotTrack404();
	$method = new \ReflectionMethod( $rule, 'getWpHookPriority' );
	$method->setAccessible( true );
	echo $method->invoke( $rule );
}
PHP
		);

		$this->assertSame( '1001', \trim( $output ) );
	}

	public function testRestApiRuleConditionsDoNotRequireV22RequestRestRouteMethod() :void {
		$output = $this->runPhp( <<<'PHP'
namespace {
	function is_ssl() {
		return false;
	}
}

namespace FernleafSystems\Wordpress\Plugin\Shield\Request {
	class ThisRequest {
		public object $request;
		public string $path = 'wp-json/shield/v1/probe';
		public bool $wp_is_permalinks_enabled = true;
		public string $rest_api_root = 'http://example.test/wp-json/';
	}
}

namespace {
	require 'vendor/autoload.php';

	$request = new \FernleafSystems\Wordpress\Plugin\Shield\Request\ThisRequest();
	$request->request = (object)[
		'server' => [
			'HTTP_HOST' => 'example.test',
		],
		'query'  => [],
	];

	$condition = new class() extends \FernleafSystems\Wordpress\Plugin\Shield\Rules\Conditions\BaseRequestToRestAPI {
		public function route() :string {
			return $this->getRestRoute();
		}
	};

	echo $condition->setThisRequest( $request )->route();
}
PHP
		);

		$this->assertSame( 'shield/v1/probe', \trim( $output ) );
	}

	public function testReportingCorrectionsDoNotRequireV224ReportFrequencyInfoMethod() :void {
		$output = $this->runPhp( <<<'PHP'
namespace FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts {
	class ReportFrequency {
		public static function normaliseLegacy( $value ) {
			return $value === 'hourly' ? 'daily' : $value;
		}
	}
}

namespace FernleafSystems\Wordpress\Plugin\Shield\Controller {
	class Controller {
		public object $opts;
	}
}

namespace {
	require 'vendor/autoload.php';

	$opts = new class() {
		public array $values = [
			'frequency_alert' => 'hourly',
			'frequency_info'  => 'monthly',
		];

		public function optGet( string $key ) {
			return $this->values[ $key ];
		}

		public function optSet( string $key, $value ) :self {
			$this->values[ $key ] = $value;
			return $this;
		}
	};
	$con = new \FernleafSystems\Wordpress\Plugin\Shield\Controller\Controller();
	$con->opts = $opts;

	function shield_security_get_plugin() {
		return new class() {
			public function getController() {
				return $GLOBALS[ 'con' ];
			}
		};
	}

	$corrections = new \FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts\OptionsCorrections();
	$method = new \ReflectionMethod( $corrections, 'reporting' );
	$method->setAccessible( true );
	$method->invoke( $corrections );
	echo \json_encode( $opts->values );
}
PHP
		);

		$this->assertSame(
			[
				'frequency_alert' => 'daily',
				'frequency_info'  => 'monthly',
			],
			\json_decode( \trim( $output ), true )
		);
	}

	public function testAlertHooksCanLoadWithThePreviousReportCoordinator() :void {
		$this->runPhp( <<<'PHP'
namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Reporting {
	class AutoReportCoordinator {
		public function run() :void {}
	}
}

namespace {
	require 'vendor/autoload.php';

	$controller = new class extends \FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Reporting\ReportingController {
		protected function setupCronHooks() {}

		public function register() :void {
			$this->run();
		}
	};
	$controller->register();
	$legacy = new \FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\InstantAlerts\Handlers\AlertHandlerVulnerabilities();
	$legacy->collectScanResultAlerts();
}
PHP
		);
	}

	public function testScanTableUsesThePreviousScopeResolverDuringAnUpgrade() :void {
		$output = $this->runPhp( <<<'PHP'
namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Retrieve {
	class ScanResultsScopeResolver {
		public const SCOPE_TYPE_WORDPRESS = 'wordpress';
		public const SCOPE_TYPE_MALWARE = 'malware';
		public const SCOPE_TYPE_PLUGIN = 'plugin';
		public const SCOPE_TYPE_THEME = 'theme';

		public function normalizeActionScope( string $type, string $file ) :array {
			$type = \strtolower( \trim( $type ) );
			return [ 'type' => $type, 'file' => $type === 'malware' ? 'malware' : $file ];
		}
	}
}

namespace {
	function esc_sql( string $value ) :string {
		return $value;
	}

	require 'vendor/autoload.php';

	$table = new class extends \FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\LoadData\Scans\BuildScanTableData {
		public function filters( string $type, string $file ) :array {
			$this->type = $type;
			$this->file = $file;
			$this->table_data = [ 'order' => [], 'columns' => [] ];
			$loader = $this->getRecordsLoader();
			return [ $loader->malwareOnly, $loader->custom_record_retriever_wheres ];
		}
	};
	echo \json_encode( [
		$table->filters( ' MALWARE ', 'ignored' ),
		$table->filters( 'plugin', 'malware' ),
	] );
}
PHP
		);

		$this->assertSame( [
			[ true, [ "`rim`.`meta_key`='is_mal'", "`rim`.`meta_value`=1" ] ],
			[ false, [ "`ri`.`item_type`='f'", "`rim`.`meta_key`='ptg_slug'", "`rim`.`meta_value`='malware'" ] ],
		], \json_decode( $output, true ) );
	}

	private function runPhp( string $code ) :string {
		$process = new Process( [ \PHP_BINARY, '-r', $code ], $this->projectRoot() );
		$process->run();

		$this->assertSame(
			0,
			$process->getExitCode(),
			"Subprocess failed.\nSTDOUT:\n".$process->getOutput()."\nSTDERR:\n".$process->getErrorOutput()
		);

		return $process->getOutput();
	}

	private function projectRoot() :string {
		return \str_replace( '\\', '/', \dirname( __DIR__, 2 ) );
	}
}
