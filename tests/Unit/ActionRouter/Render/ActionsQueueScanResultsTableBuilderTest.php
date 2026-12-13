<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\ActionRouter\Render;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\{
	ActionsQueueScanResultsTableBuilder,
	ActionsQueueScanResultScopeStateBuilder,
	ScanResultsTableContractBuilder
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;

class ActionsQueueScanResultsTableBuilderTest extends BaseUnitTest {

	public function testWordpressQueueTablePassesTheNoticeContextWithoutAnExplicitFilter() :void {
		$table = $this->newBuilder()->buildWordpressTable();

		$this->assertSame( 'file_status', $table[ 'contract' ] ?? '' );
		$this->assertNull( $table[ 'action_data' ][ 'results_display_options' ] );
		$this->assertSame(
			ActionsQueueScanResultScopeStateBuilder::NOTICE_CONTEXT_ACTIONS_QUEUE,
			$table[ 'action_data' ][ 'scan_results_notice_context' ]
		);
	}

	public function testMalwareQueueTableForwardsThePredictionFilterToTheTableContract() :void {
		$options = [ 'include_predicted_clean' => true ];
		$table = $this->newBuilder()->buildMalwareTable( $options );

		$this->assertSame( 'malware', $table[ 'contract' ] ?? '' );
		$this->assertSame(
			$options,
			$table[ 'action_data' ][ 'results_display_options' ]
		);
		$this->assertSame(
			ActionsQueueScanResultScopeStateBuilder::NOTICE_CONTEXT_ACTIONS_QUEUE,
			$table[ 'action_data' ][ 'scan_results_notice_context' ]
		);
	}

	private function newBuilder() :ActionsQueueScanResultsTableBuilder {
		return new class(
			null,
			null,
			new class extends ScanResultsTableContractBuilder {
				public function buildFileStatus(
					string $subjectType,
					string $subjectId,
					string $fullLogHref,
					array $scanResultsActionData = []
				) :array {
					return [
						'contract'    => 'file_status',
						'action_data' => $scanResultsActionData,
					];
				}

				public function buildMalware( string $fullLogHref, array $scanResultsActionData = [] ) :array {
					return [
						'contract'    => 'malware',
						'action_data' => $scanResultsActionData,
					];
				}
			}
		) extends ActionsQueueScanResultsTableBuilder {
			protected function buildFullLogHref() :string {
				return '/queue/scans';
			}
		};
	}
}
