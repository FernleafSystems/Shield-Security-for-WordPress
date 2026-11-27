const { test, expect } = require( './support/shield-test' );
const { openShieldRoute } = require( './support/shield-browser' );

/**
 * Configure's Protection level tab: the setup guide's level picker, with nothing chosen, in place of the goals. A
 * level applied there is applied as the setup guide's step, and Configure opens again on the tab, showing the site
 * now matches it.
 */

const levelTab = ( page ) => page.locator( '[data-configure-tab="protection_level"]' );
const levelPanel = ( page ) => page.locator( '[data-configure-tabpanel="protection_level"]' );
const goals = ( page ) => page.locator( '[data-configure-section="drilldown"]' );

test( 'the tab shows the picker in place of the goals, and the goals come back', async ( { page } ) => {
	await openShieldRoute( page, { nav: 'zones', nav_sub: 'overview' } );
	await expect( levelPanel( page ) ).toBeHidden();

	await levelTab( page ).click();
	await expect( levelTab( page ) ).toHaveAttribute( 'aria-current', 'page' );
	await expect( levelPanel( page ) ).toBeVisible();
	await expect( goals( page ) ).toBeHidden();
	await expect( page.locator( '[data-configure-tabpanel="search"]' ) ).toBeHidden();
	await expect( levelPanel( page ).locator( '[data-protection-level][aria-pressed="true"]' ) ).toHaveCount( 0 );
	await expect( levelPanel( page ).locator( '[data-protection-levels-apply="1"]' ) ).toBeDisabled();

	await page.locator( '[data-configure-tab="login"]' ).click();
	await expect( page.locator( '[data-configure-tab="login"]' ) ).toHaveAttribute( 'aria-current', 'page' );
	await expect( goals( page ) ).toBeVisible();
	await expect( levelPanel( page ) ).toBeHidden();
	await expect( page.locator( '[data-configure-diagnosis="1"]' ).first() ).toBeVisible( { timeout: 20_000 } );

	await levelTab( page ).click();
	await page.locator( '[data-configure-tab="search"]' ).click();
	await expect( page.locator( '[data-configure-tabpanel="search"]' ) ).toBeVisible();
	await expect( goals( page ) ).toBeVisible();
} );

test( 'a level applied on the tab is the setup guide step done, and Configure opens again on the tab', async ( { page, fixtureApi } ) => {
	await fixtureApi.withSetupGuideStateFixture( 'protection_level', async () => {
		await openShieldRoute( page, { nav: 'zones', nav_sub: 'overview', tab: 'protection_level' } );
		await expect( levelPanel( page ) ).toBeVisible();

		// A level the site doesn't already match, so applying it changes something.
		const level = await levelPanel( page ).locator( '[data-protection-level-comparison]' ).evaluateAll(
			( lists ) => lists.find( ( list ) => list.querySelector( '.protection-levels__match' ) === null )
				?.dataset.protectionLevelComparison || ''
		);
		expect( level ).not.toBe( '' );

		await levelPanel( page ).locator( `[data-protection-level="${level}"]` ).click();
		await Promise.all( [
			page.waitForEvent( 'load', { timeout: 20_000 } ),
			levelPanel( page ).locator( '[data-protection-levels-apply="1"]' ).click(),
		] );

		await expect( page ).toHaveURL( /[?&]tab=protection_level/ );
		await expect( levelPanel( page ) ).toBeVisible();
		await expect( levelPanel( page ).locator( `[data-protection-level-comparison="${level}"] .protection-levels__match` ) ).toHaveCount( 1 );

		await openShieldRoute( page, { nav: 'zones', nav_sub: 'overview', setup_guide: 'open' } );
		await expect( page.locator( '[data-setup-guide-step="apply_security_profile"]' ) ).toHaveClass( /is-done/ );
	} );
} );
