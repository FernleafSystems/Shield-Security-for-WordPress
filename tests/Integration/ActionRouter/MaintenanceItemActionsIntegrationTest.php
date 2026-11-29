<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ActionRouter;

use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ActionRouter\Support\ExternalEntryRefusalAssertions;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\ActionProcessor;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\MaintenanceAlertsTurnOff;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\MaintenanceItemIgnore;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\MaintenanceItemUnignore;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Widgets\MaintenanceIssueStateProvider;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\ActionsQueueRefresh;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Exceptions\SecurityAdminRequiredException;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ActionRouter\Support\PluginAdminRouteRenderAssertions;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Support\CurrentRequestFixture;
use FernleafSystems\Wordpress\Services\Services;

class MaintenanceItemActionsIntegrationTest extends ShieldIntegrationTestCase {

	use CurrentRequestFixture;
	use ExternalEntryRefusalAssertions;
	use PluginAdminRouteRenderAssertions;

	private array $optionsSnapshot = [];

	public function set_up() {
		parent::set_up();
		$this->loginAsSecurityAdmin();
		$this->requireController()->this_req->wp_is_ajax = false;
		$this->optionsSnapshot = $this->snapshotSelectedOptions( [
			MaintenanceIssueStateProvider::OPT_KEY,
			MaintenanceIssueStateProvider::OPT_KEY_REPORTED_KINDS,
		] );
		\delete_site_transient( 'update_plugins' );
	}

	public function tear_down() {
		\delete_site_transient( 'update_plugins' );
		$this->restoreSelectedOptions( $this->optionsSnapshot );
		parent::tear_down();
	}

	public function test_ignore_action_reduces_plugin_update_count_by_one() :void {
		$pluginFiles = $this->requireAtLeastInstalledPlugins( 2 );
		$this->setPluginUpdatesAvailable( $pluginFiles );

		$beforeState = ( new MaintenanceIssueStateProvider() )->buildStates()[ 'wp_plugins_updates' ] ?? [];

		$response = $this->processMaintenanceAction( MaintenanceItemIgnore::class, [
			'maintenance_key' => 'wp_plugins_updates',
			'identifier'      => $pluginFiles[ 0 ],
		] );

		$afterState = ( new MaintenanceIssueStateProvider() )->buildStates()[ 'wp_plugins_updates' ] ?? [];

		$this->assertTrue( (bool)( $response[ 'success' ] ?? false ) );
		$this->assertSame(
			(int)( $beforeState[ 'count' ] ?? 0 ) - 1,
			(int)( $afterState[ 'count' ] ?? 0 )
		);
		$this->assertSame( 1, (int)( $afterState[ 'ignored_count' ] ?? 0 ) );
		$this->assertSame( [ $pluginFiles[ 0 ] ], $afterState[ 'ignored_identifiers' ] ?? [] );
		$this->assertSame(
			[ $pluginFiles[ 0 ] ],
			$this->requireController()->opts->optGet( MaintenanceIssueStateProvider::OPT_KEY )['wp_plugins_updates']
		);
	}

	public function test_ignoring_all_plugin_updates_removes_warning_count() :void {
		$pluginFiles = $this->requireAtLeastInstalledPlugins( 2 );
		$this->setPluginUpdatesAvailable( $pluginFiles );

		foreach ( $pluginFiles as $pluginFile ) {
			$response = $this->processMaintenanceAction( MaintenanceItemIgnore::class, [
				'maintenance_key' => 'wp_plugins_updates',
				'identifier'      => $pluginFile,
			] );
			$this->assertTrue( (bool)( $response[ 'success' ] ?? false ) );
		}

		$state = ( new MaintenanceIssueStateProvider() )->buildStates()[ 'wp_plugins_updates' ] ?? [];

		$this->assertSame( 0, (int)( $state[ 'count' ] ?? -1 ) );
		$this->assertSame( \count( $pluginFiles ), (int)( $state[ 'ignored_count' ] ?? -1 ) );
		$this->assertSame( 'good', (string)( $state[ 'severity' ] ?? '' ) );
		$this->assertEqualsCanonicalizing(
			$pluginFiles,
			(array)$this->requireController()->opts->optGet( MaintenanceIssueStateProvider::OPT_KEY )[ 'wp_plugins_updates' ]
		);
	}

	public function test_unignore_action_is_idempotent_and_restores_plugin_update_count() :void {
		$pluginFiles = $this->requireAtLeastInstalledPlugins( 2 );
		$this->setPluginUpdatesAvailable( $pluginFiles );

		$this->processMaintenanceAction( MaintenanceItemIgnore::class, [
			'maintenance_key' => 'wp_plugins_updates',
			'identifier'      => $pluginFiles[ 0 ],
		] );
		$ignoredState = ( new MaintenanceIssueStateProvider() )->buildStates()[ 'wp_plugins_updates' ] ?? [];

		$firstRestore = $this->processMaintenanceAction( MaintenanceItemUnignore::class, [
			'maintenance_key' => 'wp_plugins_updates',
			'identifier'      => $pluginFiles[ 0 ],
		] );
		$secondRestore = $this->processMaintenanceAction( MaintenanceItemUnignore::class, [
			'maintenance_key' => 'wp_plugins_updates',
			'identifier'      => $pluginFiles[ 0 ],
		] );

		$restoredState = ( new MaintenanceIssueStateProvider() )->buildStates()[ 'wp_plugins_updates' ] ?? [];

		$this->assertTrue( (bool)( $firstRestore[ 'success' ] ?? false ) );
		$this->assertTrue( (bool)( $secondRestore[ 'success' ] ?? false ) );
		$this->assertSame(
			(int)( $ignoredState[ 'count' ] ?? 0 ) + 1,
			(int)( $restoredState[ 'count' ] ?? 0 )
		);
		$this->assertSame( 0, (int)( $restoredState[ 'ignored_count' ] ?? -1 ) );
		$this->assertSame( [], $restoredState[ 'ignored_identifiers' ] ?? [ 'unexpected' ] );
		$this->assertSame( [], $this->requireController()->opts->optGet( MaintenanceIssueStateProvider::OPT_KEY )['wp_plugins_updates'] );
	}

	public function test_ignore_action_rejects_missing_identifier_for_sub_item_maintenance() :void {
		$pluginFiles = $this->requireAtLeastInstalledPlugins( 1 );
		$this->setPluginUpdatesAvailable( $pluginFiles );

		$response = $this->processMaintenanceAction( MaintenanceItemIgnore::class, [
			'maintenance_key' => 'wp_plugins_updates',
		] );

		$this->assertFalse( (bool)( $response[ 'success' ] ?? true ) );
		$this->assertSame( MaintenanceItemIgnore::ERROR_MISSING_IDENTIFIER, (string)( $response[ 'error_code' ] ?? '' ) );
		$this->assertSame( [], $this->requireController()->opts->optGet( MaintenanceIssueStateProvider::OPT_KEY )['wp_plugins_updates'] );
	}

	public function test_ignore_action_requires_valid_nonce() :void {
		$pluginFiles = $this->requireAtLeastInstalledPlugins( 1 );
		$this->setPluginUpdatesAvailable( $pluginFiles );
		$before = $this->requireController()->opts->optGet( MaintenanceIssueStateProvider::OPT_KEY );

		$this->assertAjaxRequestRefused( MaintenanceItemIgnore::class, [
			'maintenance_key' => 'wp_plugins_updates',
			'identifier'      => $pluginFiles[ 0 ],
		] );

		$this->assertSame( $before, $this->requireController()->opts->optGet( MaintenanceIssueStateProvider::OPT_KEY ) );
	}

	public function test_ignore_action_rejects_invalid_nonce() :void {
		$pluginFiles = $this->requireAtLeastInstalledPlugins( 1 );
		$this->setPluginUpdatesAvailable( $pluginFiles );
		$before = $this->requireController()->opts->optGet( MaintenanceIssueStateProvider::OPT_KEY );

		$this->assertAjaxRequestRefused( MaintenanceItemIgnore::class, [
			'maintenance_key' => 'wp_plugins_updates',
			'identifier'      => $pluginFiles[ 0 ],
		], 'invalid_nonce' );

		$this->assertSame( $before, $this->requireController()->opts->optGet( MaintenanceIssueStateProvider::OPT_KEY ) );
	}

	public function test_ignore_action_requires_security_admin_even_with_valid_nonce() :void {
		$pluginFiles = $this->requireAtLeastInstalledPlugins( 1 );
		$this->setPluginUpdatesAvailable( $pluginFiles );
		$this->loginAsAdministrator();
		$this->expectException( SecurityAdminRequiredException::class );
		( new ActionProcessor() )->processAction( MaintenanceItemIgnore::SLUG, [
			'maintenance_key' => 'wp_plugins_updates',
			'identifier'      => $pluginFiles[ 0 ],
		] );
	}

	public function test_groups_refresh_keeps_selected_review_group_resolvable_after_it_becomes_healthy() :void {
		$pluginFiles = $this->requireAtLeastInstalledPlugins( 2 );
		$this->setPluginUpdatesAvailable( $pluginFiles );
		$selectedGroupKey = 'wp_plugins_updates';
		$this->assertSame( 'wp_plugins_updates', $selectedGroupKey );

		foreach ( $pluginFiles as $pluginFile ) {
			$response = $this->processMaintenanceAction( MaintenanceItemIgnore::class, [
				'maintenance_key' => 'wp_plugins_updates',
				'identifier'      => $pluginFile,
			] );
			$this->assertTrue( (bool)( $response[ 'success' ] ?? false ) );
		}

		$payload = $this->processQueueRefresh( [
			'bucket' => 'review',
			'group'  => $selectedGroupKey,
		] );

		$this->assertSame( $selectedGroupKey, (string)( $payload[ 'selected_group' ][ 'key' ] ?? '' ) );
		$this->assertSame( 'maintenance', (string)( $payload[ 'selected_group' ][ 'detail_shell' ] ?? '' ) );
		$this->assertSame(
			(string)( $payload[ 'selected_group' ][ 'label' ] ?? '' ),
			(string)( $payload[ 'selected_group' ][ 'header' ][ 'title' ] ?? '' )
		);
		$this->assertSame( \count( $pluginFiles ), (int)( $payload[ 'selected_group' ][ 'item_count' ] ?? -1 ) );
		$this->assertNotSame( '', \trim( (string)( $payload[ 'selected_group' ][ 'header' ][ 'badge' ] ?? '' ) ) );
		$this->assertArrayNotHasKey( 'queue_is_empty', $payload[ 'landing_refresh' ] ?? [] );
	}

	public function test_turning_a_kinds_alerts_off_stops_it_being_reported_and_keeps_what_was_ignored() :void {
		$con = $this->requireController();
		$con->opts->optSet( MaintenanceIssueStateProvider::OPT_KEY_REPORTED_KINDS, MaintenanceIssueStateProvider::KINDS_THAT_CAN_BE_LEFT_OUT );
		$pluginFiles = $this->requireAtLeastInstalledPlugins( 2 );
		$inactive = ( new MaintenanceIssueStateProvider() )->currentIssueIdentifiersByKey()[ 'wp_plugins_inactive' ];
		if ( empty( $inactive ) ) {
			$this->markTestSkipped( 'No inactive plugin is available for this integration fixture.' );
		}
		$this->setPluginUpdatesAvailable( $pluginFiles );
		$this->processMaintenanceAction( MaintenanceItemIgnore::class, [
			'maintenance_key' => 'wp_plugins_updates',
			'identifier'      => $pluginFiles[ 0 ],
		] );

		$off = $this->processMaintenanceAction( MaintenanceAlertsTurnOff::class, [
			'maintenance_key' => 'wp_plugins_updates',
		] );

		$this->assertTrue( (bool)( $off[ 'success' ] ?? false ) );
		$this->assertArrayNotHasKey( 'wp_plugins_updates', ( new MaintenanceIssueStateProvider() )->buildStates() );
		$this->assertNotContains(
			'wp_plugins_updates',
			\array_column( $con->comps->site_query->attention()[ 'items' ], 'key' )
		);
		// The other kinds are untouched, in the setting's own order.
		$this->assertSame(
			\array_values( \array_diff( MaintenanceIssueStateProvider::KINDS_THAT_CAN_BE_LEFT_OUT, [ 'wp_plugins_updates' ] ) ),
			$con->opts->optGet( MaintenanceIssueStateProvider::OPT_KEY_REPORTED_KINDS )
		);

		// Ignoring something of another kind meanwhile doesn't forget what was ignored in the kind left out.
		$this->processMaintenanceAction( MaintenanceItemIgnore::class, [
			'maintenance_key' => 'wp_plugins_inactive',
			'identifier'      => $inactive[ 0 ],
		] );

		// The setting is where a kind is turned back on.
		$con->opts->optSet( MaintenanceIssueStateProvider::OPT_KEY_REPORTED_KINDS, MaintenanceIssueStateProvider::KINDS_THAT_CAN_BE_LEFT_OUT );

		$state = ( new MaintenanceIssueStateProvider() )->buildStates()[ 'wp_plugins_updates' ];
		$this->assertSame( [ $pluginFiles[ 0 ] ], $state[ 'ignored_identifiers' ] );
		$this->assertSame( \count( $pluginFiles ) - 1, $state[ 'count' ] );
	}

	public function test_alerts_can_only_be_turned_off_for_the_kinds_that_can_be_left_out() :void {
		$before = $this->requireController()->opts->optGet( MaintenanceIssueStateProvider::OPT_KEY_REPORTED_KINDS );

		foreach ( [ 'system_php_version', 'not_a_kind', '' ] as $key ) {
			$response = $this->processMaintenanceAction( MaintenanceAlertsTurnOff::class, [ 'maintenance_key' => $key ] );
			$this->assertFalse( (bool)( $response[ 'success' ] ?? true ), $key );
		}

		$this->assertSame( $before, $this->requireController()->opts->optGet( MaintenanceIssueStateProvider::OPT_KEY_REPORTED_KINDS ) );
	}

	/**
	 * @param class-string<MaintenanceItemIgnore|MaintenanceItemUnignore|MaintenanceAlertsTurnOff> $actionClass
	 */
	private function processMaintenanceAction( string $actionClass, array $data ) :array {
		return ( new ActionProcessor() )->processAction( $actionClass::SLUG, $data )->payload();
	}

	/**
	 * @return list<string>
	 */
	private function requireAtLeastInstalledPlugins( int $minimum ) :array {
		$pluginFiles = \array_values( \array_map(
			static fn( $file ) :string => (string)$file,
			\array_keys( Services::WpPlugins()->getPlugins() )
		) );
		\natsort( $pluginFiles );
		$pluginFiles = \array_values( $pluginFiles );

		if ( \count( $pluginFiles ) < $minimum ) {
			$this->markTestSkipped( 'Not enough installed plugins are available for this integration fixture.' );
		}

		return \array_slice( $pluginFiles, 0, $minimum );
	}

	/**
	 * @param list<string> $pluginFiles
	 */
	private function setPluginUpdatesAvailable( array $pluginFiles ) :void {
		$updates = new \stdClass();
		$updates->response = [];

		foreach ( $pluginFiles as $index => $pluginFile ) {
			$updates->response[ $pluginFile ] = (object)[
				'plugin'      => $pluginFile,
				'new_version' => self::con()->cfg->version().'.'.( $index + 1 ),
			];
		}

		\set_site_transient( 'update_plugins', $updates );
	}

	private function processQueueRefresh( array $data ) :array {
		return $this->processActionPayloadWithAdminBypass( ActionsQueueRefresh::SLUG, $data );
	}
}
