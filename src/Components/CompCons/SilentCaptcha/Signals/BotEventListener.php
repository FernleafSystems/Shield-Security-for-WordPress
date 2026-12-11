<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SilentCaptcha\Signals;

use FernleafSystems\Utilities\Logic\ExecOnce;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\ErrorLog;
use IPLib\Factory;

class BotEventListener {

	use ExecOnce;
	use PluginControllerConsumer;

	protected function canRun() :bool {
		return !self::con()->this_req->is_trusted_request && self::con()->db_con->bot_signals->isReady();
	}

	protected function run() {
		add_action( 'shield/event', function ( string $event, array $meta = [] ) {
			if ( $event === 'bottrack_multiple' && !empty( $meta[ 'data' ][ 'events' ] ) ) {
				$this->fireEventsForIP( self::con()->this_req->ip, $meta[ 'data' ][ 'events' ] );
			}
			else {
				$ip = $this->ipForEvent( $event, $meta );
				if ( $ip !== null ) {
					$this->fireEventForIP( $ip, $event );
				}
			}
		}, 10, 2 );
	}

	/**
	 * Unblocking and whitelisting are signals of the address the event names, usually not the one making the request
	 * (an admin, or a site sending its whitelist). A range of more than one address names no one address, so it's a
	 * signal of none.
	 */
	private function ipForEvent( string $event, array $meta ) :?string {
		if ( \in_array( $event, [ 'ip_unblock', 'ip_bypass_add' ], true ) ) {
			$range = Factory::parseRangeString( (string)( $meta[ 'audit_params' ][ 'ip' ] ?? '' ) );
			return empty( $range ) || $range->getSize() > 1 ? null : $range->getStartAddress()->toString();
		}
		return self::con()->this_req->ip;
	}

	public function fireEventForIP( $ip, $event ) {
		$this->fireEventsForIP( $ip, [ $event ] );
	}

	public function fireEventsForIP( $ip, array $events ) {
		$signalFields = \array_values( \array_intersect_key( $this->getEventsToColumn(), \array_flip( $events ) ) );

		if ( !empty( $signalFields ) ) {
			try {
				( new BotSignalsRecord() )
					->setIP( $ip )
					->updateSignalFields( $signalFields );
			}
			catch ( \LogicException $e ) {
				ErrorLog::write( 'Error updating bot signal with column problem: '.$e->getMessage() );
			}
			catch ( \Exception $e ) {
			}
		}
	}

	/**
	 * @return string[]
	 */
	private function getEventsToColumn() :array {
		return \array_map(
			fn( $column ) => $column.'_at',
			[
				'bottrack_notbot'         => 'notbot',
				'bottrack_altcha'         => 'altcha',
				'frontpage_load'          => 'frontpage',
				'loginpage_load'          => 'loginpage',
				'bottrack_404'            => 'bt404',
				'bottrack_fakewebcrawler' => 'btfake',
				'bottrack_linkcheese'     => 'btcheese',
				'bottrack_loginfailed'    => 'btloginfail',
				'bottrack_xmlrpc'         => 'btxml',
				'bottrack_logininvalid'   => 'btlogininvalid',
				'bottrack_invalidscript'  => 'btinvalidscript',
				'block_author_fishing'    => 'btauthorfishing',
				'cooldown_fail'           => 'cooldown',
				'request_limit_exceeded'  => 'ratelimit',
				'spam_block_human'        => 'humanspam',
				'comment_markspam'        => 'markspam',
				'comment_unmarkspam'      => 'unmarkspam',
				'firewall_block'          => 'firewall',
				'firewall_offense'        => 'firewall',
				'ip_offense'              => 'offense',
				'ip_blocked'              => 'blocked',
				'ip_unblock'              => 'unblocked',
				'ip_bypass_add'           => 'bypass',
				'login_success'           => 'auth',
			]
		);
	}
}
