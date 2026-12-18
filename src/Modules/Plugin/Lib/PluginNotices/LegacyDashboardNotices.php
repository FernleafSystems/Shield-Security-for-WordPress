<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\PluginNotices;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\PluginDumpTelemetry;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\AdminNotices\NoticeVO;
use FernleafSystems\Wordpress\Services\Services;

class LegacyDashboardNotices extends Base {

	/** @var NoticeVO[] */
	private ?array $noticeDefs = null;

	public function check() :?array {
		$con = self::con();
		$installedAt = $con->comps->opts_lookup->getInstalledAt();
		if ( empty( $installedAt ) ) {
			return null;
		}

		$installDays = (int)\round( ( Services::Request()->ts() - $installedAt )/\DAY_IN_SECONDS );

		foreach ( [
			'allow-tracking',
			'rate-plugin',
		] as $noticeID ) {

			$notice = $this->getNoticeDef( $noticeID );
			if ( !$notice instanceof NoticeVO ) {
				continue;
			}

			if ( $con->admin_notices->audienceNonDisplayReason( $notice, $installDays ) !== '' ) {
				continue;
			}

			if ( $notice->can_dismiss && $this->isDismissed( $notice->id ) ) {
				continue;
			}

			if ( !$this->isNeeded( $notice->id ) ) {
				continue;
			}

			return $this->buildPayload( $notice );
		}

		return null;
	}

	private function isDismissed( string $noticeID ) :bool {
		return ( self::con()->admin_notices->getDismissed()[ $noticeID ] ?? 0 ) > 0;
	}

	private function isNeeded( string $noticeID ) :bool {
		$con = self::con();
		switch ( $noticeID ) {
			case 'allow-tracking':
				$needed = $con->opts->optGet( 'tracking_permission_set_at' ) === 0;
				break;
			case 'rate-plugin':
				// Legacy parity: this notice currently has no display condition and is effectively disabled.
				$needed = false;
				break;
			default:
				$needed = false;
				break;
		}
		return $needed;
	}

	private function buildPayload( NoticeVO $notice ) :array {
		switch ( $notice->id ) {
			case 'allow-tracking':
				return $this->buildAllowTrackingPayload( $notice );
			case 'rate-plugin':
				return $this->buildRatePluginPayload( $notice );
			default:
				return [];
		}
	}

	private function buildAllowTrackingPayload( NoticeVO $notice ) :array {
		$con = self::con();
		$name = $con->labels->Name;

		return [
			'id'          => $notice->id,
			'type'        => $this->normaliseNoticeType( (string)$notice->type ),
			'text'        => [
				sprintf(
					'<strong>%s</strong> %s %s',
					/* translators: %s: plugin name */
					sprintf( esc_html__( "Make %s even better by sharing usage info?", 'wp-simple-firewall' ), $name ),
					/* translators: %s: plugin name */
					sprintf( esc_html__( "We're hoping to understand how %s is configured and used.", 'wp-simple-firewall' ), $name ),
					esc_html__( "We'd like to understand how effective it is on a global scale.", 'wp-simple-firewall' )
				),
				sprintf(
					'%s %s <a target="_blank" href="%s">%s</a>',
					esc_html__( 'Share your site URL, site hash, installation ID, software versions, selected settings and event counts daily.', 'wp-simple-firewall' ),
					esc_html__( 'It can be turned-off at any time within the plugin options.', 'wp-simple-firewall' ),
					$con->plugin_urls->noncedPluginAction( PluginDumpTelemetry::class ),
					esc_html__( 'Preview the usage statistics', 'wp-simple-firewall' )
				),
				sprintf(
					'<button type="button" class="button button-primary me-3" id="icwpButtonPluginTrackingAgree">%s</button> <a target="_blank" href="%s" class="button me-3" id="icwpButtonPluginTrackingMore">%s</a> <button type="button" class="shield-button-link" id="icwpButtonPluginTrackingDisagree">%s</button>',
					esc_html__( "Yes, share usage statistics", 'wp-simple-firewall' ),
					'https://clk.shldscrty.com/shieldtrackinginfo',
					esc_html__( "I'd like to learn more, please", 'wp-simple-firewall' ),
					esc_html__( "No, keep usage statistics off", 'wp-simple-firewall' )
				),
			],
			'locations'   => [
				'shield_admin_top_page',
			],
			'can_dismiss' => (bool)$notice->can_dismiss,
		];
	}

	private function buildRatePluginPayload( NoticeVO $notice ) :array {
		return [
			'id'          => $notice->id,
			'type'        => $this->normaliseNoticeType( (string)$notice->type ),
			'text'        => [
				sprintf(
					'<strong>%s</strong> %s',
					esc_html__( 'Can You Help Us With A Quick Review?', 'wp-simple-firewall' ),
					/* translators: %s: plugin name */
					sprintf( esc_html__( 'A lot of work goes into %s, and we need your help to spread the word about it. :)', 'wp-simple-firewall' ), self::con()->labels->Name )
				),
				esc_html__( "Even just a 1-liner review that says you're happy with it, will help us immensely.", 'wp-simple-firewall' ),
				sprintf(
					'<a href="%s" class="button button-primary" target="_blank">%s</a>',
					'https://clk.shldscrty.com/wpsfreview',
					esc_html__( 'Click to leave a review on WordPress.org ->', 'wp-simple-firewall' )
				),
			],
			'locations'   => [
				'shield_admin_top_page',
			],
			'can_dismiss' => (bool)$notice->can_dismiss,
		];
	}

	private function normaliseNoticeType( string $type ) :string {
		switch ( $type ) {
			case 'promo':
				$normalised = 'info';
				break;
			case 'error':
				$normalised = 'danger';
				break;
			default:
				$normalised = $type;
				break;
		}
		return $normalised;
	}

	private function getNoticeDef( string $noticeID ) :?NoticeVO {
		return $this->getNoticeDefs()[ $noticeID ] ?? null;
	}

	/**
	 * @return NoticeVO[]
	 */
	private function getNoticeDefs() :array {
		if ( \is_array( $this->noticeDefs ) ) {
			return $this->noticeDefs;
		}

		$this->noticeDefs = [];
		foreach ( self::con()->admin_notices->getAdminNotices() as $notice ) {
			$this->noticeDefs[ $notice->id ] = $notice;
		}

		return $this->noticeDefs;
	}
}
