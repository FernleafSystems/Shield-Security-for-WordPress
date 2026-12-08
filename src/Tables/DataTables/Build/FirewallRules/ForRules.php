<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\Build\FirewallRules;

class ForRules extends BaseFirewallRulesTable {

	protected function getColumnsToDisplay() :array {
		return [ 'rule', 'action', 'hits', 'last_hit', 'family', 'action_filter', 'has_hits' ];
	}

	protected function getColumnDefs() :array {
		return [
			'rule'          => $this->shown( 'rule', __( 'Rule', 'wp-simple-firewall' ), 'fwr-rule' ),
			'action'        => $this->shown( 'action', __( 'Response', 'wp-simple-firewall' ), 'fwr-action' ),
			'hits'          => $this->shown( 'hits', __( 'Hits (7 days)', 'wp-simple-firewall' ), 'fwr-hits' ),
			'last_hit'      => $this->shown( 'last_hit', __( 'Last hit', 'wp-simple-firewall' ), 'date' ),
			'family'        => $this->filter( 'family', __( 'Family', 'wp-simple-firewall' ) ),
			'action_filter' => $this->filter( 'action_filter', __( 'Response', 'wp-simple-firewall' ) ),
			'has_hits'      => $this->filter( 'has_hits', __( 'Has hits', 'wp-simple-firewall' ) ),
		];
	}
}
