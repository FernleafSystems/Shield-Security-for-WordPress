<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Admin;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\{
	Compiler,
	LogRows,
	RuleChange,
	RuleSet,
	RuleSetStore,
	SelfTest
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Services;

/**
 * What the Firewall Rules page, its tables and its drawers read: the rule set this site holds, the site's own choices,
 * and what the rules have done. The rule set, the hits and the blocked rows are read once per request.
 */
class PageData {

	use PluginControllerConsumer;

	private bool $setLoaded = false;

	private ?RuleSet $set = null;

	private ?bool $downloaded = null;

	private ?array $detectionRules = null;

	private ?array $blockRows = null;

	private ?array $blockedGroups = null;

	private ?array $hits = null;

	public function set() :?RuleSet {
		if ( !$this->setLoaded ) {
			$store = new RuleSetStore();
			$downloaded = $store->downloaded();
			$this->downloaded = $downloaded !== null;
			$this->set = $downloaded ?? $store->bundled();
			$this->setLoaded = true;
		}
		return $this->set;
	}

	public function isDownloaded() :bool {
		$this->set();
		return (bool)$this->downloaded;
	}

	/**
	 * @return array<int, array> detection rules, keyed by ID
	 */
	public function detectionRules() :array {
		return $this->detectionRules ??= $this->set() === null ? [] : $this->set()->detectionRules();
	}

	public function rule( int $id ) :?array {
		return $this->detectionRules()[ $id ] ?? null;
	}

	/**
	 * @return array<string|int, string> rule ID => action
	 */
	public function overrides() :array {
		return self::con()->opts->optGet( 'fw_rule_overrides' );
	}

	/**
	 * @return list<array{rule:int, path:string, param:string, page:bool, legacy:bool, at:int, by:string, key:array}>
	 *         only those Compiler::isAllow() accepts, each as allow() gives it
	 */
	public function allows() :array {
		return \array_values( \array_map(
			[ self::class, 'allow' ],
			\array_filter( self::con()->opts->optGet( 'fw_rule_allows' ), [ Compiler::class, 'isAllow' ] )
		) );
	}

	/**
	 * A stored allow with every field set, and `key`, what identifies it as stored (RuleChange::allowKey()).
	 * @return array{rule:int, path:string, param:string, page:bool, legacy:bool, at:int, by:string, key:array}
	 */
	public static function allow( array $stored ) :array {
		$text = fn( string $field ) => \is_string( $stored[ $field ] ?? null ) ? $stored[ $field ] : '';
		return [
			'rule'   => (int)$stored[ 'rule' ],
			'path'   => $text( 'path' ),
			'param'  => $text( 'param' ),
			'page'   => !empty( $stored[ 'page' ] ),
			'legacy' => !empty( $stored[ 'legacy' ] ),
			'at'     => (int)( $stored[ 'at' ] ?? 0 ),
			'by'     => $text( 'by' ),
			'key'    => RuleChange::allowKey( $stored ),
		];
	}

	public function isEnabled() :bool {
		return self::con()->comps->firewall_rules->isEnabled();
	}

	public function hasPro() :bool {
		return self::con()->caps->hasCap( 'firewall_rules_pro' );
	}

	public function killSwitch() :bool {
		$set = $this->set();
		return $set !== null && $set->killSwitch;
	}

	public function selfTestPasses() :bool {
		return ( new SelfTest() )->passes();
	}

	public function lastDownloadAt() :int {
		$state = self::con()->opts->optGet( 'fw_rules_state' );
		return (int)( $state[ 'last_download_at' ] ?? 0 );
	}

	/**
	 * @return array<int, array{hits:int, split:array<string, int>, last_at:int}>
	 */
	public function hits() :array {
		return $this->hits ??= ( new HitCounts() )->forRules( Services::Request()->ts() );
	}

	public function ruleRows() :array {
		return RuleRows::build(
			$this->detectionRules(),
			$this->overrides(),
			$this->hasPro(),
			$this->isEnabled(),
			$this->killSwitch(),
			$this->hits()
		);
	}

	/**
	 * Block and Offense rows from the last 30 days, newest first.
	 */
	public function blockRows() :array {
		if ( $this->blockRows === null ) {
			$now = Services::Request()->ts();
			$this->blockRows = ( new LogRows() )->read(
				LogRows::BLOCKS, LogRows::BLOCK_META, $now - 30*\DAY_IN_SECONDS, $now + 1, BlockedGroups::MAX_ROWS
			);
		}
		return $this->blockRows;
	}

	public function blockedGroups() :array {
		return $this->blockedGroups ??= BlockedGroups::group( $this->blockRows() );
	}

	/**
	 * What the site has already done about the place this row was blocked in.
	 * @return array{state:string, allow:?array}
	 */
	public function placeState( int $rule, string $path, string $arg ) :array {
		return PlaceState::of( $rule, $path, $arg, $this->allows(), $this->overrides() );
	}
}
