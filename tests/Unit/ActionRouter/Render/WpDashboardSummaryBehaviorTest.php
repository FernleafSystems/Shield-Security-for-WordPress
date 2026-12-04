<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules;

if ( !\function_exists( __NAMESPACE__.'\\shield_security_get_plugin' ) ) {
	function shield_security_get_plugin() {
		return \FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\PluginStore::$plugin;
	}
}

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\ActionRouter\Render;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Widgets\ActionsQueueCardDataBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Widgets\WpDashboardSummary;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\{
	InvokesNonPublicMethods,
	PluginControllerInstaller,
	UnitTestActionsQueueIgnoredCounter,
	UnitTestControllerFactory,
	UnitTestPluginUrls
};

class WpDashboardSummaryBehaviorTest extends BaseUnitTest {

	use InvokesNonPublicMethods;

	private object $controller;

	protected function setUp() :void {
		parent::setUp();
		Functions\when( '__' )->alias( static fn( string $text ) :string => $text );
		Functions\when( 'rawurlencode_deep' )->returnArg();
		Functions\when( 'add_query_arg' )->alias(
			static fn( array $args, string $url ) :string => $url.'&'.\http_build_query( $args )
		);
		Functions\when( '_n' )->alias(
			static fn( string $single, string $plural, int $count, ...$unused ) :string => $count === 1 ? $single : $plural
		);
		Functions\when( 'sanitize_key' )->alias(
			static fn( $text ) :string => \is_string( $text ) ? \strtolower( \trim( $text ) ) : ''
		);
		Functions\when( 'did_action' )->justReturn( 0 );
		$this->controller = UnitTestControllerFactory::install(
			new UnitTestPluginUrls(),
			null,
			(object)[
				'comps'  => (object)[
					'site_query' => new class {
						public function scanRuntime() :array {
							return [ 'is_running' => false ];
						}
					},
					'sec_admin'  => new WpDashboardSummarySecAdminStub( false ),
				],
				'db_con' => (object)[],
				'cfg'    => (object)[
					'properties' => [
						'slug_parent'      => 'shield',
						'slug_plugin'      => 'security',
						'base_permissions' => 'manage_options',
					],
				],
				'this_req' => (object)[
					'is_security_admin' => false,
				],
				'user_can_base_permissions' => true,
			]
		);
	}

	protected function tearDown() :void {
		PluginControllerInstaller::reset();
		parent::tearDown();
	}

	/**
	 * With no Security Admin PIN set, the widget is Shield's dashboard's own Launchpad card, from the same data.
	 */
	public function test_without_a_pin_the_widget_is_the_dashboards_card() :void {
		$this->setSecurityAdminState( false, false );
		$query = $this->criticalQuery();

		$vars = $this->renderVars( new WpDashboardSummaryAttentionQueryTestDouble( $query ) );

		$this->assertSame( $this->expectedCard( $query ), $vars[ 'card' ] );
		$this->assertNull( $vars[ 'pointer' ] );
	}

	public function test_a_security_admin_sees_the_dashboards_card() :void {
		$this->setSecurityAdminState( true, true );
		$query = $this->criticalQuery();

		$vars = $this->renderVars( new WpDashboardSummaryAttentionQueryTestDouble( $query ) );

		$this->assertSame( $this->expectedCard( $query ), $vars[ 'card' ] );
		$this->assertNull( $vars[ 'pointer' ] );
	}

	/**
	 * Without Security Admin access it only points to Shield: whether anything is waiting, with nothing of what it
	 * is, and without building the card at all.
	 */
	public function test_without_security_admin_access_the_widget_only_points_to_shield() :void {
		$this->setSecurityAdminState( true, false );

		$waiting = $this->renderVars( new WpDashboardSummaryRestrictedNoCardBuilderTestDouble( $this->criticalQuery() ) );
		$clear = $this->renderVars( new WpDashboardSummaryRestrictedNoCardBuilderTestDouble( $this->attentionQuery( [] ) ) );

		foreach ( [ $waiting, $clear ] as $vars ) {
			$this->assertNull( $vars[ 'card' ] );
			$this->assertSame( [ 'title', 'summary', 'href', 'link_label' ], \array_keys( $vars[ 'pointer' ] ) );
			$this->assertSame( '/admin/home', $vars[ 'pointer' ][ 'href' ] );
		}
		$this->assertNotSame( $waiting[ 'pointer' ][ 'title' ], $clear[ 'pointer' ][ 'title' ] );
		// Nothing of what's waiting: not its name, nor how many.
		$pointerText = \implode( ' ', $waiting[ 'pointer' ] );
		$this->assertStringNotContainsString( 'Malware', $pointerText );
		$this->assertDoesNotMatchRegularExpression( '/\d/', $pointerText );
	}

	private function criticalQuery() :array {
		return $this->attentionQuery( [ $this->attentionItem( 'malware', 'scans', 2, 'critical', 'Malware' ) ] );
	}

	private function expectedCard( array $query ) :array {
		return ( new ActionsQueueCardDataBuilder( new UnitTestActionsQueueIgnoredCounter( 2, 1 ) ) )->build( $query );
	}

	private function renderVars( WpDashboardSummary $widget ) :array {
		return $this->invokeNonPublicMethod( $widget, 'getRenderData' )[ 'vars' ];
	}

	private function attentionQuery( array $scanItems, array $maintenanceItems = [] ) :array {
		$items = \array_values( \array_merge( $scanItems, $maintenanceItems ) );

		return [
			'generated_at' => 1700000000,
			'summary'      => [
				'total'        => (int)\array_sum( \array_column( $items, 'count' ) ),
				'severity'     => 'critical',
				'is_all_clear' => empty( $items ),
			],
			'items'        => $items,
			'groups'       => [
				'scans'       => [
					'zone'     => 'scans',
					'total'    => (int)\array_sum( \array_column( $scanItems, 'count' ) ),
					'severity' => empty( $scanItems ) ? 'good' : 'critical',
					'items'    => $scanItems,
				],
				'maintenance' => [
					'zone'     => 'maintenance',
					'total'    => (int)\array_sum( \array_column( $maintenanceItems, 'count' ) ),
					'severity' => empty( $maintenanceItems ) ? 'good' : 'warning',
					'items'    => $maintenanceItems,
				],
			],
		];
	}

	private function attentionItem( string $key, string $zone, int $count, string $severity, string $label ) :array {
		return [
			'key'                => $key,
			'zone'               => $zone,
			'source'             => $zone === 'scans' ? 'scan' : 'maintenance',
			'label'              => $label,
			'description'        => $label,
			'count'              => $count,
			'ignored_count'      => 0,
			'severity'           => $severity,
			'href'               => '/'.$key,
			'action'             => 'Open',
			'target'             => '',
			'supports_sub_items' => false,
		];
	}

	private function setSecurityAdminState( bool $enabled, bool $isSecurityAdmin ) :void {
		$this->controller->comps->sec_admin->enabled = $enabled;
		$this->controller->this_req->is_security_admin = $isSecurityAdmin;
	}
}

class WpDashboardSummaryAttentionQueryTestDouble extends WpDashboardSummary {

	private array $attentionQuery;

	public function __construct( array $attentionQuery ) {
		$this->attentionQuery = $attentionQuery;
	}

	protected function buildAttentionQuery() :array {
		return $this->attentionQuery;
	}

	protected function buildActionsQueueCardData( array $attentionQuery ) :array {
		return ( new ActionsQueueCardDataBuilder( new UnitTestActionsQueueIgnoredCounter( 2, 1 ) ) )->build( $attentionQuery );
	}
}

class WpDashboardSummaryRestrictedNoCardBuilderTestDouble extends WpDashboardSummaryAttentionQueryTestDouble {

	protected function buildActionsQueueCardData( array $attentionQuery ) :array {
		unset( $attentionQuery );
		throw new \RuntimeException( 'Restricted widget must not build full actions queue card data.' );
	}
}

class WpDashboardSummarySecAdminStub {

	public bool $enabled;

	public function __construct( bool $enabled ) {
		$this->enabled = $enabled;
	}

	public function isEnabledSecAdmin() :bool {
		return $this->enabled;
	}
}
