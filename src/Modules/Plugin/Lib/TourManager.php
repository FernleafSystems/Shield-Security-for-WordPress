<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib;

/**
 * @deprecated 22.5.0 The dashboard tour is gone. Kept, empty, for code from an earlier version still running during an
 * in-place upgrade (its asset customizer asks for the tour on every page load): there's never a tour to show, and
 * nothing is recorded.
 */
class TourManager {

	public const TOUR_DASHBOARD = 'dashboard_v22';

	public function getAllTours() :array {
		return [];
	}

	public function getTour() :array {
		return [
			'key'          => self::TOUR_DASHBOARD,
			'is_available' => false,
			'steps'        => [],
			'options'      => [],
			'video_modal'  => [
				'is_enabled'  => false,
				'embed_url'   => '',
				'modal_title' => '',
				'video_title' => '',
				'body_copy'   => '',
				'skip_label'  => '',
			],
		];
	}

	public function setCompleted( string $tourKey ) :bool {
		return false;
	}

	public function getUserTourStates() :array {
		return [];
	}

	public function userSeenTour( string $tour ) :bool {
		return true;
	}
}
