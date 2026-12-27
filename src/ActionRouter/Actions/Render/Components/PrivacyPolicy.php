<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Traits\AuthNotRequired;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Traits\SecurityAdminNotRequired;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\AuditTrail\Lib\ActivityLogRetentionPolicy;

class PrivacyPolicy extends \FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\BaseRender {

	use AuthNotRequired;
	use SecurityAdminNotRequired;

	public const SLUG = 'render_privacy_policy';
	public const TEMPLATE = '/snippets/privacy_policy.twig';

	protected function getRenderData() :array {
		$con = self::con();
		$white = $con->comps->whitelabel->isEnabled();
		$policy = ( new ActivityLogRetentionPolicy() )->policy();
		$retentionByLevel = $policy[ 'retention_seconds_by_level' ];
		$longestRetention = \max(
			\max( $retentionByLevel ),
			$policy[ 'high_value_retention_seconds' ],
			...\array_values( $policy[ 'retention_seconds_by_event' ] )
		);
		return [
			'name'             => $white ? $con->labels->Name : $con->cfg->menu[ 'title' ],
			'href'             => $white ? $con->labels->PluginURI : $con->cfg->meta[ 'privacy_policy_href' ],
			'audit_retention'  => [
				'info_hours'      => (int)\round( $retentionByLevel[ 'info' ]/\HOUR_IN_SECONDS ),
				'notice_days'     => \max( 1, (int)\round( $retentionByLevel[ 'notice' ]/\DAY_IN_SECONDS ) ),
				'warning_days'    => \max( 1, (int)\round( $retentionByLevel[ 'warning' ]/\DAY_IN_SECONDS ) ),
				'high_value_days' => (int)\round( $policy[ 'high_value_retention_seconds' ]/\DAY_IN_SECONDS ),
				'longest_days'    => (int)\round( $longestRetention/\DAY_IN_SECONDS ),
			],
			'strings'          => [
				'heading_security'           => __( 'Security', 'wp-simple-firewall' ),
				/* translators: %s: plugin name */
				'security_sentence_1'        => __( 'Our website uses specialist security software - %s.', 'wp-simple-firewall' ),
				'security_sentence_2'        => __( 'This helps to ensure data breaches do not occur and our website and data are protected against hacking attempts and intrusion.', 'wp-simple-firewall' ),
				/* translators: %s: plugin name */
				'security_sentence_3'        => __( '%s protects site visitors and works to block potential hacks while monitoring web traffic and filesystem changes.', 'wp-simple-firewall' ),
				/* translators: %s: plugin name */
				'learn_more_intro'           => __( 'To learn more about %s,', 'wp-simple-firewall' ),
				'learn_more_link'            => __( 'please follow this link', 'wp-simple-firewall' ),
				'heading_cookies'            => __( 'Cookies', 'wp-simple-firewall' ),
				/* translators: %s: plugin name */
				'cookies_item_1'             => __( 'The %s plugin never stores any sensitive, personally identifiable information in any cookie at any time.', 'wp-simple-firewall' ),
				/* translators: %s: plugin name */
				'cookies_item_2'             => __( 'In the case that the %s plugin needs to redirect a visitor or any request, it may use a cookie to prevent repeated/infinite redirect loops.', 'wp-simple-firewall' ),
				/* translators: %s: plugin name */
				'cookies_item_3'             => __( 'For registered/logged-in users, the %s plugin uses a cookie to track user sessions and control display of certain in-plugin admin notices.', 'wp-simple-firewall' ),
				'cookies_item_4_sentence_1'  => $this->visitorCheckSentence(),
				/* translators: %s: plugin name */
				'cookies_item_4_sentence_2'  => __( 'It may however use a cookie to register the closure of the %s security badge to prevent repeated display.', 'wp-simple-firewall' ),
				'heading_sessions'           => __( 'Data Storage: User Sessions', 'wp-simple-firewall' ),
				/* translators: %s: plugin name */
				'sessions_sentence_1'        => __( 'For logged-in users, the %s plugin stores information on the username, the IP address and the time of last login and last activity.', 'wp-simple-firewall' ),
				'sessions_sentence_2'        => __( 'This information is purged upon logout or data cleanup.', 'wp-simple-firewall' ),
				'heading_audit'              => __( 'Data Storage: Audit Trail', 'wp-simple-firewall' ),
				/* translators: %s: plugin name */
				'audit_intro'                => __( 'The %s plugin has an Audit Trail feature that will log the following information:', 'wp-simple-firewall' ),
				'audit_item_1'               => __( 'Audit Trail message that may include email addresses', 'wp-simple-firewall' ),
				'audit_item_2'               => __( 'Logged-in username (where applicable)', 'wp-simple-firewall' ),
				'audit_item_3'               => __( 'Originating IP address of the request', 'wp-simple-firewall' ),
				'audit_explanation_1'        => __( 'For logged-in users this represents information that may be used to locate (by IP address) and identify individuals and their activity on the site.', 'wp-simple-firewall' ),
				'audit_explanation_2'        => __( 'This information is stored for security purposes by the site administrator.', 'wp-simple-firewall' ),
				'audit_retention_sentence_1' => __( 'This data is retained using an automated policy based on event sensitivity and then purged from the database.', 'wp-simple-firewall' ),
				/* translators: %1$s: hours for low-signal events, %2$s: days for standard events, %3$s: days for warnings, %4$s: days for site changes */
				'audit_retention_sentence_2' => __( 'Typical retention periods are approximately %1$s hours for low-signal events, %2$s days for standard events, %3$s days for warnings and %4$s days for site changes.', 'wp-simple-firewall' ),
				/* translators: %s: longest configured event retention in days */
				'audit_retention_sentence_3' => __( 'Sign-ins and account changes may have different retention periods. The longest configured period is approximately %s days. The associated request and IP address are kept for at least as long as the event.', 'wp-simple-firewall' ),
			],
		];
	}

	private function visitorCheckSentence() :string {
		$opts = self::con()->comps->opts_lookup;
		if ( !$opts->enabledSilentCaptcha() ) {
			/* translators: %s: plugin name */
			return __( 'The %s plugin does not normally use cookies for unregistered site visitors.', 'wp-simple-firewall' );
		}
		if ( $opts->silentCaptchaMode() === 'cookie_free' ) {
			/* translators: %s: plugin name */
			return __( "The %s plugin checks whether site visitors are bots without using a cookie. Instead, it stores the times of its recent checks in the visitor's browser storage.", 'wp-simple-firewall' );
		}
		/* translators: %s: plugin name */
		return __( 'For unregistered site visitors, the %s plugin normally uses only a short-lived cookie, which helps check whether they are bots.', 'wp-simple-firewall' );
	}
}
