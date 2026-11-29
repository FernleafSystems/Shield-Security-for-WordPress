<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Zones\Component;

use FernleafSystems\Wordpress\Plugin\Shield\Zones\Common\EnumEnabledStatus;

class CommentSpamBlockBot extends Base {

	public function title() :string {
		return __( 'Block Bot Comment SPAM', 'wp-simple-firewall' );
	}

	public function subtitle() :string {
		return __( 'Block the most common form of WordPress Comment SPAM.', 'wp-simple-firewall' );
	}

	public function attentionGuidance() :array {
		return [
			'action' => __( 'Block bot comment spam', 'wp-simple-firewall' ),
			'why'    => sprintf(
				/* translators: %s: name of the bot detection feature */
				__( 'Most comment spam comes from bots. %s spots them and blocks their comments, and real visitors aren\'t asked to do anything.', 'wp-simple-firewall' ),
				self::con()->labels->getBrandName( 'silentcaptcha' )
			),
		];
	}

	/**
	 * @inheritDoc
	 */
	protected function status() :array {
		$status = parent::status();

		if ( self::con()->comps->opts_lookup->enabledSilentCaptchaCommentSpam() ) {
			$status[ 'level' ] = EnumEnabledStatus::GOOD;
		}
		else {
			$status[ 'level' ] = EnumEnabledStatus::OKAY;
			$status[ 'exp' ][] = $this->explanationFixedBy(
				/* translators: %s: name of the bot detection feature */
				sprintf( __( "%s isn't protecting your WP Comments against bot SPAM.", 'wp-simple-firewall' ), self::con()->labels->getBrandName( 'silentcaptcha' ) ),
				'enable_antibot_comments'
			);
		}

		return $status;
	}
}
