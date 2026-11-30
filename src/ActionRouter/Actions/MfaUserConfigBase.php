<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Traits\ActiveWpUserConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Traits\AnyUserAuthRequired;

abstract class MfaUserConfigBase extends BaseAction {

	use ActiveWpUserConsumer;
	use AnyUserAuthRequired;

	/**
	 * A person's two-factor methods are part of the site's status when they're an administrator. They're set up and
	 * removed here, or imported, which saves its progress in Shield's settings and so marks the change too. The
	 * records written as people log in, such as one-time codes, don't change them.
	 */
	protected function postExec() {
		self::con()->comps->site_query->statusChanged();
	}
}
