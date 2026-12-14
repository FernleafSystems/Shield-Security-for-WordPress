<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Reports\Contexts;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Email\AlertStyle;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Email\EmailBase;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Reporting\ReportVO;

abstract class EmailReportBase extends EmailBase {

	abstract public static function subject( ReportVO $report ) :string;

	protected function report() :ReportVO {
		return $this->action_data[ 'report' ];
	}

	protected function siteName() :string {
		return AlertStyle::siteName( $this->action_data[ 'home_url' ] );
	}

	protected function getEmailFlags() :array {
		return parent::getEmailFlags() + [ 'is_report' => true ];
	}

	protected function getRequiredDataKeys() :array {
		return [
			'home_url',
			'report',
		];
	}
}
