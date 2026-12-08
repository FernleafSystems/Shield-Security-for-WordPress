<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Rules\Responses;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SilentCaptcha\Signals\BotSignalsRecord;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\BotSignal\BotSignalRecord;
use FernleafSystems\Wordpress\Plugin\Shield\Events\FillEventAuditParamsFromRequest;

/**
 * Acts on the firewall rules' outcome for this request. Each request writes one event and adds at most one offense:
 * - Block: `firewall_block`, then the block page;
 * - Offense: `firewall_offense`; the request carries on;
 * - Log: `firewall_hit`, with no offense.
 */
class FirewallRulesResponse extends FirewallBlock {

	public const SLUG = 'firewall_rules';

	private const EVENTS = [
		'block'   => 'firewall_block',
		'offense' => 'firewall_offense',
		'log'     => 'firewall_hit',
	];

	private ?BotSignalRecord $botSignals = null;

	/**
	 * Reads the outcome the firewall rules recorded as condition meta, which the block page and email alert read too.
	 * `fw_action` is recorded with every other field, so it's the one check that a firewall rule matched.
	 */
	public function execResponse() :void {
		$con = self::con();
		$meta = $con->rules->getConditionMeta()->getRawData();
		$action = $meta[ 'fw_action' ] ?? '';
		$event = self::EVENTS[ $action ] ?? null;
		if ( $event === null ) {
			return;
		}

		$con->comps->events->fireEvent( $event, ( new FillEventAuditParamsFromRequest() )
			->setThisRequest( $this->req )
			->run( $event, [
				'offense_count' => $action === 'log' ? 0 : 1,
				'block'         => false,
				'audit_params'  => [
					'name'     => $meta[ 'match_name' ],
					'term'     => $meta[ 'match_pattern' ],
					'param'    => $meta[ 'match_request_param' ],
					'arg'      => $meta[ 'fw_arg' ],
					'value'    => $meta[ 'match_request_value' ],
					'scan'     => $meta[ 'match_category' ],
					'type'     => $meta[ 'match_type' ],
					'rule_id'  => (string)$meta[ 'fw_rule_id' ],
					'action'   => $action,
					'visitor'  => $meta[ 'fw_level' ],
					'path'     => $meta[ 'fw_path' ],
					'others'   => $meta[ 'fw_others' ],
					// Only Block and Offense rows are reported, and Log hits mostly aren't written, so they skip the lookup.
					'captcha'  => $action === 'log' ? '' : $this->captchaState(),
					'standing' => $action === 'log' ? '' : $this->ipStanding(),
				],
			] )
		);

		if ( $action === 'block' ) {
			parent::execResponse();
		}
	}

	/**
	 * Whether this IP has passed silentCAPTCHA or ALTCHA.
	 */
	private function captchaState() :string {
		$record = $this->botSignals();
		return $record->notbot_at > 0 || $record->altcha_at > 0 ? 'passed' : 'none';
	}

	/**
	 * Offenses come first: an IP with offenses isn't trusted, whatever its reputation.
	 */
	private function ipStanding() :string {
		if ( $this->botSignals()->offense_at > 0 ) {
			return 'offenses';
		}
		return $this->req->is_ip_high_reputation ? 'high' : 'normal';
	}

	/**
	 * This IP's bot signals, read without storing anything when this request hasn't loaded them yet.
	 */
	private function botSignals() :BotSignalRecord {
		return $this->botSignals ??= $this->req->botsignal_record ?? ( new BotSignalsRecord() )->setIP( $this->req->ip )->load();
	}
}
