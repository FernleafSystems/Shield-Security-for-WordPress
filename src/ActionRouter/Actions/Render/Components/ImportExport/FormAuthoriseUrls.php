<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\ImportExport;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\BaseRender;
use FernleafSystems\Wordpress\Services\Services;

class FormAuthoriseUrls extends BaseRender {

	public const SLUG = 'form_import_export_sites_authorise_urls';
	public const TEMPLATE = '/components/forms/import_export_sites_authorise_urls.twig';

	protected function getRenderData() :array {
		$con = self::con();
		$key = $con->comps->import_export->getImportExportSecretKey( true );
		$remaining = (int)$con->opts->optGet( 'importexport_secretkey_expires_at' ) - Services::Request()->ts();
		$hours = \intdiv( $remaining, \HOUR_IN_SECONDS );
		$minutes = \intdiv( $remaining, \MINUTE_IN_SECONDS );
		return [
			'vars'    => [
				'profile_url'       => $con->plugin_urls->syncProfile(),
				'master_secret_key' => $key,
			],
			'strings' => [
				'master_secret_key' => __( 'Master site secret key', 'wp-simple-firewall' ),
				'master_secret_help' => __( 'Share this key privately with the client administrator only.', 'wp-simple-firewall' ),
				'key_expiry'       => $hours > 0
					? sprintf(
						/* translators: %d: hours until the master site key expires. */
						_n( 'Key expires in %d hour.', 'Key expires in %d hours.', $hours, 'wp-simple-firewall' ),
						$hours
					)
					: sprintf(
						/* translators: %d: minutes until the master site key expires. */
						_n( 'Key expires in %d minute.', 'Key expires in %d minutes.', $minutes, 'wp-simple-firewall' ),
						$minutes
					),
				'copy_key'         => __( 'Copy key', 'wp-simple-firewall' ),
				'key_copied'       => __( 'Key copied.', 'wp-simple-firewall' ),
				'copy_manually'    => __( 'Copy the selected key manually.', 'wp-simple-firewall' ),
				'urls'             => __( 'Client site URLs', 'wp-simple-firewall' ),
				'urls_help'        => __( 'Enter one HTTP or HTTPS site URL per line. Localhost and private IP addresses are not allowed.', 'wp-simple-firewall' ),
				'urls_placeholder' => "https://example.com\nhttps://example.org/",
				'send_invites'     => __( 'Send an invitation to each site.', 'wp-simple-firewall' ),
				'confirm'          => __( 'I trust these sites to receive the settings in my sync profile.', 'wp-simple-firewall' ),
				'profile'          => __( 'Configure sync profile', 'wp-simple-firewall' ),
				'profile_help'     => __( 'Changes apply to all sites using this profile. Use Back to finish adding sites.', 'wp-simple-firewall' ),
				'invite'           => __( 'Send invitations', 'wp-simple-firewall' ),
				'error'            => __( 'Shield could not confirm which sites were added. Reload the list before trying again.', 'wp-simple-firewall' ),
				'submit'           => __( 'Add sites', 'wp-simple-firewall' ),
			],
		];
	}
}
