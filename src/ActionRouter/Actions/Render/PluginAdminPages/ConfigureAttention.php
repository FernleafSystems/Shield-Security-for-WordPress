<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Options\ConfigurePanelBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;

/**
 * The Configure topics rated Critical or Important, as Configure itself rates them, with what the Actions Queue needs
 * to put each one right: what to do and why it matters (from each component that calls the topic out), the reasons
 * raised, and the settings that fix them along with the settings they sit beneath or have beneath them.
 *
 * @phpstan-type AttentionCallout array{
 *   status:'warning'|'critical',
 *   action:string,
 *   why:string,
 *   reasons:list<string>
 * }
 * @phpstan-type AttentionTopic array{
 *   goal:string,
 *   topic:string,
 *   label:string,
 *   icon_class:string,
 *   status:'warning'|'critical',
 *   summary:string,
 *   callouts:list<AttentionCallout>,
 *   option_keys:list<string>
 * }
 */
class ConfigureAttention {

	use PluginControllerConsumer;

	/**
	 * @var list<AttentionTopic>|null
	 */
	private ?array $topics = null;

	/**
	 * Critical topics first, then Important, each in Configure's own order.
	 * @return list<AttentionTopic>
	 */
	public function topics() :array {
		if ( $this->topics === null ) {
			$topics = [];
			foreach ( ( new ConfigureZoneTilesBuilder() )->build() as $tile ) {
				foreach ( $tile[ 'panel' ][ 'rows' ] as $row ) {
					if ( \in_array( $row[ 'status' ], [ 'warning', 'critical' ], true ) ) {
						$topics[] = $this->buildTopic( $row );
					}
				}
			}
			\usort( $topics, static fn( array $a, array $b ) :int => ( $a[ 'status' ] === 'critical' ? 0 : 1 ) <=> ( $b[ 'status' ] === 'critical' ? 0 : 1 ) );
			$this->topics = $topics;
		}
		return $this->topics;
	}

	/**
	 * @return 'critical'|'warning'|'good'
	 */
	public function level() :string {
		$topics = $this->topics();
		if ( empty( $topics ) ) {
			return 'good';
		}
		return $topics[ 0 ][ 'status' ];
	}

	/**
	 * @return AttentionTopic|null
	 */
	public function topic( string $goalKey, string $topicKey ) :?array {
		foreach ( $this->topics() as $topic ) {
			if ( $topic[ 'goal' ] === $goalKey && $topic[ 'topic' ] === $topicKey ) {
				return $topic;
			}
		}
		return null;
	}

	/**
	 * @param array{
	 *   key:string,
	 *   title:string,
	 *   status:'warning'|'critical',
	 *   raised:list<array{component:string,status:'warning'|'critical',reasons:list<string>}>,
	 *   config_action:array{data:array{configure_panel:string}}
	 * } $row
	 * @return AttentionTopic
	 */
	private function buildTopic( array $row ) :array {
		$con = self::con();
		[ $goalKey, $topicKey ] = \explode( ':', $row[ 'config_action' ][ 'data' ][ 'configure_panel' ] );

		// The settings that fix what's raised, with what they sit beneath and what they apply once on. Those beneath
		// that the site's plan doesn't include are left out: they don't apply, whatever they're set to.
		$reasonsByOption = ( new ConfigurePanelBuilder() )->raisedReasonsByOption( $goalKey, $topicKey );
		$raisedKeys = \array_keys( $reasonsByOption );
		$optionKeys = \array_values( \array_filter(
			ConfigureGoalPanels::withRelatedSettings( $goalKey, $topicKey, $raisedKeys ),
			static fn( string $key ) :bool => \in_array( $key, $raisedKeys, true ) || $con->opts->optHasAccess( $key )
		) );

		$raisedRows = $row[ 'raised' ];
		\usort( $raisedRows, static fn( array $a, array $b ) :int => ( $a[ 'status' ] === 'critical' ? 0 : 1 ) <=> ( $b[ 'status' ] === 'critical' ? 0 : 1 ) );

		// As in Configure, a reason is shown on the setting that puts it right. A callout says the rest: what's wrong
		// that no setting here puts right.
		$shownOnSettings = \array_merge( [], ...\array_values( $reasonsByOption ) );
		$callouts = [];
		foreach ( $raisedRows as $raised ) {
			$guidance = $con->comps->zones->getZoneComponent( $raised[ 'component' ] )->attentionGuidance();
			$callouts[] = [
				'status'  => $raised[ 'status' ],
				'action'  => $guidance[ 'action' ],
				'why'     => $guidance[ 'why' ],
				'reasons' => \array_values( \array_diff( $raised[ 'reasons' ], $shownOnSettings ) ),
			];
		}

		return [
			'goal'        => $goalKey,
			'topic'       => $topicKey,
			'label'       => $row[ 'title' ],
			'icon_class'  => $con->svgs->iconClass( ConfigureGoalPanels::goals()[ $goalKey ][ 'icon' ] ),
			'status'      => $row[ 'status' ],
			// The list says what's wrong in a line, from the topic's most severe callout: what's wrong overall, where
			// there's something, or else its first reason.
			'summary'     => $callouts[ 0 ][ 'reasons' ][ 0 ] ?? $raisedRows[ 0 ][ 'reasons' ][ 0 ] ?? '',
			'callouts'    => $callouts,
			'option_keys' => $optionKeys,
		];
	}
}
