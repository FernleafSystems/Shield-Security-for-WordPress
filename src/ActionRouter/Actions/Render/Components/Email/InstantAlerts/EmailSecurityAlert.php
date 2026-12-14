<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Email\InstantAlerts;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Email\AlertStyle;
use FernleafSystems\Wordpress\Services\Services;

/**
 * @phpstan-import-type InstantAlertLine from EmailInstantAlertBase
 */
abstract class EmailSecurityAlert extends EmailInstantAlertBase {

	public const TEMPLATE = '/email/instant_alerts/security_alert.twig';
	protected const OPTION = '';

	/**
	 * @return array{category:string,title:string,intro:string,lines:list<InstantAlertLine>,review:string,review_url:string,note?:string,subject?:string|null}
	 */
	abstract protected function buildAlert( array $data ) :array;

	protected function getBodyData() :array {
		$alert = $this->buildAlert( $this->action_data[ 'alert_data' ] );
		return [
			'subject' => $alert[ 'subject' ] ?? $alert[ 'title' ],
			'strings' => [
				'category' => $alert[ 'category' ],
				'title'    => $alert[ 'title' ],
				'intro'    => $alert[ 'intro' ],
				'review'   => $alert[ 'review' ],
				'note'     => $alert[ 'note' ] ?? '',
			],
			'vars'    => [
				'site'       => (string)\preg_replace( '#^https?://#i', '', \rtrim( Services::WpGeneral()->getHomeUrl(), '/' ) ),
				'lines'      => $alert[ 'lines' ],
				'review_url' => $alert[ 'review_url' ],
			] + AlertStyle::forOption( static::OPTION ),
		];
	}

	protected function getEmailFlags() :array {
		return parent::getEmailFlags() + [ 'is_instant_alert' => true ];
	}
}
