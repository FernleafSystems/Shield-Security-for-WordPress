const { openShieldRoute, test, expect } = require( './support/shield-test' );
const { ActionsQueuePage } = require( './support/actions-queue-page' );

/**
 * Every count of scan findings counts the same things: each malware file, and each plugin with changed files once
 * however many of its files changed. The fixture has two malware files and three plugins, one with two changed files.
 */

const section = ( page, key ) => page.locator( `[data-actions-queue-section-key="${key}"]` );
const counterNumber = async ( locator ) => Number( ( await locator.innerText() ).trim() );

/**
 * The count in each box's heading, whether the box holds rows of its own kind or one group listing its items.
 */
const boxHeadingCounts = ( lane ) => lane.locator( [
	'.actions-queue-box > .actions-queue-box__head .actions-queue-box-toggle__count',
	'.actions-queue-box > .actions-queue-row-group > .actions-queue-row-group__head .actions-queue-box-toggle__count',
].join( ', ' ) );

const adminBarCounter = ( page, idSuffix ) => page.locator( `#wpadminbar [id$="${idSuffix}"] > .ab-item .shield-counter` ).first();

/**
 * Hovering the plugin's name, then its Scan Results, opens the menu of scan results.
 */
async function showAdminBarScanResults( page ) {
	await page.locator( '#wpadminbar [id$="-adminbarmenu"] > .ab-item' ).first().hover();
	await page.locator( '#wpadminbar [id$="adminbarmenu-sub0"] > .ab-item' ).first().hover();
}

test( 'the queue, its boxes and the admin bar count scan findings in the same units', async ( { page, fixtureApi }, testInfo ) => {
	await fixtureApi.withActionsQueueFixture( 'scan_counts', async () => {
		await openShieldRoute( page, { nav: 'scans', nav_sub: 'overview' } );
		await new ActionsQueuePage( page ).showSectionsView();

		const fixNow = section( page, 'critical' );
		await expect( fixNow.locator( '[data-actions-queue-kind="malware"] .actions-queue-box__head .actions-queue-box-toggle__count' ) ).toHaveText( '2' );
		await expect( fixNow.locator( '[data-actions-queue-kind="plugins"] .actions-queue-box__head .actions-queue-box-toggle__count' ) ).toHaveText( '3' );

		// The lane's count is what its boxes' headings add up to.
		const laneCount = await counterNumber( fixNow.locator( '.actions-queue-section__count' ) );
		const boxCounts = await Promise.all( ( await boxHeadingCounts( fixNow ).all() ).map( counterNumber ) );
		expect( boxCounts.reduce( ( sum, count ) => sum + count, 0 ) ).toBe( laneCount );

		await page.screenshot( { path: testInfo.outputPath( 'fix-now.png' ), fullPage: true } );

		// The admin bar's menu counts them the same way.
		await expect( adminBarCounter( page, 'problems-scan-malware' ) ).toHaveText( '2' );
		await expect( adminBarCounter( page, 'problems-scan-plugin' ) ).toHaveText( '3' );
		const itemCounts = await Promise.all(
			( await page.locator( '#wpadminbar [id*="problems-scan-"] > .ab-item .shield-counter' ).all() ).map( counterNumber )
		);
		await expect( adminBarCounter( page, 'adminbarmenu-sub0' ) ).toHaveText( String( itemCounts.reduce( ( sum, count ) => sum + count, 0 ) ) );

		await showAdminBarScanResults( page );
		await expect( page.locator( '#wpadminbar [id$="problems-scan-plugin"]' ) ).toBeVisible();
		await page.screenshot( { path: testInfo.outputPath( 'admin-bar.png' ), clip: { x: 0, y: 0, width: 1280, height: 260 } } );
	} );
} );

test( 'putting findings right in the queue updates the admin bar menu in place', async ( { page, fixtureApi } ) => {
	await fixtureApi.withActionsQueueFixture( 'scan_counts', async ( fixture ) => {
		await openShieldRoute( page, { nav: 'scans', nav_sub: 'overview' } );
		const actionsQueuePage = new ActionsQueuePage( page );
		await actionsQueuePage.showSectionsView();
		await expect( adminBarCounter( page, 'problems-scan-malware' ) ).toHaveText( '2' );

		// Ignore both malware results from their table.
		await actionsQueuePage.drillToDetail( fixture );
		const detail = page.locator( '[data-actions-queue-detail="1"]' );
		await expect( detail.locator( '[data-scan-results-table="1"] tbody tr' ).first() ).toBeVisible();
		const refreshed = page.waitForResponse( ( response ) => response.ok()
			&& new URLSearchParams( response.request().postData() || '' ).get( 'ex' ) === 'actions_queue_refresh' );
		await detail.locator( '.scan-results-actions .all-ignore' ).first().click();
		await page.locator( '[data-shield-accessible-dialog="1"][aria-modal="true"] .shield-accessible-dialog__confirm' ).click();
		await refreshed;

		// Without a reload, malware leaves the menu and its total drops to the plugins left.
		await showAdminBarScanResults( page );
		await expect( page.locator( '#wpadminbar [id$="problems-scan-malware"]' ) ).toBeHidden();
		await expect( adminBarCounter( page, 'problems-scan-plugin' ) ).toHaveText( '3' );
		await expect( adminBarCounter( page, 'adminbarmenu-sub0' ) ).toHaveText( '3' );
	} );
} );
