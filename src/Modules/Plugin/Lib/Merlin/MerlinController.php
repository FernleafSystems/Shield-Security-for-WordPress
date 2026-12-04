<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Merlin;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Exceptions\ActionException;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SetupGuideDataBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\Response;

class MerlinController {

	use PluginControllerConsumer;

	/**
	 * A step form is text fields only, and it's request input. One that holds anything else isn't a form a
	 * step sends, so it's refused here, once, and each step takes its fields as the text they are.
	 * The refusal says nothing of what was sent: field names are request input too, and the message is shown.
	 * @param array $form the submitted form, as it arrived
	 * @throws \Exception
	 */
	public function processFormSubmit( array $form ) :Response {
		if ( $form !== \array_filter( $form, '\is_string' ) ) {
			throw new ActionException( __( 'This form could not be read.', 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: MerlinAction returns it in an AJAX response, which the page shows as text.
		}

		$step = $form[ 'step_slug' ] ?? '';
		if ( $step === '' ) {
			throw new \Exception( __( 'No step configured for this form', 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: MerlinAction returns it in an AJAX response, which the page shows as text.
		}
		$handler = $this->getHandlerFromSlug( $step );
		if ( $handler === null ) {
			throw new \Exception( __( 'Invalid Step.', 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: MerlinAction returns it in an AJAX response, which the page shows as text.
		}
		return ( new $handler() )->processStepFormSubmit( $form );
	}

	/**
	 * The setup guide's steps are every step a form can be sent from.
	 * @return ?class-string<Steps\Base>
	 */
	private function getHandlerFromSlug( string $slug ) :?string {
		$theHandler = null;
		foreach ( SetupGuideDataBuilder::StepHandlers() as $handler ) {
			if ( $handler::SLUG === $slug ) {
				$theHandler = $handler;
				break;
			}
		}
		return $theHandler;
	}
}
