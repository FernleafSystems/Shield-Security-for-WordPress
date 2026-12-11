<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Admin;

/**
 * The names the Firewall Rules pages give rule IDs, families, actions and visitor levels.
 */
final class Labels {

	/**
	 * A rule's ID, marked up so it reads as an ID: HTML.
	 */
	public static function ruleCode( int $id ) :string {
		return '<code>'.$id.'</code>';
	}

	/**
	 * The line under a rule's name: its ID, then each of the parts given, such as its family. HTML.
	 */
	public static function ruleLine( int $id, string ...$parts ) :string {
		return \implode( ' · ', \array_merge(
			[ \sprintf( esc_html__( 'Rule ID %s', 'wp-simple-firewall' ), self::ruleCode( $id ) ) ],
			\array_map( 'esc_html', \array_filter( $parts, fn( string $part ) => $part !== '' ) )
		) );
	}

	public static function family( string $family ) :string {
		$families = [
			'generic'  => __( 'Generic Attack', 'wp-simple-firewall' ),
			'java'     => __( 'Java Attack', 'wp-simple-firewall' ),
			'lfi'      => __( 'Local File Inclusion', 'wp-simple-firewall' ),
			'nodejs'   => __( 'Node.js Attack', 'wp-simple-firewall' ),
			'php'      => __( 'PHP Injection', 'wp-simple-firewall' ),
			'protocol' => __( 'Protocol Violation', 'wp-simple-firewall' ),
			'rce'      => __( 'Remote Command Execution', 'wp-simple-firewall' ),
			'rfi'      => __( 'Remote File Inclusion', 'wp-simple-firewall' ),
			'scanner'  => __( 'Security Scanner', 'wp-simple-firewall' ),
			'session'  => __( 'Session Fixation', 'wp-simple-firewall' ),
			'sqli'     => __( 'SQL Injection', 'wp-simple-firewall' ),
			'xss'      => __( 'Cross-Site Scripting', 'wp-simple-firewall' ),
		];
		return $families[ $family ] ?? $family;
	}

	/**
	 * @return array<string, string> in the order the action select lists them
	 */
	public static function actions() :array {
		return [
			'block'   => __( 'Block', 'wp-simple-firewall' ),
			'offense' => __( 'Offense', 'wp-simple-firewall' ),
			'log'     => __( 'Log', 'wp-simple-firewall' ),
			'off'     => __( 'Off', 'wp-simple-firewall' ),
		];
	}

	public static function action( string $action ) :string {
		return self::actions()[ $action ] ?? $action;
	}

	public static function level( string $level ) :string {
		$levels = [
			'anon'   => __( 'anonymous', 'wp-simple-firewall' ),
			'user'   => __( 'subscriber', 'wp-simple-firewall' ),
			'author' => __( 'author', 'wp-simple-firewall' ),
			'editor' => __( 'editor', 'wp-simple-firewall' ),
			'admin'  => __( 'administrator', 'wp-simple-firewall' ),
		];
		return $levels[ $level ] ?? $level;
	}

	/**
	 * "12 anonymous, 2 author"
	 * @param array<string, int> $levels
	 */
	public static function levels( array $levels ) :string {
		$parts = [];
		foreach ( $levels as $level => $count ) {
			$parts[] = \sprintf( '%d %s', $count, self::level( (string)$level ) );
		}
		return \implode( ', ', $parts );
	}

	/**
	 * Where a request was sent, as the site's owner knows it, from its PathNormaliser path: a page, an AJAX or
	 * admin-post action, or a REST API route. A part that stands for any number shows as `*`.
	 * @return array{type:'page'|'ajax'|'post'|'rest', kind:string, label:string, name:string} kind as it reads within a
	 *                                                                                      sentence ("on page"), label
	 *                                                                                      as it starts one ("Page")
	 */
	public static function place( string $path ) :array {
		if ( \preg_match( '#/admin-(ajax|post)\.php\?action=(.+)$#', $path, $m ) === 1 ) {
			[ $type, $name ] = [ $m[ 1 ], $m[ 2 ] ];
		}
		else {
			$name = \str_replace( '{n}', '*', $path );
			[ $type, $name ] = \str_starts_with( $name, '/wp-json/' ) ? [ 'rest', \substr( $name, 8 ) ] : [ 'page', $name ];
		}
		[ $kind, $label ] = [
			'ajax' => [ __( 'AJAX action', 'wp-simple-firewall' ), __( 'AJAX action', 'wp-simple-firewall' ) ],
			'post' => [ __( 'admin-post action', 'wp-simple-firewall' ), __( 'Admin-post action', 'wp-simple-firewall' ) ],
			'rest' => [ __( 'REST API route', 'wp-simple-firewall' ), __( 'REST API route', 'wp-simple-firewall' ) ],
			'page' => [ __( 'page', 'wp-simple-firewall' ), __( 'Page', 'wp-simple-firewall' ) ],
		][ $type ];
		return [ 'type' => $type, 'kind' => $kind, 'label' => $label, 'name' => $name ];
	}

	/**
	 * The place within HTML, such as "page <code>/contact/</code>".
	 */
	public static function placeHtml( string $path ) :string {
		$place = self::place( $path );
		return \sprintf( '%s <code>%s</code>', esc_html( $place[ 'kind' ] ), esc_html( $place[ 'name' ] ) );
	}
}
