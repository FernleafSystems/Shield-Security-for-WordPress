<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Integrations\Lib\Bots\UserForms\Handlers;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SilentCaptcha\CoolDownHandler;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Integrations\Lib\Bots\Common\BaseBotDetectionController;

abstract class Base extends \FernleafSystems\Wordpress\Plugin\Shield\Modules\Integrations\Lib\Bots\Common\BaseHandler {

	private ?string $auditAction = null;

	private ?string $auditUser = null;

	protected function run() {
		$opts = self::con()->comps->opts_lookup;
		if ( $opts->enabledLoginProtectionArea( 'login' ) ) {
			$this->login();
		}
		if ( $opts->enabledLoginProtectionArea( 'register' ) ) {
			$this->register();
		}
		if ( $opts->enabledLoginProtectionArea( 'password' ) ) {
			$this->lostpassword();
		}
		$this->checkout();
	}

	protected function getCooldownContext() :string {
		return CoolDownHandler::CONTEXT_AUTH;
	}

	public function isEnabled() :bool {
		return parent::isEnabled() && ( !$this->isProOnly() || self::con()->caps->canThirdPartyScanUsers() );
	}

	protected function login() {
	}

	protected function register() {
	}

	protected function lostpassword() {
	}

	protected function checkout() {
	}

	public function getAuditAction() :string {
		return sprintf( '%s-%s', static::Slug(), empty( $this->auditAction ) ? 'unknown' : $this->auditAction );
	}

	public function getAuditUser() :string {
		return empty( $this->auditUser ) ? 'unknown' : $this->auditUser;
	}

	public function getHandlerController() :BaseBotDetectionController {
		return self::con()->comps->forms_users;
	}

	protected function setAuditAction( string $action ) :self {
		$this->auditAction = $action;
		return $this;
	}

	protected function setAuditUser( string $user ) :self {
		$this->auditUser = sanitize_user( $user );
		return $this;
	}

	protected function fireBotEvent() {
		self::con()->comps->events->fireEvent(
			sprintf( 'user_form_bot_%s', $this->isBot() ? 'fail' : 'pass' ),
			[
				'audit_params' => [
					'form_provider' => $this->getHandlerName(),
					'action'        => $this->getAuditAction(),
					'username'      => $this->getAuditUser(),
				]
			]
		);
	}

	protected function fireEventBlockLogin() {
		self::con()->comps->events->fireEvent( 'login_block' );
	}

	protected function fireEventBlockRegister() {
		self::con()->comps->events->fireEvent( 'block_register' );
	}

	protected function fireEventBlockLostpassword() {
		self::con()->comps->events->fireEvent( 'block_lostpassword' );
	}

	protected function fireEventBlockCheckout() {
		self::con()->comps->events->fireEvent( 'block_checkout' );
	}

	/**
	 * Shown to visitors by each form plugin, some as HTML and some as text, so translations are stripped of markup
	 * rather than escaped, which would show entities wherever it's treated as text.
	 */
	protected function getErrorMessage() :string {
		return wp_strip_all_tags( $this->isCoolDownBlockRequired() ?
			\implode( ' ', [
				__( 'Cooldown in effect.', 'wp-simple-firewall' ),
				/* translators: %s: number of seconds */
				sprintf( __( 'Please wait %s seconds before attempting this action again.', 'wp-simple-firewall' ), self::con()->comps->cool_down->cooldownRemaining( $this->getCooldownContext() ) )
			] )
			: sprintf(
				/* translators: %s: plugin name */
				__( '%s Bot Check Failed.', 'wp-simple-firewall' ),
				self::con()->labels->Name
			) );
	}
}
