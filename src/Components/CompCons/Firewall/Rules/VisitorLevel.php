<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules;

/**
 * A visitor's level for rule audiences and reports, taken from capabilities rather than role names so custom roles
 * work. Each visitor counts at the highest level they qualify for. Reliable only from `init`, and for REST requests
 * only once WordPress has authenticated them.
 */
final class VisitorLevel {

	public static function current() :string {
		if ( !is_user_logged_in() ) {
			return 'anon';
		}
		if ( current_user_can( 'manage_options' ) ) {
			return 'admin';
		}
		if ( current_user_can( 'edit_others_posts' ) ) {
			return 'editor';
		}
		if ( current_user_can( 'edit_posts' ) ) {
			return 'author';
		}
		return 'user';
	}
}
