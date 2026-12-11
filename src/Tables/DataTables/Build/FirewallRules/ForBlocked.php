<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\Build\FirewallRules;

class ForBlocked extends BaseFirewallRulesTable {

	protected function getColumnsToDisplay() :array {
		return [ 'what', 'where', 'who', 'requests', 'fix', 'rule', 'action_filter', 'level' ];
	}

	protected function getColumnDefs() :array {
		return [
			'what'          => $this->shown( 'what', __( 'What', 'wp-simple-firewall' ), 'fwr-rule' ),
			'where'         => $this->shown( 'where', __( 'Where', 'wp-simple-firewall' ), 'page' ),
			'who'           => $this->shown( 'who', __( 'Who', 'wp-simple-firewall' ), 'fwr-who' ),
			'requests'      => $this->shown( 'requests', __( 'Requests (30 days)', 'wp-simple-firewall' ), 'date' ),
			'fix'           => $this->shown( 'fix', '<span class="visually-hidden">'.esc_html__( 'Fix', 'wp-simple-firewall' ).'</span>', 'fwr-fix' ),
			'rule'          => $this->filter( 'rule', __( 'Rule', 'wp-simple-firewall' ) ),
			'action_filter' => $this->filter( 'action_filter', __( 'Response', 'wp-simple-firewall' ) ),
			'level'         => $this->filter( 'level', __( 'Visitor level', 'wp-simple-firewall' ) ),
		];
	}
}
