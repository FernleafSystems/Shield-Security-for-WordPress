<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\ExternalEntryGuard;
use FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\LoadData\FirewallRules\{
	BuildAllowsTableData,
	BuildBlockedTableData,
	BuildRulesTableData
};

/**
 * The Firewall Rules page's three tables, one sub-action each.
 */
class FirewallRulesTableAction extends TableActionBase {

	public const SLUG = 'firewall_rules_table_action';

	public const SUB_ACTION_RULES = 'rules';

	public const SUB_ACTION_BLOCKED = 'blocked';

	public const SUB_ACTION_ALLOWS = 'allows';

	public static function ExternalAccess() :array {
		return [
			ExternalEntryGuard::ENTRY_AJAX => ExternalEntryGuard::PROOF_NONCE,
		];
	}

	protected function getSubActionHandlers() :array {
		return [
			self::SUB_ACTION_RULES   => fn() => $this->buildRetrieveTableDataResponse( new BuildRulesTableData() ),
			self::SUB_ACTION_BLOCKED => fn() => $this->buildRetrieveTableDataResponse( new BuildBlockedTableData() ),
			self::SUB_ACTION_ALLOWS  => fn() => $this->buildRetrieveTableDataResponse( new BuildAllowsTableData() ),
		];
	}

	protected function getUnsupportedSubActionMessage( string $subAction ) :string {
		return $this->buildUnsupportedSubActionMessage( __( 'Firewall Rules', 'wp-simple-firewall' ), $subAction );
	}
}
