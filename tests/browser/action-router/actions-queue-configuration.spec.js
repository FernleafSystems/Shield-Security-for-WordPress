const { openShieldRoute, test, expect } = require( './support/shield-test' );
const { ActionsQueuePage } = require( './support/actions-queue-page' );

/**
 * While Configure calls anything out, the Actions Queue has one to-do for it, in Fix now while anything is Critical.
 * Its drawer lists the topics; a topic opens over the list with only the settings that put it right, and Back returns
 * to the list. Saving those settings returns to the list as it now stands, and the queue refreshes in place.
 * The fixture turns automatic IP blocking off (Critical) and password policies off (Important).
 */

const drawer = ( page ) => page.locator( '#AptoOffcanvas.show' );
const topicRow = ( page, topic ) => drawer( page ).locator( `[data-actions-queue-row-drawer*='"topic":"${topic}"']` );
const shownSettings = ( page ) => drawer( page ).locator( '[data-option-key]' )
	.evaluateAll( ( els ) => [ ...new Set( els.map( ( el ) => el.dataset.optionKey ) ) ] );

async function openTheTodo( page ) {
	await openShieldRoute( page, { nav: 'scans', nav_sub: 'overview' } );
	await new ActionsQueuePage( page ).showSectionsView();
	const fixNow = page.locator( '[data-actions-queue-section-key="critical"]' );
	// The row's name opens it.
	const opener = fixNow.locator( '.actions-queue-row__open[data-actions-queue-row-drawer*="offcanvas_configuration_issues"]' );
	await expect( opener ).toHaveCount( 1 );
	await opener.click();
	await expect( topicRow( page, 'ip_blocking' ) ).toBeVisible();
}

test( 'a topic opens over the list with only the settings that put it right, and Back returns to the list', async ( { page, fixtureApi } ) => {
	await fixtureApi.withActionsQueueFixture( 'configuration', async () => {
		await openTheTodo( page );
		await expect( drawer( page ).locator( '.offcanvas-back' ) ).toHaveCount( 0 );

		await topicRow( page, 'ip_blocking' ).click();
		const back = drawer( page ).locator( '.offcanvas-back' );
		await expect( back ).toBeVisible();
		await expect( back ).toHaveAccessibleName( /.+/ );
		await expect( back ).toBeFocused();
		await expect( drawer( page ).locator( '[data-option-key="transgression_limit"]' ).first() ).toBeVisible();
		expect( await shownSettings( page ) ).toEqual( [ 'transgression_limit' ] );

		await back.click();
		await expect( topicRow( page, 'passwords' ) ).toBeVisible();
		await expect( drawer( page ).locator( '.offcanvas-back' ) ).toHaveCount( 0 );

		// Closing leaves the drawers altogether, so the to-do opens on its list again.
		await topicRow( page, 'passwords' ).click();
		await expect( drawer( page ).locator( '.offcanvas-back' ) ).toBeVisible();
		// The list's drawer shows beneath this one, close button and all: this is the drawer's own.
		await page.locator( '#AptoOffcanvas.show > .offcanvas-header .btn-close' ).click();
		await expect( page.locator( '#AptoOffcanvas' ) ).not.toHaveClass( /\bshow\b/ );
		await page.locator( '[data-actions-queue-section-key="critical"] .actions-queue-row__open[data-actions-queue-row-drawer*="offcanvas_configuration_issues"]' ).click();
		await expect( topicRow( page, 'ip_blocking' ) ).toBeVisible();
		await expect( drawer( page ).locator( '.offcanvas-back' ) ).toHaveCount( 0 );
	} );
} );

test( 'saving a topic returns to the list as it now stands, and the queue refreshes in place', async ( { page, fixtureApi } ) => {
	await fixtureApi.withActionsQueueFixture( 'configuration', async () => {
		await openTheTodo( page );
		const navigations = [];
		page.on( 'framenavigated', ( frame ) => frame === page.mainFrame() && navigations.push( frame.url() ) );

		// Password policies come with the rules they enforce once on.
		await topicRow( page, 'passwords' ).click();
		await expect( drawer( page ).locator( '[data-option-key="enable_password_policies"]' ).first() ).toBeVisible();
		const settings = await shownSettings( page );
		expect( settings[ 0 ] ).toBe( 'enable_password_policies' );
		expect( settings.length ).toBeGreaterThan( 1 );

		await drawer( page ).locator( 'input[name="enable_password_policies"]' ).check();
		await drawer( page ).locator( 'form button[type="submit"]' ).click();

		await expect( topicRow( page, 'passwords' ) ).toHaveCount( 0, { timeout: 30_000 } );
		await expect( topicRow( page, 'ip_blocking' ) ).toBeVisible();
		await expect( drawer( page ).locator( '.offcanvas-back' ) ).toHaveCount( 0 );
		expect( navigations ).toEqual( [] );
	} );
} );
