<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Zones\Component;

use FernleafSystems\Wordpress\Plugin\Shield\Zones\Common\EnumEnabledStatus;

class WebApplicationFirewall extends Base {

	public function title() :string {
		return __( 'Web Application Firewall (WAF)', 'wp-simple-firewall' );
	}

	public function subtitle() :string {
		return __( 'Block requests to the site that contain suspicious data.', 'wp-simple-firewall' );
	}

	public function attentionGuidance() :array {
		return [
			'action' => __( 'Turn on the firewall rules', 'wp-simple-firewall' ),
			'why'    => __( 'Directory traversal and SQL queries in requests are common ways to attack a site. Each firewall rule blocks requests that try one of them.', 'wp-simple-firewall' ),
		];
	}

	protected function status() :array {
		$ruleStates = $this->firewallRuleStates();
		$status = parent::status();

		if ( \count( \array_filter( \array_intersect_key(
			$ruleStates,
			\array_filter(
				$this->firewallRuleDefinitions(),
				static fn( array $definition ) :bool => !empty( $definition[ 'primary' ] )
			)
		) ) ) === 0 ) {
			$status[ 'exp' ][] = __( 'No primary exploit-blocking firewall rules are enabled.', 'wp-simple-firewall' );
		}

		$isRaised = !empty( $status[ 'exp' ] );
		foreach ( \array_keys( \array_filter( $ruleStates, static fn( bool $enabled ) :bool => !$enabled ) ) as $ruleKey ) {
			if ( $this->firewallRuleDefinitions()[ $ruleKey ][ 'strong_only' ] ) {
				$status[ 'exp' ][] = $this->saidOnly( $this->ruleNotInterceptedExplanation( $ruleKey ) );
			}
			else {
				$status[ 'exp' ][] = $this->ruleNotInterceptedExplanation( $ruleKey );
				$isRaised = true;
			}
		}

		// Rules switched off are Important, whichever they are: none of them is Critical. A rule only the Strong
		// protection level turns on is only said, as the recommended level leaves it off.
		$status[ 'level' ] = $isRaised ? EnumEnabledStatus::OKAY : EnumEnabledStatus::GOOD;

		return $status;
	}

	/**
	 * Each rule is its own setting, so the reason is shown on that setting.
	 */
	private function ruleNotInterceptedExplanation( string $ruleKey ) :string {
		return $this->explanationFixedBy( sprintf(
			/* translators: %s: name of the firewall rule */
			__( "Requests that trigger the firewall rule '%s' aren't intercepted.", 'wp-simple-firewall' ),
			$this->firewallRuleDefinitions()[ $ruleKey ][ 'name' ]
		), $ruleKey );
	}

	/**
	 * @return array<string,bool>
	 */
	private function firewallRuleStates() :array {
		$states = [];
		foreach ( \array_keys( $this->firewallRuleDefinitions() ) as $ruleKey ) {
			$states[ $ruleKey ] = self::con()->opts->optIs( $ruleKey, 'Y' );
		}
		return $states;
	}

	/**
	 * strong_only: only the Strong protection level turns the rule on.
	 * @return array<string,array{name:string,primary:bool,strong_only:bool}>
	 */
	private function firewallRuleDefinitions() :array {
		return [
			'block_dir_traversal'    => [ 'name' => __( 'Directory Traversals', 'wp-simple-firewall' ), 'primary' => true, 'strong_only' => false ],
			'block_sql_queries'      => [ 'name' => __( 'SQL Queries', 'wp-simple-firewall' ), 'primary' => true, 'strong_only' => false ],
			'block_field_truncation' => [ 'name' => __( 'Field Truncation', 'wp-simple-firewall' ), 'primary' => false, 'strong_only' => false ],
			'block_php_code'         => [ 'name' => __( 'PHP Code', 'wp-simple-firewall' ), 'primary' => true, 'strong_only' => true ],
			'block_aggressive'       => [ 'name' => __( 'Aggressive Rules', 'wp-simple-firewall' ), 'primary' => false, 'strong_only' => true ],
		];
	}
}
