<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons;

use FernleafSystems\Utilities\Logic\ExecOnce;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Exceptions\ActionException;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Email\EmailVO;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Email\NotificationEmail;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\ErrorLog;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\Text\SafeDisplayText;
use FernleafSystems\Wordpress\Services\Services;

class InstantAlertsCon {

	use ExecOnce;
	use PluginControllerConsumer;

	private ?array $alerts = null;

	protected function canRun() :bool {
		return self::con()->comps->opts_lookup->isPluginEnabled();
	}

	protected function run() {
		if ( empty( $this->getAlertHandlers() ) ) {
			if ( !empty( $this->getAlertsData() ) ) {
				$this->setAlertsData( [] );
			}
		}
		else {
			foreach ( $this->getAlertHandlers() as $alert ) {
				$alert->execute();
			}

			if ( !empty( $this->getAlertsData() ) ) {
				$hook = self::con()->prefix( 'instant_alerts_send' );
				if ( !wp_next_scheduled( $hook ) ) {
					wp_schedule_single_event( Services::Request()->ts() + 30, $hook );
				}

				add_action( $hook, function () {
					$this->sendAlerts();
				} );
			}
		}
	}

	private function sendAlerts() :void {
		$retained = [];
		$toSend = [];
		foreach ( $this->getAlertsData() as $handlerClass => $alertGroupData ) {
			$handler = $this->getAlertHandlers()[ $handlerClass ] ?? null;
			if ( $handler === null || empty( $alertGroupData ) ) {
				continue;
			}
			if ( $handler->isSendHeld() ) {
				$retained[ $handlerClass ] = $alertGroupData;
			}
			else {
				$toSend[ $handlerClass ] = $alertGroupData;
			}
		}
		$this->setAlertsData( $retained );
		foreach ( $toSend as $handlerClass => $alertGroupData ) {
			$this->sendAlert( $this->getAlertHandlers()[ $handlerClass ], $alertGroupData );
		}
	}

	/**
	 * @param InstantAlerts\Handlers\AlertHandlerBase|mixed $handler
	 */
	public function getAlertsDataFor( $handler ) :array {
		$all = $this->getAlertsData();
		$class = \get_class( $handler );
		if ( !isset( $all[ $class ] ) ) {
			$all[ $class ] = \array_fill_keys( $handler->alertDataKeys(), [] );
		}
		return $all[ $class ];
	}

	/**
	 * @param InstantAlerts\Handlers\AlertHandlerBase|mixed $handler
	 */
	public function updateAlertDataFor( $handler, array $alertGroupData ) :bool {
		$dataForHandler = $this->getAlertsDataFor( $handler );
		foreach ( $alertGroupData as $type => $alertGroupDatum ) {
			$dataForHandler[ $type ] = $this->mergeAlertGroupData(
				$dataForHandler[ $type ] ?? [],
				$alertGroupDatum
			);
		}
		$dataForHandler = \array_filter( \array_intersect_key( $dataForHandler, \array_flip( $handler->alertDataKeys() ) ) );

		$this->setAlertsData( \array_merge( $this->getAlertsData(), [ \get_class( $handler ) => $dataForHandler ] ) );

		if ( $handler->isImmediateAlert() && !$handler->isSendHeld() ) {
			return $this->sendAlertFor( $handler );
		}

		return false;
	}

	/**
	 * @return InstantAlerts\Handlers\AlertHandlerBase[]
	 */
	private function getAlertHandlers() :array {
		if ( $this->alerts === null ) {
			$this->alerts = [];

			$alertOptions = \array_filter( \array_keys( self::con()->cfg->configuration->options ), function ( string $key ) {
				return \str_starts_with( $key, 'instant_alert_' );
			} );

			foreach ( $alertOptions as $alertKey ) {
				if ( $alertKey === 'instant_alert_vulnerabilities' ) {
					// Pre-upgrade alerts already have notified_at set. Drain them once, without collecting again.
					if ( empty( $this->getAlertsData()[ InstantAlerts\Handlers\AlertHandlerVulnerabilities::class ] )
						 || !self::con()->opts->optIs( 'scan_alert_vulnerabilities', 'email' ) ) {
						continue;
					}
				}
				elseif ( !self::con()->opts->optHasAccess( $alertKey ) || !self::con()->opts->optIs( $alertKey, 'email' ) ) {
					continue;
				}
				/** @var ?class-string<InstantAlerts\Handlers\AlertHandlerBase> $handler */
				$handler = $this->enumHandlers()[ \str_replace( 'instant_alert_', '', $alertKey ) ] ?? null;
				if ( !empty( $handler ) ) {
					$this->alerts[ $handler ] = new $handler();
				}
			}
		}
		return $this->alerts;
	}

	private function enumHandlers() :array {
		return [
			'admin_login'        => InstantAlerts\Handlers\AlertHandlerAdminLogin::class,
			'admins'             => InstantAlerts\Handlers\AlertHandlerAdmins::class,
			'filelocker'         => InstantAlerts\Handlers\AlertHandlerFileLocker::class,
			'firewall_block'     => InstantAlerts\Handlers\AlertHandlerFirewallBlock::class,
			'hidden_plugins'     => self::con()->caps->canDetectCloakedPlugins()
				? InstantAlerts\Handlers\AlertHandlerCloakedPlugins::class : null,
			'vulnerabilities'    => InstantAlerts\Handlers\AlertHandlerVulnerabilities::class,
			'shield_deactivated' => InstantAlerts\Handlers\AlertHandlerShieldDeactivated::class,
		];
	}

	private function getAlertsData() :array {
		return self::con()->opts->optGet( 'instant_alerts_data' );
	}

	private function setAlertsData( array $data ) :void {
		self::con()->opts->optSet( 'instant_alerts_data', \array_intersect_key( $data, $this->getAlertHandlers() ) );
	}

	/**
	 * @param array<int|string,mixed> $existing
	 * @param array<int|string,mixed> $incoming
	 * @return array<int|string,mixed>
	 */
	private function mergeAlertGroupData( array $existing, array $incoming ) :array {
		$shouldMergeAssociatively = ( $existing !== [] && !$this->isListArray( $existing ) )
									|| ( $incoming !== [] && !$this->isListArray( $incoming ) );

		if ( $shouldMergeAssociatively ) {
			return \array_merge( $existing, $incoming );
		}

		return \array_values( \array_unique( \array_merge( $existing, $incoming ), \SORT_REGULAR ) );
	}

	/**
	 * @param array<int|string,mixed> $items
	 */
	private function isListArray( array $items ) :bool {
		return $items === [] || \array_keys( $items ) === \range( 0, \count( $items ) - 1 );
	}

	/**
	 * @param InstantAlerts\Handlers\AlertHandlerBase|mixed $handler
	 */
	private function sendAlertFor( $handler ) :bool {
		$allAlerts = $this->getAlertsData();
		$handlerClass = \get_class( $handler );
		$alertGroupData = $allAlerts[ $handlerClass ] ?? [];

		unset( $allAlerts[ $handlerClass ] );
		$this->setAlertsData( $allAlerts );

		return $this->sendAlert( $handler, $alertGroupData );
	}

	private function sendAlert( InstantAlerts\Handlers\AlertHandlerBase $handler, array $alertGroupData ) :bool {
		$alertGroupData = $handler->alertDataStillToSend( $alertGroupData );
		if ( $alertGroupData === [] ) {
			return false;
		}

		try {
			$render = self::con()->action_router->action( Render::class, [
				'render_action_slug' => $handler->alertAction(),
				'render_action_data' => [ 'alert_data' => $alertGroupData ],
			] )->payload();
		}
		catch ( ActionException $e ) {
			ErrorLog::write( $e->getMessage() );
			return false;
		}
		if ( $render[ 'render_error' ] || $render[ 'render_output' ] === '' ) {
			ErrorLog::write( 'Failed to render '.$handler->alertAction() );
			return false;
		}

		$title = $handler->alertTitle();
		// Previously queued vulnerability alerts still use the original template.
		$subject = $render[ 'render_data' ][ 'body' ][ 'subject' ] ?? $title;
		return NotificationEmail::send(
			EmailVO::Factory(
				self::con()->comps->opts_lookup->getReportEmail(),
				'— '.SafeDisplayText::inline( $subject, 200 ),
				$render[ 'render_output' ]
			),
			// The firewall response already logs its own success or failure.
			$handler instanceof InstantAlerts\Handlers\AlertHandlerFirewallBlock ? null : $title
		);
	}
}
