const { openShieldRoute, test, expect } = require( './support/shield-test' );
const { expectNoAxeViolations } = require( './support/accessibility' );
const { ActionsQueuePage } = require( './support/actions-queue-page' );
const {
	expectModalHiddenWithoutAriaModal,
	expectNamedDialog,
} = require( './support/modal-accessibility' );

// The diff table comes from the WP Hashes API as is. Its renderer (jfcherng/php-diff) leaves the line-number header
// cell empty on the side that lacks a line, as it does for any added line. That belongs in the API.
const API_DIFF_TABLE_RULES = [ 'empty-table-header' ];

async function waitForScanResultsTableRows( table ) {
	await expect( table ).toBeVisible();
	await expect.poll( async () => {
		if ( await table.locator( 'tbody td.dataTables_empty' ).count() > 0 ) {
			return 0;
		}
		return await table.locator( 'tbody tr' ).count();
	}, { timeout: 20_000 } ).toBeGreaterThan( 0 );
	await expect( table.locator( 'tbody td.dataTables_empty' ) ).toHaveCount( 0 );
}

function isScanItemAnalysisRequest( request ) {
	const postData = request.postData() || '';
	const params = new URLSearchParams( postData );
	return params.get( 'render_slug' ) === 'scanitemanalysis_container';
}

test( 'changes tab builds its diff only when first shown', async ( { page, fixtureApi } ) => {
	await fixtureApi.withActionsQueueFixture( 'direct_table', async ( fixture ) => {
		await openShieldRoute( page, { nav: 'scans', nav_sub: 'overview' } );
		await new ActionsQueuePage( page ).drillToDetail( fixture );
		const table = page.locator( '[data-scan-results-table="1"]' ).first();
		await waitForScanResultsTableRows( table );

		const diffRequests = [];
		page.on( 'request', ( request ) => {
			if ( new URLSearchParams( request.postData() || '' ).get( 'render_slug' ) === 'scanitemanalysis_diff' ) {
				diffRequests.push( request );
			}
		} );

		await table.locator( 'button[data-scan-result-action="view"]' ).first().click();
		const modal = page.locator( '#ShieldModalContainer.modal.show' );
		await expect( modal.locator( '#tabInfo' ) ).toBeVisible();
		expect( diffRequests ).toHaveLength( 0 );

		await modal.locator( '#tabInfo [data-scan-item-show-tab="tabDiff-tab"]' ).click();
		await expect( modal.locator( '#tabDiff-tab' ) ).toHaveAttribute( 'aria-selected', 'true' );
		const diffContainer = modal.locator( '#tabDiff [data-scan-item-diff="1"]' );
		await expect( diffContainer ).toHaveAttribute( 'data-scan-item-diff-state', 'loaded', { timeout: 30_000 } );
		await expect( diffContainer.locator( 'table.diff, .scan-item-diff-state__title' ).first() ).toBeVisible();
		expect( diffRequests ).toHaveLength( 1 );
		await expectNoAxeViolations( page, '#ShieldModalContainer', API_DIFF_TABLE_RULES );
		await test.info().attach( 'changes-tab', {
			body: await page.screenshot( { animations: 'disabled', path: test.info().outputPath( 'changes-tab.png' ) } ),
			contentType: 'image/png',
		} );

		await modal.locator( '#tabInfo-tab' ).click();
		await modal.locator( '#tabDiff-tab' ).click();
		await expect( diffContainer ).toHaveAttribute( 'data-scan-item-diff-state', 'loaded' );
		expect( diffRequests ).toHaveLength( 1 );
		await page.keyboard.press( 'Escape' );
	} );
} );

test( 'predicted clean files can be shown and hidden when no active findings remain', async ( { page, fixtureApi } ) => {
	await fixtureApi.withActionsQueueFixture( 'predicted_clean_only', async ( fixture ) => {
		await openShieldRoute( page, { nav: 'scans', nav_sub: 'overview' } );
		await page.getByRole( 'tab', { name: /Passing/ } ).click();
		await new ActionsQueuePage( page ).drillToDetail( { ...fixture, bucket_key: 'passing' } );
		const assessment = page.locator( 'button.scan-results-malware-assessment' );
		const show = page.getByRole( 'button', { name: 'Show predicted clean results' } );
		await expect( show ).toBeVisible();
		await expect( assessment ).toHaveCount( 0 );
		await show.press( 'Enter' );
		await expect( assessment ).toHaveCount( 1 );
		await expect( page.getByRole( 'button', { name: 'Hide predicted clean results' } ) ).toBeVisible();
		await page.getByRole( 'button', { name: 'Display results' } ).click();
		await page.locator( '[data-scan-results-display-option="include_predicted_clean"]' ).click();
		await expect( assessment ).toHaveCount( 0 );
	} );
} );

test( 'malware assessments open the matching details without changing row selection', async ( { page, fixtureApi } ) => {
	await fixtureApi.withActionsQueueFixture( 'malware_assessments', async ( fixture ) => {
		await openShieldRoute( page, { nav: 'scans', nav_sub: 'overview' } );
		await new ActionsQueuePage( page ).drillToDetail( fixture );
		const table = page.locator( '[data-scan-results-table="1"]' ).first();
		await waitForScanResultsTableRows( table );
		const assessments = table.locator( 'button.scan-results-malware-assessment' );
		await expect( assessments ).toHaveCount( 3 );
		const prediction = assessments.filter( { hasText: 'Predicted clean' } );
		await expect( prediction ).toHaveCount( 0 );
		await page.getByRole( 'button', { name: 'Show predicted clean results' } ).click();
		await expect( prediction ).toHaveCount( 1 );
		await expect( assessments ).toHaveCount( 4 );
		await expect( assessments.locator( '.text-bg-danger' ) ).toHaveCount( 1 );
		await expect( assessments.locator( '.text-bg-warning' ) ).toHaveCount( 1 );
		await expect( assessments.locator( '.text-bg-secondary' ) ).toHaveCount( 1 );
		await test.info().attach( 'malware-assessments-table', {
			body: await page.screenshot( { animations: 'disabled', fullPage: true, path: test.info().outputPath( 'malware-assessments-table.png' ) } ),
			contentType: 'image/png',
		} );
		// Existing DataTables selection is independent of the details action.
		await table.evaluate( ( element ) => globalThis.jQuery( element ).DataTable().row( 0 ).select() );
		const selectedIds = () => table.evaluate( ( element ) => globalThis.jQuery( element ).DataTable()
		.rows( { selected: true } ).data().toArray().map( ( row ) => row.rid ) );
		const selection = await selectedIds();
		const modal = page.locator( '#ShieldModalContainer.modal.show' );
		for ( const [ index, activation ] of [ [ 0, 'click' ], [ 1, 'Enter' ], [ 2, 'Space' ], [ 3, 'click' ] ] ) {
			const button = assessments.nth( index );
			const rid = await button.getAttribute( 'data-rid' );
			const file = await button.locator( 'xpath=ancestor::tr' ).locator( '.scan-results-file-cell button' ).textContent();
			const request = page.waitForRequest( isScanItemAnalysisRequest );
			if ( activation === 'click' ) {
				await button.click();
			}
			else {
				await button.focus();
				await page.keyboard.press( activation );
			}
			expect( new URLSearchParams( ( await request ).postData() ).get( 'rid' ) ).toBe( rid );
			await expect( modal.locator( '#tabInfo' ) ).toBeVisible();
			await expect( modal.locator( '#tabInfo' ) ).toContainText( file );
			await expectNamedDialog( page, modal );
			expect( await selectedIds() ).toEqual( selection );
			await expectNoAxeViolations( page, '#ShieldModalContainer' );
			await test.info().attach( `malware-assessment-details-${index}`, {
				body: await page.screenshot( { animations: 'disabled', path: test.info().outputPath( `malware-assessment-details-${index}.png` ) } ),
				contentType: 'image/png',
			} );
			await page.keyboard.press( 'Escape' );
			await expectModalHiddenWithoutAriaModal( page, '#ShieldModalContainer' );
			await expect( button ).toBeFocused();
		}
		await page.setViewportSize( { width: 768, height: 900 } );
		await test.info().attach( 'malware-assessments-table-narrow', {
			body: await page.screenshot( { animations: 'disabled', fullPage: true, path: test.info().outputPath( 'malware-assessments-table-narrow.png' ) } ),
			contentType: 'image/png',
		} );
		await assessments.last().click();
		await expect( modal.locator( '#tabInfo' ) ).toBeVisible();
		await expectNoAxeViolations( page, '#ShieldModalContainer' );
		await test.info().attach( 'malware-assessment-details-narrow', {
			body: await page.screenshot( { animations: 'disabled', path: test.info().outputPath( 'malware-assessment-details-narrow.png' ) } ),
			contentType: 'image/png',
		} );
		await page.keyboard.press( 'Escape' );
		await page.setViewportSize( { width: 1280, height: 720 } );
		await table.evaluate( ( element ) => new Promise( ( resolve ) => {
			globalThis.jQuery( element ).DataTable().ajax.reload( () => resolve(), false );
		} ) );
		const refreshed = assessments.first();
		await refreshed.click();
		await expect( modal.locator( '#tabInfo' ) ).toBeVisible();
		await page.keyboard.press( 'Escape' );
		await expect( refreshed ).toBeFocused();
	} );
} );

test( 'unavailable scan file download is disabled and skipped by keyboard navigation', async ( { page, fixtureApi } ) => {
	await fixtureApi.withActionsQueueFixture( 'unavailable_file_direct_table', async ( fixture ) => {
		await openShieldRoute( page, { nav: 'scans', nav_sub: 'overview' } );
		await new ActionsQueuePage( page ).drillToDetail( fixture );
		const table = page.locator( '[data-scan-results-table="1"]' ).first();
		await waitForScanResultsTableRows( table );
		const viewAction = table.locator( 'button[data-scan-result-action="view"]' ).first();
		await viewAction.click();
		const modal = page.locator( '#ShieldModalContainer.modal.show' );
		await expect( modal.locator( '#tabInfo' ) ).toBeVisible();
		const download = modal.locator( '.href-download' );
		await expect( download ).toHaveAccessibleName( /\S/ );
		await expect( download ).toHaveAttribute( 'aria-disabled', 'true' );
		await expect( download ).toHaveAttribute( 'tabindex', '-1' );
		await expect( download ).not.toHaveAttribute( 'disabled' );
		await expectNoAxeViolations( page, '#ShieldModalContainer' );
		for ( const width of [ 1280, 768 ] ) {
			await page.setViewportSize( { width, height: 900 } );
			await modal.locator( '.btn-close' ).focus();
			await page.keyboard.press( 'Shift+Tab' );
			await expect( download ).not.toBeFocused();
			await expect( modal.locator( '#tabInfo [data-scan-item-show-tab]' ).last() ).toBeFocused();
			await modal.locator( '.btn-close' ).focus();
			await page.keyboard.press( 'Tab' );
			await expect( modal.getByRole( 'tab', { selected: true } ) ).toBeFocused();
			await test.info().attach( `unavailable-modal-${width}`, {
				body: await page.screenshot( { animations: 'disabled', path: test.info().outputPath( `unavailable-modal-${width}.png` ) } ),
				contentType: 'image/png',
			} );
		}
		await page.keyboard.press( 'Escape' );
		await expect( viewAction ).toBeFocused();
		await viewAction.click();
		await expect( modal.locator( '#tabInfo' ) ).toBeVisible();
		await expect( download ).toHaveAttribute( 'aria-disabled', 'true' );
		await page.keyboard.press( 'Escape' );
		await expect( viewAction ).toBeFocused();
	} );
} );

test( 'scan item analysis keeps shared modal semantics after async content replacement', async ( { page, fixtureApi } ) => {
	await fixtureApi.withLicenseClearFixture( () => fixtureApi.withActionsQueueFixture( 'direct_table', async ( fixture ) => {
		const actionsQueuePage = new ActionsQueuePage( page );
		await openShieldRoute( page, {
			nav: 'scans',
			nav_sub: 'overview',
		} );

		await actionsQueuePage.drillToDetail( fixture );
		const table = page.locator( '[data-scan-results-table="1"]' ).first();
		await waitForScanResultsTableRows( table );

		const viewAction = table.locator( 'button[data-scan-result-action="view"]' ).first();
		await expect( viewAction ).toBeVisible();
		await expect( viewAction ).toHaveAttribute( 'type', 'button' );
		expect( await viewAction.getAttribute( 'href' ) ).toBeNull();
		const analysisRequest = page.waitForRequest( isScanItemAnalysisRequest, { timeout: 20_000 } );
		await viewAction.click();
		await analysisRequest;

		const modal = page.locator( '#ShieldModalContainer.modal.show' );
		await expect( modal ).toBeVisible();
		await expectNamedDialog( page, modal );

		await expect( modal.locator( '#tabInfo[role="tabpanel"]' ) ).toBeVisible( { timeout: 20_000 } );
		await expectNamedDialog( page, modal );
		await expectNoAxeViolations( page, '#ShieldModalContainer' );
		const tabs = modal.getByRole( 'tablist' ).getByRole( 'tab' );
		await expect( modal.locator( '#tabMalai-tab' ) ).toBeVisible();
		await tabs.first().focus();
		// Keyboard must work immediately after async insertion, before any tab is clicked.
		await page.keyboard.press( 'ArrowRight' );
		await expect( tabs.nth( 1 ) ).toBeFocused();
		await expect( tabs.nth( 1 ) ).toHaveAttribute( 'aria-selected', 'true' );
		await expect( modal.locator( '#tabContents' ) ).toBeVisible();
		await expectNoAxeViolations( page, '#ShieldModalContainer' );
		await page.keyboard.press( 'ArrowRight' );
		await expect( tabs.nth( 2 ) ).toBeFocused();
		await expect( tabs.nth( 2 ) ).toHaveAttribute( 'aria-selected', 'true' );
		await expect( modal.locator( '#tabDiff' ) ).toBeVisible();
		await expectNoAxeViolations( page, '#ShieldModalContainer', API_DIFF_TABLE_RULES );
		await page.keyboard.press( 'End' );
		await expect( tabs.last() ).toBeFocused();
		await expect( tabs.last() ).toHaveAttribute( 'aria-selected', 'true' );
		await page.keyboard.press( 'Home' );
		await expect( tabs.first() ).toBeFocused();
		await expect( modal.locator( '#tabInfo' ) ).toBeVisible();

		const downloadLink = modal.locator( '.href-download' );
		await expect( downloadLink ).toHaveAccessibleName( /\S/ );
		await expect( downloadLink ).toBeEnabled();
		await modal.locator( '.btn-close' ).focus();
		await page.keyboard.press( 'Shift+Tab' );
		await expect( downloadLink ).toBeFocused();
		const downloadedFile = page.waitForEvent( 'download' );
		await page.keyboard.press( 'Enter' );
		expect( await ( await downloadedFile ).failure() ).toBeNull();
		for ( const width of [ 1280, 768 ] ) {
			await page.setViewportSize( { width, height: 900 } );
			await tabs.first().focus();
			await page.keyboard.press( 'Home' );
			await expect( tabs.first() ).toHaveAttribute( 'aria-selected', 'true' );
			await expect( modal.locator( '#tabInfo' ) ).toBeVisible();
			await downloadLink.focus();
			await expect( downloadLink ).toBeFocused();
			await test.info().attach( `available-info-${width}`, {
				body: await page.screenshot( { animations: 'disabled', path: test.info().outputPath( `available-info-${width}.png` ) } ),
				contentType: 'image/png',
			} );
			await tabs.first().focus();
			await page.keyboard.press( 'ArrowRight' );
			await page.keyboard.press( 'Tab' );
			const code = modal.locator( '#tabContents pre' );
			await expect( code ).toBeFocused();
			if ( await code.evaluate( ( node ) => node.scrollWidth > node.clientWidth ) ) {
				await code.evaluate( ( node ) => { node.scrollLeft = 0; } );
				await page.keyboard.press( 'ArrowRight' );
				await expect.poll( () => code.evaluate( ( node ) => node.scrollLeft ) ).toBeGreaterThan( 0 );
			}
			await test.info().attach( `available-contents-${width}`, {
				body: await page.screenshot( { animations: 'disabled', path: test.info().outputPath( `available-contents-${width}.png` ) } ),
				contentType: 'image/png',
			} );
			await page.keyboard.press( 'Shift+Tab' );
			await expect( tabs.nth( 1 ) ).toBeFocused();
			await page.keyboard.press( 'ArrowRight' );
			await expect( tabs.nth( 2 ) ).toBeFocused();
			await expect( tabs.nth( 2 ) ).toHaveAttribute( 'aria-selected', 'true' );
			await expect( modal.locator( '#tabDiff' ) ).toBeVisible();
			await test.info().attach( `available-diff-${width}`, {
				body: await page.screenshot( { animations: 'disabled', path: test.info().outputPath( `available-diff-${width}.png` ) } ),
				contentType: 'image/png',
			} );
		}

		await modal.locator( '.btn-close' ).click();
		await expectModalHiddenWithoutAriaModal( page, '#ShieldModalContainer' );
		await expect( viewAction ).toBeFocused();

		await viewAction.click();
		await expect( modal.locator( '#tabInfo' ) ).toBeVisible();
		await tabs.first().focus();
		await page.keyboard.press( 'ArrowRight' );
		await expect( tabs.nth( 1 ) ).toBeFocused();
		await expect( modal.locator( '#tabContents' ) ).toBeVisible();
		await page.keyboard.press( 'Escape' );
		await expectModalHiddenWithoutAriaModal( page, '#ShieldModalContainer' );
		await expect( viewAction ).toBeFocused();
	} ) );
} );
