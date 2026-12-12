<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Rules\Conditions;

use FernleafSystems\Wordpress\Plugin\Shield\Rules\Enum;
use FernleafSystems\Wordpress\Services\Services;

class IsBotOfType extends Base {

	use Traits\TypeBots;

	public function getDescription() :string {
		return __( 'Is visiting bot of the given type.', 'wp-simple-firewall' );
	}

	protected function execConditionCheck() :bool {
		return \in_array(
			$this->req->ip_id,
			Services::ServiceProviders()->getProvidersOfType( $this->p->match_type ),
			true
		);
	}

	public function getParamsDef() :array {
		$botTypes = [
			'search' => __( 'Search Engine', 'wp-simple-firewall' ),
			'uptime' => __( 'Uptime Monitoring', 'wp-simple-firewall' ),
		];
		return [
			'match_type' => [
				'type'        => Enum\EnumParameters::TYPE_ENUM,
				'type_enum'   => \array_keys( $botTypes ),
				'enum_labels' => $botTypes,
				'default'     => 'search',
				'label'       => __( 'Match Bot Type', 'wp-simple-firewall' ),
			],
		];
	}
}