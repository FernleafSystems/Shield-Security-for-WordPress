<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\Build\FirewallRules;

use FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\Build\Base;

/**
 * The Firewall Rules page's tables keep the order the page gives their rows, so no column sorts. A column is either
 * shown, or hidden and used only as a filter.
 */
abstract class BaseFirewallRulesTable extends Base {

	protected function getOrderColumnSlug() :string {
		return $this->getColumnsToDisplay()[ 0 ];
	}

	protected function shown( string $slug, string $title, string $className ) :array {
		return [
			'data'        => $slug,
			'title'       => $title,
			'className'   => $className,
			'orderable'   => false,
			'searchable'  => true,
			'visible'     => true,
			'searchPanes' => [
				'show' => false,
			],
		];
	}

	protected function filter( string $slug, string $title ) :array {
		return [
			'data'        => $slug,
			'title'       => $title,
			'className'   => $slug,
			'orderable'   => false,
			'searchable'  => false,
			'visible'     => false,
			'searchPanes' => [
				'show' => true,
			],
		];
	}
}
