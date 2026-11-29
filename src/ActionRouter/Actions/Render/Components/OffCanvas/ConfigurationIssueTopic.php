<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\OffCanvas;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\ActionData;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Options\OptionsFormFor;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\{
	ConfigureAttention,
	ConfigureGoalPanels,
	OperatorChromeContract
};
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Traits\SecurityAdminRequired;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Exceptions\ActionException;

/**
 * One Configure topic the configuration to-do lists, opened over the list: what to do about it and why it matters,
 * then only the settings that put it right (with the switches they sit beneath and the settings beneath them), and
 * the way to all of the topic's settings in Configure.
 */
class ConfigurationIssueTopic extends OffCanvasBase {

	use SecurityAdminRequired;

	public const SLUG = 'offcanvas_configuration_issue_topic';

	/**
	 * The request a row of the configuration to-do's drawer makes for its topic.
	 */
	public static function requestJsonFor( string $goalKey, string $topicKey ) :string {
		return OperatorChromeContract::encodeJson( ActionData::BuildAjaxRender( self::class, [
			'goal'  => $goalKey,
			'topic' => $topicKey,
		] ) );
	}

	protected function buildCanvasTitle() :string {
		return ConfigureGoalPanels::labels()[ 'topics' ][ $this->panelRef()[ 'topic' ] ][ 'label' ];
	}

	protected function buildCanvasBody() :string {
		$ref = $this->panelRef();
		$topic = ( new ConfigureAttention() )->topic( $ref[ 'goal' ], $ref[ 'topic' ] );

		$form = '';
		if ( $topic !== null && !empty( $topic[ 'option_keys' ] ) ) {
			$form = self::con()->action_router->render( OptionsFormFor::class, [
				'options'         => $topic[ 'option_keys' ],
				'form_context'    => 'offcanvas',
				'configure_panel' => $ref[ 'goal' ].':'.$ref[ 'topic' ],
			] );
		}

		return self::con()
				   ->comps
				   ->render
				   ->setTemplate( '/wpadmin/components/actions_queue/configuration_topic_drawer.twig' )
				   ->setData( [
					   'strings' => [
						   'critical'  => __( 'Critical', 'wp-simple-firewall' ),
						   'warning'   => __( 'Important', 'wp-simple-firewall' ),
						   'resolved'  => __( 'This no longer needs attention.', 'wp-simple-firewall' ),
						   'configure' => sprintf(
							   /* translators: %s: name of a group of settings, such as "Passwords" */
							   __( 'Open %s in Configure', 'wp-simple-firewall' ),
							   $this->buildCanvasTitle()
						   ),
					   ],
					   'vars'    => [
						   'icon_class' => self::con()->svgs->iconClass(
							   ConfigureGoalPanels::goals()[ $ref[ 'goal' ] ][ 'topics' ][ $ref[ 'topic' ] ][ 'icon' ]
						   ),
						   'callouts'   => $topic[ 'callouts' ] ?? [],
						   'form'       => $form,
					   ],
					   'hrefs'   => [
						   'configure' => self::con()->plugin_urls->cfgForTopic( $ref[ 'goal' ], $ref[ 'topic' ] ),
					   ],
				   ] )
				   ->render();
	}

	/**
	 * @return array{goal:string,topic:string}
	 * @throws ActionException
	 */
	private function panelRef() :array {
		$goalKey = $this->fields()->string( 'goal', '' );
		$topicKey = $this->fields()->string( 'topic', '' );
		if ( !isset( ConfigureGoalPanels::goals()[ $goalKey ][ 'topics' ][ $topicKey ] ) ) {
			throw new ActionException( 'A configuration topic must name a Configure goal and topic.' );
		}
		return [ 'goal' => $goalKey, 'topic' => $topicKey ];
	}
}
