<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\ImportExport;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Options\OptionsFormFor;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts\BuildOptionsForDisplay;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\ImportExportProfiles\Ops\Record as ProfileRecord;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Profiles\{
	ProfileOptionsCatalog,
	ProfileRepository
};

/** @phpstan-import-type ProfileGroup from ProfileOptionsFormViewBuilder */
class ProfileOptionsForm extends \FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\BaseRender {

	public const SLUG = 'render_importexport_profile_options_form';
	public const TEMPLATE = '/components/importexport/profile_options_form.twig';

	/**
	 * @return array{flags:array{profile_available:false},strings:array{unavailable:string}}|array{
	 *   flags:array{profile_available:true,local:bool,include_ip_rules:bool,include_shortcuts:bool},
	 *   strings:array<string,string>,
	 *   imgs:array{svgs:array{sync:string}},
	 *   vars:array{
	 *     all_opts_keys:string[],form_context:'local_exclusions'|'import_export_profile',
	 *     options_save_action:string,transfer_action:string,transfer_group_action:string,
	 *     excluded_count:int,groups:list<ProfileGroup>
	 *   }
	 * }
	 */
	protected function getRenderData() :array {
		$con = self::con();
		$local = ( $this->action_data[ 'local_exclusions' ] ?? false ) === true;
		$catalog = new ProfileOptionsCatalog();
		$keys = $catalog->profileableKeys();
		$options = new BuildOptionsForDisplay( $keys );
		if ( $local ) {
			$excluded = $catalog->localExclusions();
		}
		else {
			$repo = new ProfileRepository();
			$profile = $repo->ensureDefaultProfile();
			if ( !( $profile instanceof ProfileRecord ) ) {
				return [
					'flags'   => [ 'profile_available' => false ],
					'strings' => [ 'unavailable' => __( 'Could not load the sync profile.', 'wp-simple-firewall' ) ],
				];
			}
			$config = $repo->configForProfile( $profile );
			$options->setValues( $config[ 'options' ] );
			$excluded = $config[ 'excluded' ];
		}
		$groups = ( new ProfileOptionsFormViewBuilder() )->build( $options->standard(), $keys, $excluded, $local );

		return [
			'strings' => OptionsFormFor::controlStrings() + [
				'profile_search_label'        => __( 'Search settings', 'wp-simple-firewall' ),
				'profile_empty_search'        => __( 'No settings match these filters.', 'wp-simple-firewall' ),
				'local_help'                  => __( 'Select options where you want to preserve your local configuration, ensuring that they’ll be excluded from any options imports into this site.', 'wp-simple-firewall' ),
				'local_preserved'             => __( 'Local option setting preserved during imports.', 'wp-simple-firewall' ),
				'local_overwritten'           => __( 'Local option setting overwritten during imports.', 'wp-simple-firewall' ),
				'local_value'                 => __( 'Current value', 'wp-simple-firewall' ),
				'excluded_only'               => __( 'Show excluded only', 'wp-simple-firewall' ),
				'exclude'                     => __( 'Exclude', 'wp-simple-firewall' ),
				'excluded'                    => __( 'Excluded', 'wp-simple-firewall' ),
				'count_label'                 => $local ? __( 'excluded', 'wp-simple-firewall' ) : __( 'included', 'wp-simple-firewall' ),
				'copy_label'                  => __( 'Copy settings from this site', 'wp-simple-firewall' ),
				'copy_confirm'                => __( 'Replace the sync profile values with this site’s settings? Profile exclusions will be preserved.', 'wp-simple-firewall' ),
				'discard_message'             => __( 'Discard unsaved profile values and sharing changes? Sync inclusion choices are already saved.', 'wp-simple-firewall' ),
				'discard_label'               => __( 'Discard changes', 'wp-simple-firewall' ),
				'copy_confirm_label'          => __( 'Copy', 'wp-simple-firewall' ),
				'request_failed'              => __( 'Could not confirm this change. Reopen the drawer to check before syncing.', 'wp-simple-firewall' ),
				'sync_include_option_label'   => __( 'Click to include in sync', 'wp-simple-firewall' ),
				'sync_exclude_option_label'   => __( 'Click to exclude from sync', 'wp-simple-firewall' ),
				'sync_include_group_label'    => $local ? __( 'Remove exclusions', 'wp-simple-firewall' ) : __( 'Click to include this group in sync', 'wp-simple-firewall' ),
				'sync_exclude_group_label'    => $local ? __( 'Exclude all', 'wp-simple-firewall' ) : __( 'Click to exclude this group from sync', 'wp-simple-firewall' ),
				'include_ip_rules'            => __( 'Share manual IP bypass rules with client sites', 'wp-simple-firewall' ),
				'include_ip_rules_help'       => __( 'Sites importing this profile receive these IP addresses and labels, including on one-time imports. Turning sharing off leaves previously imported rules in place.', 'wp-simple-firewall' ),
				'include_shortcuts'           => __( 'Share sidebar shortcuts with client sites', 'wp-simple-firewall' ),
				'include_shortcuts_help'      => __( 'Connected sites receive this site’s local shortcuts. Turning sharing off removes the shared shortcuts on the next sync. Each site keeps its own shortcuts.', 'wp-simple-firewall' ),
				'sync_profile_settings_title' => __( 'Shared with all clients using this profile', 'wp-simple-firewall' ),
				'sync_profile_settings_meta'  => __( 'Inclusion changes save automatically. Use Save Settings for values and sharing options. Shield waits at least a minute after the last change before notifying clients.', 'wp-simple-firewall' ),
			],
			'flags'   => [
				'profile_available' => true,
				'local'             => $local,
				'include_ip_rules'  => !$local && $config[ 'include_ip_rules' ],
				'include_shortcuts' => !$local && $config[ 'include_shortcuts' ],
			],
			'imgs'    => [
				'svgs' => [
					'sync' => $con->svgs->iconClass( 'arrow-repeat' ),
				],
			],
			'vars'    => [
				'all_opts_keys'          => $keys,
				'form_context'           => $local ? 'local_exclusions' : 'import_export_profile',
				'options_save_action'    => $local ? '' : 'profile_form_save',
				'transfer_action'        => $local ? 'local_exclusions' : 'profile_xfer_include_toggle',
				'transfer_group_action'  => $local ? 'local_exclusions' : 'profile_xfer_group_include_toggle',
				'excluded_count'         => \count( $excluded ),
				'groups'                 => $groups,
			],
		];
	}
}
