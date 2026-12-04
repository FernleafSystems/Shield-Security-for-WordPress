<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\UserMfa;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Traits\AnyUserAuthRequired;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Exceptions\ActionException;
use FernleafSystems\Wordpress\Services\Services;

class ConfigForm extends UserMfaBase {

	use AnyUserAuthRequired;

	public const SLUG = 'user_mfa_config_form';
	public const TEMPLATE = '/user/profile/mfa/main.twig';

	protected function getDefaults() :array {
		return [
			'user_id'  => Services::WpUsers()->getCurrentWpUserId(),
			'title'    => __( 'Multi-Factor Authentication', 'wp-simple-firewall' ),
			/* translators: %s: plugin name */
			'subtitle' => sprintf( __( 'Provided by %s', 'wp-simple-firewall' ), self::con()->labels->Name ),
		];
	}

	protected function getRenderData() :array {
		$WPU = Services::WpUsers();
		$currentUser = $WPU->getCurrentWpUser();
		$requestedUserID = $this->fields()->positiveInt( 'user_id', 0 );
		if ( $requestedUserID > 0 && $currentUser->ID !== $requestedUserID && !self::con()->this_req->is_security_admin ) {
			throw new ActionException( __( 'Invalid profile request.', 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Shown only through the action router: AJAX responses show it as text, and render() escapes it when printing.
		}

		$user = $requestedUserID > 0 ? $WPU->getUserById( $requestedUserID ) : $currentUser;

		$providerRenders = [];
		$providerVars = [];
		foreach ( $user instanceof \WP_User ? self::con()->comps->mfa->getProvidersAvailableToUser( $user ) : [] as $provider ) {
			$slug = $provider::ProviderSlug();
			$providerRenders[ $slug ] = $provider->renderUserProfileConfigFormField();
			if ( \method_exists( $provider, 'getJavascriptVars' ) ) {
				$providerVars[ $slug ] = $provider->getJavascriptVars();
			}
		}

		return apply_filters( 'shield/render_data_custom_profiles_mfa', [
			'content' => [
				'providers' => $providerRenders,
			],
			'flags'   => [
				'has_providers' => !empty( $providerRenders ),
				'logged_in'     => $user instanceof \WP_User,
			],
			'strings' => [
				'title'         => $this->fields()->string( 'title' ),
				'subtitle'      => $this->fields()->string( 'subtitle' ),
				'not_logged_in' => __( 'Not currently logged-in.', 'wp-simple-firewall' ),
				'no_providers'  => __( 'There are currently no 2FA providers available on your account.', 'wp-simple-firewall' ),
				'configure'     => __( 'Choose the two-factor methods your site offers', 'wp-simple-firewall' ),
			],
			'vars'    => [
				'providers'      => $providerVars,
				// With none to offer, whoever can change Shield's settings is shown where methods are turned on.
				'configure_href' => self::con()->isPluginAdmin() ? self::con()->plugin_urls->cfgForTopic( 'accounts', 'two_factor' ) : '',
			],
		] );
	}
}
