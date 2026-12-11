<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\Build\FirewallRules;

class ForAllows extends BaseFirewallRulesTable {

	protected function getColumnsToDisplay() :array {
		return [ 'rule', 'where', 'added', 'remove' ];
	}

	protected function getColumnDefs() :array {
		return [
			'rule'   => $this->shown( 'rule', __( 'Rule', 'wp-simple-firewall' ), 'fwr-rule' ),
			'where'  => $this->shown( 'where', __( 'Page and parameter', 'wp-simple-firewall' ), 'page' ),
			'added'  => $this->shown( 'added', __( 'Added', 'wp-simple-firewall' ), 'date' ),
			'remove' => $this->shown( 'remove', '<span class="visually-hidden">'.esc_html__( 'Remove', 'wp-simple-firewall' ).'</span>', 'fwr-fix' ),
		];
	}
}
