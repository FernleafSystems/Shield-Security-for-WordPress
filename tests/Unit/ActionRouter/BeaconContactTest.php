<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules;

if ( !\function_exists( __NAMESPACE__.'\\shield_security_get_plugin' ) ) {
	function shield_security_get_plugin() {
		return \FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\PluginStore::$plugin;
	}
}

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\ActionRouter;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\{
	ActionData,
	Actions\BeaconContact
};
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Controller;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\{
	PluginControllerInstaller,
	ServicesState
};
use FernleafSystems\Wordpress\Services\Core\Users;

class BeaconContactTest extends BaseUnitTest {

	private const FORM = [
		'email'   => 'owner+support@example.org',
		'subject' => 'Trouble signing in',
		'message' => "C:\\site\\index.php\n<code>https://example.org/a%2Fb?x=1&y=2</code>",
	];

	private array $servicesSnapshot = [];
	private bool $optedIn = true;

	protected function setUp() :void {
		parent::setUp();
		// A real constant would survive this test in the same worker.
		\Patchwork\redefine( 'defined', fn( string $name ) => $name === 'SHIELD_BEACON_DOCS_ORIGIN' ? $this->optedIn : \Patchwork\relay() );
		$this->servicesSnapshot = ServicesState::snapshot();
		$users = $this->createStub( Users::class );
		$users->method( 'isUserLoggedIn' )->willReturn( true );
		$users->method( 'getCurrentWpUser' )->willReturn( (object)[ 'ID' => 1 ] );
		ServicesState::installItems( [ 'service_wpusers' => $users ] );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'is_email' )->alias( static fn( string $email ) => \filter_var( $email, \FILTER_VALIDATE_EMAIL ) );
	}

	protected function tearDown() :void {
		PluginControllerInstaller::reset();
		ServicesState::restore( $this->servicesSnapshot );
		parent::tearDown();
	}

	public function test_contact_requires_opt_in_and_a_non_white_label_premium_site() :void {
		Functions\expect( 'wp_mail' )->never();
		$this->optedIn = false;
		$this->assertFalse( $this->submit() );
		$this->optedIn = true;
		$this->assertFalse( $this->submit( premium: false ) );
		$this->assertFalse( $this->submit( whiteLabel: true ) );
	}

	public function test_contact_rejects_extra_recipients_and_header_breaks() :void {
		Functions\expect( 'wp_mail' )->never();
		$this->assertFalse( $this->submit( [ 'email' => 'owner@example.org,other@example.org' ] ) );
		$this->assertFalse( $this->submit( [ 'email' => "owner@example.org\r\nBcc: other@example.org" ] ) );
		$this->assertFalse( $this->submit( [ 'subject' => "Help\r\nCc: other@example.org" ] ) );
	}

	public function test_premium_admin_can_retry_while_pin_locked_and_only_mailer_acceptance_succeeds() :void {
		Functions\expect( 'wp_mail' )->times( 4 )->with(
			'support@getshieldsecurity.com', self::FORM[ 'subject' ], self::FORM[ 'message' ],
			[ 'Reply-To: '.self::FORM[ 'email' ], 'Content-Type: text/plain; charset=UTF-8' ]
		)->andReturn( false, 1, true, true );

		$this->assertFalse( $this->submit( locked: true ) );
		$this->assertFalse( $this->submit( locked: true ), 'Only a boolean true confirms mailer acceptance.' );
		$this->assertTrue( $this->submit( locked: true ) );
		$this->assertTrue( $this->submit() );
	}

	private function submit( array $fields = [], bool $premium = true, bool $whiteLabel = false, bool $locked = false ) :bool {
		$controller = new class( $premium ) extends Controller {
			public function __construct( private bool $premium ) {
			}

			public function isPremiumActive() :bool {
				return $this->premium;
			}
		};
		$controller->cfg = (object)[ 'properties' => [ 'base_permissions' => 'manage_options' ] ];
		$controller->this_req = (object)[
			'request_bypasses_all_restrictions' => false,
			'is_ip_blocked'                     => false,
			'is_security_admin'                 => !$locked,
		];
		$controller->labels = (object)[ 'is_whitelabelled' => $whiteLabel ];
		PluginControllerInstaller::install( $controller );

		$action = new BeaconContact( [ ActionData::FIELD_FORM => $fields + self::FORM ] );
		$action->process();
		return $action->response()->payload()[ 'success' ];
	}
}
