<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Events;

use FernleafSystems\Utilities\Logic\ExecOnce;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\RequestFields;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Services;

class LoginSuccessRecorder {

	use ExecOnce;
	use PluginControllerConsumer;

	/** @var array{user_id:int,token:string,rotation:bool}|null */
	private ?array $candidate = null;

	/** @var array<int,array<string,bool>> */
	private array $recorded = [];

	protected function run() {
		add_action( 'set_logged_in_cookie', [ $this, 'onSetLoggedInCookie' ], 5, 6 );
		add_action( 'clear_auth_cookie', [ $this, 'onClearAuthCookie' ], 0 );
		// Shield's MFA challenge runs at 15 and invalidates the initial login token.
		add_action( 'wp_login', [ $this, 'onWpLogin' ], 20, 2 );
	}

	public function onSetLoggedInCookie( $cookie, $expire, $expiration, $userID, $scheme, $token ) :void {
		$this->candidate = null;
		$userID = RequestFields::PositiveIntFrom( $userID );
		if ( $userID !== null && \is_string( $token ) && $token !== '' ) {
			// During rotation Shield still holds the original session, whose token has already been destroyed.
			$session = self::con()->this_req->session;
			$this->candidate = [
				'user_id'  => $userID,
				'token'    => $token,
				'rotation' => $session !== null && $session->valid && $session->token !== $token
							  && ( $session->shield[ 'user_id' ] ?? 0 ) === $userID,
			];
			add_action( self::con()->prefix( 'pre_plugin_shutdown' ), [ $this, 'auditOutstandingLogin' ] );
		}
	}

	public function onClearAuthCookie() :void {
		$this->candidate = null;
	}

	public function onWpLogin( $username, $user ) :void {
		if ( $user instanceof \WP_User ) {
			$this->recordSuccessfulLogin( $user );
		}
	}

	/** Called only after wp_login interception or successful Shield MFA completion. */
	public function recordSuccessfulLogin( \WP_User $user ) :void {
		if ( $user->ID === ( $this->candidate[ 'user_id' ] ?? null ) && $this->claimCandidate() ) {
			self::con()->comps->events->fireEvent( 'login_success', [
				'audit_params' => [ 'subject_user_id' => $user->ID ],
			] );
			do_action( 'shield/login_success', $user );
		}
	}

	/** Some integrations issue a cookie without reaching wp_login. Audit only, before the logger flushes. */
	public function auditOutstandingLogin() :void {
		if ( $this->candidate === null || $this->candidate[ 'rotation' ] ) {
			return;
		}

		$userID = $this->candidate[ 'user_id' ];
		if ( isset( $this->recorded[ $userID ] ) || !$this->claimCandidate() || Services::WpUsers()->isProfilePage() ) {
			return;
		}

		// A still-valid incoming session for this account means a refresh, even if its cookie was reissued.
		$cookie = self::con()->this_req->request->cookie_copy[ LOGGED_IN_COOKIE ] ?? null;
		if ( \is_string( $cookie ) && $cookie !== '' ) {
			$incoming = wp_parse_auth_cookie( $cookie, 'logged_in' );
			if ( !empty( $incoming[ 'token' ] ) && \WP_Session_Tokens::get_instance( $userID )->verify( $incoming[ 'token' ] ) ) {
				return;
			}
		}

		$user = Services::WpUsers()->getUserById( $userID );
		if ( $user instanceof \WP_User ) {
			do_action( 'shield/login_success', $user );
		}
	}

	private function claimCandidate() :bool {
		if ( $this->candidate === null
			 || !$this->isAlreadyExecuted()
			 || !self::con()->comps->opts_lookup->isPluginEnabled()
			 || self::con()->this_req->is_force_off ) {
			return false;
		}

		$userID = $this->candidate[ 'user_id' ];
		$token = $this->candidate[ 'token' ];
		if ( isset( $this->recorded[ $userID ][ $token ] )
			 || !\WP_Session_Tokens::get_instance( $userID )->verify( $token ) ) {
			return false;
		}

		// Mark before dispatch so event listeners cannot reenter and count it again.
		$this->recorded[ $userID ][ $token ] = true;
		$this->candidate = null;
		return true;
	}
}
