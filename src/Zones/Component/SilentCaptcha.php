<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Zones\Component;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SilentCaptcha\SilentCaptchaComplexity;
use FernleafSystems\Wordpress\Plugin\Shield\Zones\Common\EnumEnabledStatus;

class SilentCaptcha extends Base {

	public function title() :string {
		return self::con()->labels->getBrandName( 'silentcaptcha' );
	}

	public function subtitle() :string {
		/* translators: %s: brand name of the bot detection technology */
		return sprintf( __( '%s is our WordPress Bad Bot Detection technology.', 'wp-simple-firewall' ), self::con()->labels->getBrandName( 'silentcaptcha' ) );
	}

	public function attentionGuidance() :array {
		return [
			'action' => sprintf(
				/* translators: %s: name of the bot detection feature */
				__( 'Turn on %s bot detection', 'wp-simple-firewall' ),
				self::con()->labels->getBrandName( 'silentcaptcha' )
			),
			'why'    => sprintf(
				/* translators: %1$s: name of the bot detection feature, %2$s: plugin name */
				__( '%1$s tells bots from people without asking visitors to do anything. %2$s relies on it to spot bots on your forms and comments.', 'wp-simple-firewall' ),
				self::con()->labels->getBrandName( 'silentcaptcha' ), self::con()->labels->Name
			),
		];
	}

	protected function status() :array {
		$state = $this->silentCaptchaState();
		$status = parent::status();

		if ( $state[ 'challenge_disabled' ] ) {
			$status[ 'level' ] = EnumEnabledStatus::BAD;
			$status[ 'exp' ][] = $state[ 'challenge_disabled_message' ];
		}
		elseif ( $state[ 'challenge_weak' ] ) {
			$status[ 'exp' ][] = $this->saidOnly( $state[ 'challenge_warning_message' ] );
		}

		if ( !$state[ 'threshold_enabled' ] ) {
			$status[ 'level' ] = EnumEnabledStatus::BAD;
			$status[ 'exp' ][] = $state[ 'threshold_disabled_message' ];
		}
		elseif ( $state[ 'threshold_weak' ] ) {
			$status[ 'exp' ][] = $this->saidOnly( $state[ 'threshold_warning_message' ] );
		}

		// Off is Critical: bot protection for logins and forms depends on it. Weak settings are tuning, only said.
		if ( $status[ 'level' ] !== EnumEnabledStatus::BAD ) {
			$status[ 'level' ] = EnumEnabledStatus::GOOD;
		}

		return $status;
	}

	/**
	 * @return array{
	 *   threshold_enabled:bool,
	 *   threshold_weak:bool,
	 *   challenge_disabled:bool,
	 *   challenge_weak:bool,
	 *   threshold_disabled_message:string,
	 *   threshold_warning_message:string,
	 *   challenge_disabled_message:string,
	 *   challenge_warning_message:string
	 * }
	 */
	private function silentCaptchaState() :array {
		$silentCaptcha = self::con()->labels->getBrandName( 'silentcaptcha' );
		$complexity = (string)self::con()->comps->altcha->complexityLevel();
		$minimum = (int)self::con()->opts->optGet( 'antibot_minimum' );

		return [
			'threshold_enabled'          => $minimum > 0,
			'threshold_weak'             => $minimum > 0 && $minimum < 30,
			'challenge_disabled'         => $complexity === SilentCaptchaComplexity::NONE,
			'challenge_weak'             => $complexity === SilentCaptchaComplexity::LOW,
			/* translators: %s: brand name of the bot detection technology */
			'threshold_disabled_message' => $this->explanationFixedBy( sprintf( __( "%s bot detection isn't running because the minimum score is set to 0.", 'wp-simple-firewall' ), $silentCaptcha ), 'antibot_minimum' ),
			/* translators: %1$s: brand name of the bot detection technology, %2$s: minimum score threshold */
			'threshold_warning_message'  => $this->explanationFixedBy( sprintf( __( '%1$s bot minimum score is quite low (%2$s).', 'wp-simple-firewall' ), $silentCaptcha, '< 30' ), 'antibot_minimum' ),
			/* translators: %s: brand name of the bot detection technology */
			'challenge_disabled_message' => $this->explanationFixedBy( sprintf( __( "%s bot detection isn't running, as bots aren't currently being challenged.", 'wp-simple-firewall' ), $silentCaptcha ), 'silentcaptcha_complexity' ),
			/* translators: %s: brand name of the bot detection technology */
			'challenge_warning_message'  => $this->explanationFixedBy( sprintf( __( "%s bot challenge complexity is too low - consider increasing it.", 'wp-simple-firewall' ), $silentCaptcha ), 'silentcaptcha_complexity' ),
		];
	}
}
