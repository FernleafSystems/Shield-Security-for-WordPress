<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Zones\Component;

use FernleafSystems\Wordpress\Plugin\Shield\Zones\Common\EnumEnabledStatus;

class TrustedCommenters extends Base {

	public function title() :string {
		return __( 'Trusted Commenters', 'wp-simple-firewall' );
	}

	public function subtitle() :string {
		return __( 'Require a commenter to earn trust before comments are auto-approved.', 'wp-simple-firewall' );
	}

	protected function configItem() :string {
		return 'trusted_commenter_minimum';
	}

	/**
	 * How much trust a commenter needs is tuning, so it's only said, never raised.
	 */
	protected function status() :array {
		$status = parent::status();
		$status[ 'level' ] = EnumEnabledStatus::GOOD;
		$status[ 'exp' ][] = self::con()->comps->opts_lookup->getCommenterTrustedMinimum() > 1
			? __( 'Comments are auto-approved only after a commenter has at least one approved comment.', 'wp-simple-firewall' )
			: $this->explanationFixedBy(
				__( 'New commenters can be auto-approved before they have an established history.', 'wp-simple-firewall' ),
				'trusted_commenter_minimum'
			);
		return $status;
	}
}
