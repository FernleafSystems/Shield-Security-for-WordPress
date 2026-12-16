<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts;

/**
 * The configuration form and scan recommendations use the same primary choices.
 * The option spec still owns the stored keys, defaults and plan requirements.
 */
final class FileScanAreas {

	private const INTEGRITY = [ 'wp', 'plugins', 'themes' ];
	private const MALWARE = [ 'malware_php' ];
	public const PRIMARY = [ ...self::INTEGRITY, ...self::MALWARE ];

	/** @return array<string,string> */
	public static function labels() :array {
		return [
			'wp'          => __( 'WordPress core', 'wp-simple-firewall' ),
			'plugins'     => __( 'Plugins', 'wp-simple-firewall' ),
			'themes'      => __( 'Themes', 'wp-simple-firewall' ),
			'malware_php' => __( 'PHP malware', 'wp-simple-firewall' ),
			'wpcontent'   => __( 'WP Content directory', 'wp-simple-firewall' ),
			'wproot'      => __( 'WordPress site root', 'wp-simple-firewall' ),
		];
	}

	/** @return array<string,string> */
	public static function notes() :array {
		return [
			'wpcontent' => __( 'Files flagged only by this check share one Review next task.', 'wp-simple-firewall' ),
			'wproot'    => __( 'Unidentified root files appear with WordPress files in Fix now.', 'wp-simple-firewall' ),
		];
	}

	/** @return list<array{title:string,icon:string,description:string,areas:list<string>,optional:string}> */
	public static function groups() :array {
		return [
			[
				'title'       => __( 'File integrity', 'wp-simple-firewall' ),
				'icon'        => 'bi-shield-check',
				'description' => __( 'Shield looks for missing or unexpected files and checks for changes against trusted originals where available.', 'wp-simple-firewall' ),
				'areas'       => self::INTEGRITY,
				'optional'    => '',
			],
			[
				'title'       => __( 'Malware detection', 'wp-simple-firewall' ),
				'icon'        => 'bi-search',
				'description' => __( 'This checks PHP files for suspicious code even with both directory checks off.', 'wp-simple-firewall' ),
				'areas'       => self::MALWARE,
				'optional'    => '',
			],
			[
				'title'       => __( 'Unidentified files', 'wp-simple-firewall' ),
				'icon'        => 'bi-folder2-open',
				'description' => __( 'Plugins and hosts can create thousands of legitimate files. You’ll need to review unfamiliar files yourself.', 'wp-simple-firewall' ),
				'areas'       => [ 'wpcontent', 'wproot' ],
				'optional'    => __( 'Optional', 'wp-simple-firewall' ),
			],
		];
	}
}
