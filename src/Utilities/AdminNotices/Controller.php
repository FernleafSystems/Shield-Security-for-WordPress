<?php

namespace FernleafSystems\Wordpress\Plugin\Shield\Utilities\AdminNotices;

use FernleafSystems\Utilities\Logic\ExecOnce;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\AdminNotice;
use FernleafSystems\Wordpress\Plugin\Shield\Enum\EnumDashboardDisplay;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Zones\Zone\Secadmin;
use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\Users\UserMeta;

class Controller {

	use ExecOnce;
	use PluginControllerConsumer;

	private int $count = 0;

	protected function run() {
		if ( self::con()->getIsPage_PluginAdmin() ) {
			remove_all_filters( 'admin_notices' );
			remove_all_filters( 'network_admin_notices' );
		}
		add_action( 'admin_notices', fn() => $this->onWpAdminNotices() );
		add_action( 'network_admin_notices', fn() => $this->onWpNetworkAdminNotices() );
		add_filter( 'login_message', [ $this, 'onLoginMessageFilter' ] );
	}

	public function onLoginMessageFilter( $message ) :string {
		return $this->onLoginMessage(
			\FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor\LoginRequestValues::loginMessage( $message )
		);
	}

	/**
	 * TODO doesn't handle error message highlighting
	 */
	private function onLoginMessage( string $loginMsg ) :string {
		$msg = $this->retrieveFlashMessage();
		if ( \is_array( $msg ) && isset( $msg[ 'show_login' ] ) && $msg[ 'show_login' ] ) {
			$loginMsg .= \sprintf( '<p class="message">%s</p>', sanitize_text_field( $msg[ 'message' ] ) );
			$this->clearFlashMessage();
		}
		return $loginMsg;
	}

	public function addFlash( string $msg, ?\WP_User $user = null, bool $isError = false, bool $showOnLoginPage = false ) :self {
		$con = self::con();
		$meta = $user instanceof \WP_User ? $con->user_metas->for( $user ) : $con->user_metas->current();

		$msg = \trim( sanitize_text_field( $msg ) );
		if ( !empty( $msg ) && $meta instanceof UserMeta ) {
			$meta->flash_msg = [
				'message'    => sprintf( '[%s] %s', $con->labels->Name, $msg ),
				'expires_at' => Services::Request()->ts() + 20,
				'error'      => $isError,
				'show_login' => $showOnLoginPage,
			];
		}
		return $this;
	}

	private function onWpAdminNotices() {
		$this->displayNotices();
	}

	private function onWpNetworkAdminNotices() {
		$this->displayNotices();
	}

	protected function displayNotices() {
		foreach ( $this->buildNotices() as $notice ) {
			// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Rendered by the action router, whose Twig templates escape their values.
			echo self::con()->action_router->render( AdminNotice::class, [
				'raw_notice_data' => $notice->getRawData()
			] );
			// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	private function getFlashNotice() :?NoticeVO {
		$notice = null;
		$msg = $this->retrieveFlashMessage();
		if ( \is_array( $msg ) ) {
			$notice = new NoticeVO();
			$notice->type = $msg[ 'error' ] ? 'error' : 'updated';
			$notice->render_data = [
				'notice_classes' => [
					'flash',
					$notice->type
				],
				'message'        => sanitize_text_field( $msg[ 'message' ] ),
			];
			$notice->template = '/notices/flash-message.twig';
			$notice->display = true;
			$this->clearFlashMessage();
		}
		return $notice;
	}

	private function retrieveFlashMessage() :?array {
		$msg = null;
		$meta = self::con()->user_metas->current();
		if ( !empty( $meta ) && \is_array( $meta->flash_msg ) ) {
			$flashMsg = $meta->flash_msg;
			$isExpired = !empty( $flashMsg[ 'expires_at' ] )
						 && Services::Request()->ts() >= (int)$flashMsg[ 'expires_at' ];
			if ( $isExpired ) {
				$this->clearFlashMessage();
			}
			elseif ( isset( $flashMsg[ 'message' ] ) && \is_scalar( $flashMsg[ 'message' ] ) ) {
				$msg = [
					'message'    => (string)$flashMsg[ 'message' ],
					'error'      => !empty( $flashMsg[ 'error' ] ),
					'show_login' => !empty( $flashMsg[ 'show_login' ] ),
				];
			}
			else {
				$this->clearFlashMessage();
			}
		}
		return $msg;
	}

	private function clearFlashMessage() :self {
		$meta = self::con()->user_metas->current();
		if ( !empty( $meta ) ) {
			$meta->flash_msg = null;
		}
		return $this;
	}

	/**
	 * @return NoticeVO[]
	 */
	private function buildNotices() :array {
		$notices = \array_filter(
			\array_map(
				function ( NoticeVO $notice ) {
					$this->preProcessNotice( $notice );
					if ( $notice->display ) {
						try {
							$this->processNotice( $notice );
						}
						catch ( \Exception $e ) {
						}
					}
					return $notice;
				},
				$this->getAdminNotices()
			),
			fn( NoticeVO $notice ) => $notice->display,
		);

		$notices[] = $this->getFlashNotice();

		return \array_filter( $notices );
	}

	/**
	 * @return NoticeVO[]
	 */
	public function getAdminNotices() :array {
		return \array_map(
			fn( $noticeDef ) => ( new NoticeVO() )
				->applyFromArray(
					Services::DataManipulation()->mergeArraysRecursive( [
						'schedule'         => 'conditions',
						'type'             => 'promo',
						'plugin_page_only' => true,
						'valid_admin'      => true,
						'plugin_admin'     => 'yes',
						'can_dismiss'      => true,
						'per_user'         => false,
						'display'          => false,
						'min_install_days' => 0,
						'twig'             => true,
					], $noticeDef )
				),
			self::con()->cfg->configuration->admin_notices
		);
	}

	protected function preProcessNotice( NoticeVO $notice ) {
		$con = self::con();

		$installedAt = $con->comps->opts_lookup->getInstalledAt();
		if ( !empty( $installedAt ) ) {
			$installDays = (int)\round( ( Services::Request()->ts() - $installedAt )/\DAY_IN_SECONDS );

			$audienceReason = $this->audienceNonDisplayReason( $notice, $installDays );
			if ( $audienceReason !== '' ) {
				$notice->non_display_reason = $audienceReason;
			}
			elseif ( $this->count > 0 && $notice->type !== 'error' ) {
				$notice->non_display_reason = 'max_nonerror_count';
			}
			elseif ( $notice->can_dismiss && $this->isNoticeDismissed( $notice ) ) {
				$notice->non_display_reason = 'dismissed';
			}
			elseif ( !$this->isDisplayNeeded( $notice ) ) {
				$notice->non_display_reason = 'not_needed';
			}
			else {
				$this->count++;
				$notice->display = true;
				$notice->non_display_reason = 'n/a';
			}

			$notice->template = '/notices/'.$notice->id;
		}
	}

	/**
	 * Why a notice isn't for this request, by the page it's on, who's looking and how long the plugin has been
	 * installed; empty when it is. Whether it has been dismissed, or has anything to say, is for whoever shows it.
	 */
	public function audienceNonDisplayReason( NoticeVO $notice, int $installDays ) :string {
		$con = self::con();
		if ( $notice->plugin_page_only && !$con->isPluginAdminPageRequest() ) {
			$reason = 'plugin_page_only';
		}
		elseif ( $notice->type == 'promo' && !$con->comps->opts_lookup->showsInDashboard( EnumDashboardDisplay::NOTICES ) ) {
			$reason = 'promo_hidden';
		}
		elseif ( $notice->valid_admin && !$con->isValidAdminArea() ) {
			$reason = 'not_admin_area';
		}
		elseif ( $notice->plugin_admin == 'yes' && !$con->isPluginAdmin() ) {
			$reason = 'not_plugin_admin';
		}
		elseif ( $notice->plugin_admin == 'no' && $con->isPluginAdmin() ) {
			$reason = 'is_plugin_admin';
		}
		elseif ( $notice->min_install_days > 0 && $notice->min_install_days > $installDays ) {
			$reason = 'min_install_days';
		}
		else {
			$reason = '';
		}
		return $reason;
	}

	private function isNoticeDismissed( NoticeVO $notice ) :bool {
		$dismissedUser = $this->isNoticeDismissedForCurrentUser( $notice );

		$at = ( $this->getDismissed()[ $notice->id ] ?? 0 ) > 0;

		if ( !$notice->per_user && $dismissedUser && !$at ) {
			$this->setNoticeDismissed( $notice );
		}

		return $dismissedUser || $at;
	}

	private function isNoticeDismissedForCurrentUser( NoticeVO $notice ) :bool {
		$dismissed = false;

		$meta = self::con()->user_metas->current();
		if ( !empty( $meta ) ) {
			$noticeMetaKey = $this->getNoticeMetaKey( $notice );

			if ( isset( $meta->{$noticeMetaKey} ) ) {
				$dismissed = true;

				// migrate from old-style array storage to plain Timestamp
				if ( \is_array( $meta->{$noticeMetaKey} ) ) {
					$meta->{$noticeMetaKey} = $meta->{$noticeMetaKey}[ 'time' ];
				}
			}
		}

		return $dismissed;
	}

	public function setNoticeDismissed( NoticeVO $notice ) {
		$meta = self::con()->user_metas->current();
		$noticeMetaKey = $this->getNoticeMetaKey( $notice );

		if ( $notice->per_user ) {
			if ( !empty( $meta ) ) {
				$meta->{$noticeMetaKey} = Services::Request()->ts();
			}
		}
		else {
			$allDismissed = $this->getDismissed();
			$allDismissed[ $notice->id ] = Services::Request()->ts();
			self::con()->opts->optSet( 'dismissed_notices', $allDismissed );

			// Clear out any old
			if ( !empty( $meta ) ) {
				unset( $meta->{$noticeMetaKey} );
			}
		}
	}

	/**
	 * @return string[]
	 */
	public function getDismissed() :array {
		return self::con()->opts->optGet( 'dismissed_notices' );
	}

	private function getNoticeMetaKey( NoticeVO $notice ) :string {
		return 'notice_'.\str_replace( [ '-', '_' ], '', $notice->id );
	}

	/**
	 * @throws \Exception
	 */
	private function processNotice( NoticeVO $notice ) :void {
		switch ( $notice->id ) {
			case 'blockdown-active':
				$this->buildNotice_SiteLockdownActive( $notice );
				break;
			case 'override-forceoff':
				$this->buildNotice_OverrideForceoff( $notice );
				break;
			case 'admin-users-restricted':
				$this->buildNotice_AdminUsersRestricted( $notice );
				break;
			case 'certain-options-restricted':
				$this->buildNotice_CertainOptionsRestricted( $notice );
				break;
			default:
				throw new \Exception( 'Unsupported Notice ID: '.$notice->id ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal: processNotice() is only called by buildNotices(), which swallows it; never shown.
		}
	}

	private function buildNotice_OverrideForceoff( NoticeVO $notice ) {
		$name = self::con()->labels->Name;
		$notice->render_data = [
			'notice_attributes' => [],
			'strings'           => [
				'title'   => sprintf(
					'%s: %s',
					__( 'Warning', 'wp-simple-firewall' ),
					sprintf(
						/* translators: %s: plugin name */
						__( '%s is not protecting your site', 'wp-simple-firewall' ),
						$name
					)
				),
				'message' => sprintf(
				/* translators: %1$s: filename, %2$s: plugin name */
					__( 'Please delete the "%1$s" file to reactivate %2$s protection', 'wp-simple-firewall' ),
					'forceOff',
					$name
				),
				'delete'  => __( 'Click here to automatically delete the file', 'wp-simple-firewall' )
			],
		];
	}

	private function buildNotice_SiteLockdownActive( NoticeVO $notice ) {
		$notice->render_data = [
			'notice_attributes' => [],
			'strings'           => [
				'title'     => sprintf( '%s: %s', __( 'Warning', 'wp-simple-firewall' ), __( 'Site In Lockdown', 'wp-simple-firewall' ) ),
				'message'   => __( 'All access to your site is blocked.', 'wp-simple-firewall' ),
				'configure' => __( 'Configure lockdown', 'wp-simple-firewall' ),

			],
			'hrefs'             => [
				'configure' => self::con()->plugin_urls->lockdown()
			],
		];
	}

	private function buildNotice_CertainOptionsRestricted( NoticeVO $notice ) {
		$con = self::con();
		$notice->render_data = [
			'notice_attributes' => [],
			'strings'           => [
				/* translators: %s: plugin name */
				'title'          => sprintf( __( '%s Security Restrictions Applied', 'wp-simple-firewall' ), $con->labels->Name ),
				'notice_message' => __( 'Altering certain options has been restricted by your WordPress security administrator.', 'wp-simple-firewall' )
									.' '.__( 'Repeated failed attempts to authenticate will probably lock you out of this site.', 'wp-simple-firewall' )
			],
			'hrefs'             => [
				'setting_page' => sprintf(
					'<a href="%s" title="%s">%s</a>',
					esc_url( $con->plugin_urls->zone( Secadmin::Slug() ) ),
					esc_attr__( 'Admin Access Login', 'wp-simple-firewall' ),
					/* translators: %s: plugin name */
					esc_html( sprintf( __( 'Go here to manage settings and authenticate with the %s plugin.', 'wp-simple-firewall' ), $con->labels->Name ) )
				)
			]
		];
	}

	private function buildNotice_AdminUsersRestricted( NoticeVO $notice ) {
		$con = self::con();
		$notice->render_data = [
			'notice_attributes' => [], // TODO
			'strings'           => [
				/* translators: %s: plugin name */
				'title'          => sprintf( __( '%s Security Restrictions Applied', 'wp-simple-firewall' ), $con->labels->Name ),
				'notice_message' => __( 'Editing existing administrators, promoting existing users to the administrator role, or deleting administrator users is currently restricted.', 'wp-simple-firewall' )
									.' '.__( 'Please authenticate with the Security Admin system before attempting any administrator user modifications.', 'wp-simple-firewall' ),
				'unlock_link'    => $con->comps->sec_admin->unlockLink( __( 'Unlock Now', 'wp-simple-firewall' ) ),
			],
			'hrefs'             => [
				'setting_page' => sprintf(
					'<a href="%s" title="%s">%s</a>',
					esc_url( $con->plugin_urls->zone( Secadmin::Slug() ) ),
					esc_attr__( 'Security Admin Login', 'wp-simple-firewall' ),
					/* translators: %s: plugin name */
					esc_html( sprintf( __( 'Go here to manage settings and authenticate with the %s plugin.', 'wp-simple-firewall' ), $con->labels->Name ) )
				)
			]
		];
	}

	protected function isDisplayNeeded( NoticeVO $notice ) :bool {
		$con = self::con();
		switch ( $notice->id ) {
			case 'override-forceoff':
				$needed = $con->this_req->is_force_off && !$con->isPluginAdminPageRequest();
				break;
			case 'blockdown-active':
				$needed = $con->this_req->is_site_lockdown_active && !$con->isPluginAdminPageRequest();
				break;
			case 'admin-users-restricted':
				$needed = \in_array( Services::WpPost()
											 ->getCurrentPage(), self::con()->cfg->configuration->def( 'restricted_pages_users' ) );
				break;
			case 'certain-options-restricted':
				$def = $con->cfg->configuration->def( 'options_to_restrict' );
				$restricted = $def[ ( Services::WpGeneral()->isMultisite() ? 'wpms' : 'wp' ).'_pages' ] ?? [];
				$needed = empty( Services::Request()->query( 'page' ) )
						  && \in_array( Services::WpPost()->getCurrentPage(), $restricted );
				break;
			default:
				$needed = false;
				break;
		}
		return $needed;
	}
}
