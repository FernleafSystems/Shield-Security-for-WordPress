<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Sites;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\PluginImportExport_NetworkInviteRequest;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Diagnostics\HttpOutcome;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Services;

class SyncSiteInviteSender {

	use PluginControllerConsumer;

	/**
	 * @return array{result:string,http_status:int,error:string}
	 */
	public function send( string $clientUrl, int $timeout = QueueProcessor::INVITE_TIMEOUT ) :array {
		$http = Services::HttpRequest();
		try {
			$validator = new SyncSiteUrlValidator();
			$clientUrl = $validator->validateTrustedSyncUrl( $clientUrl );
			$masterUrl = $validator->validateTrustedSyncUrl( Services::WpGeneral()->getHomeUrl(), false );
		}
		catch ( \InvalidArgumentException $e ) {
			return [
				'result'      => InvitationMetadata::RESULT_URL_VALIDATION_FAILURE,
				'http_status' => 0,
				'error'       => $e->getMessage(),
			];
		}

		try {
			$targetUrl = self::con()->plugin_urls->noncedPluginAction(
				PluginImportExport_NetworkInviteRequest::class,
				$clientUrl
			);
			( new ScopedTargetHostRequest() )->run(
				$targetUrl,
				static fn() :bool => $http->post( $targetUrl, [
					'timeout'            => $timeout,
					'reject_unsafe_urls' => true,
					'body'               => [
						'master_url' => $masterUrl,
					],
				] )
			);
			$outcome = HttpOutcome::fromRequest( '', $http );
			$code = $outcome->status() ?? 0;
			$result = $code >= 200 && $code < 300
				? InvitationMetadata::RESULT_HTTP_RESPONSE
				: ( $outcome->hasResponse() ? InvitationMetadata::RESULT_HTTP_FAILURE : InvitationMetadata::RESULT_TRANSPORT_FAILURE );
			// WordPress quotes the whole request URL when it blocks an outbound request; the site's address is enough.
			$error = \str_replace( $targetUrl, $clientUrl, $outcome->errorMessage() );
		}
		catch ( \Throwable $e ) {
			$code = 0;
			$result = InvitationMetadata::RESULT_SENDER_FAILURE;
			$error = '';
		}

		return [
			'result'      => $result,
			'http_status' => $code,
			'error'       => $error,
		];
	}
}
