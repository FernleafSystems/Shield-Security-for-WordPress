<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\Build;

class ForImportExportSites extends Base {

	/**
	 * This table draws its own filters, so it leaves out the standard filter panes' settings: with them present,
	 * the panes would still be built, unseen.
	 */
	public function buildRaw() :array {
		$raw = parent::buildRaw();
		unset( $raw[ 'searchPanes' ] );
		return $raw;
	}

	protected function getOrderColumnSlug() :string {
		return 'url';
	}

	protected function getOrderMethod() :string {
		return 'asc';
	}

	protected function getColumnsToDisplay() :array {
		return [
			'url',
			'profile',
			'status',
			'queue_status',
			'sync_status',
			'actions',
			'updated_at',
		];
	}

	protected function getColumnDefs() :array {
		return [
			'url'          => [
				'data'       => [
					'_'    => 'url_display',
					'sort' => 'url',
				],
				'title'      => __( 'URL', 'wp-simple-firewall' ),
				'className'  => 'url',
				'orderable'  => true,
				'searchable' => true,
				'visible'    => true,
			],
			'profile'      => [
				'data'       => 'profile',
				'title'      => __( 'Profile', 'wp-simple-firewall' ),
				'className'  => 'profile',
				'orderable'  => false,
				'searchable' => false,
				'visible'    => true,
			],
			'status'       => [
				'data'       => [
					'_'    => 'status',
					'sort' => 'status',
				],
				'title'      => __( 'Registration', 'wp-simple-firewall' ),
				'className'  => 'status',
				'orderable'  => true,
				'searchable' => false,
				'visible'    => true,
			],
			'queue_status' => [
				'data'       => [
					'_'    => 'queue_status',
					'sort' => 'queue_status',
				],
				'title'      => __( 'Queue', 'wp-simple-firewall' ),
				'className'  => 'queue_status',
				'orderable'  => true,
				'searchable' => false,
				'visible'    => true,
			],
			'sync_status'  => [
				'data'       => [
					'_'    => 'sync_status',
					'sort' => 'updated_at',
				],
				'title'      => __( 'Current Sync', 'wp-simple-firewall' ),
				'className'  => 'sync_status',
				'orderable'  => true,
				'searchable' => false,
				'visible'    => true,
			],
			'actions'      => [
				'data'       => 'actions',
				'title'      => '<span class="visually-hidden">'.esc_html__( 'Actions', 'wp-simple-firewall' ).'</span>',
				'className'  => 'actions text-end',
				'width'      => '5rem',
				'orderable'  => false,
				'searchable' => false,
				'visible'    => true,
			],
			'updated_at'   => [
				'data'       => 'updated_at',
				'title'      => __( 'Updated At', 'wp-simple-firewall' ),
				'className'  => 'updated_at',
				'orderable'  => true,
				'searchable' => false,
				'visible'    => false,
			],
		];
	}
}
