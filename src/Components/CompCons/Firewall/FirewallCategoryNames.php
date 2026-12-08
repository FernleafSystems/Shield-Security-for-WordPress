<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Admin\Labels;

/**
 * The category a firewall block names: a firewall rule's family, or one of the old firewall's categories.
 */
class FirewallCategoryNames {

	public function getFor( string $category ) :string {
		$old = [
			'dir_traversal'    => __( 'Directory Traversal', 'wp-simple-firewall' ),
			'sql_queries'      => __( 'SQL Queries', 'wp-simple-firewall' ),
			'field_truncation' => __( 'Field Truncation', 'wp-simple-firewall' ),
			'aggressive'       => __( 'Aggressive Rules', 'wp-simple-firewall' ),
			'php_code'         => __( 'PHP Code', 'wp-simple-firewall' ),
		];
		return $old[ $category ] ?? ( $category === '' ? 'Unspecified' : Labels::family( $category ) );
	}
}