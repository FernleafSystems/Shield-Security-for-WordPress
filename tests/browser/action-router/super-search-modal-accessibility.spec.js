const { test, expect } = require( './support/shield-test' );
const { expectNoAxeViolations } = require( './support/accessibility' );
const { openShieldRoute } = require( './support/shield-browser' );
const {
	expectModalHiddenWithoutAriaModal,
	expectNamedDialog,
} = require( './support/modal-accessibility' );

const SUPER_SEARCH_RENDER_SLUG = 'render_super_search_results';

function isSuperSearchResponseFor( response, search ) {
	const params = new URLSearchParams( response.request().postData() || '' );
	return params.get( 'render_slug' ) === SUPER_SEARCH_RENDER_SLUG
		&& params.get( 'search' ) === search;
}

async function submitSuperSearch( page, input, search ) {
	const response = page.waitForResponse(
		( candidate ) => isSuperSearchResponseFor( candidate, search ),
		{ timeout: 20_000 }
	);
	await input.fill( search );
	await input.press( 'End' );
	await response;
}

test( 'super search opens a named dialog and restores focus to launcher', async ( { page } ) => {
	await openShieldRoute( page, {
		nav: 'dashboard',
		nav_sub: 'overview',
	} );

	const launcher = page.locator( '#SuperSearchLaunchButton' );
	await expect( launcher ).toBeVisible();
	await launcher.click();

	const modal = page.locator( '#ModalSuperSearchBox.modal.show' );
	await expect( modal ).toBeVisible();
	await expectNamedDialog( page, modal, 'ModalSuperSearchTitle' );
	const input = page.locator( '#ModalSuperSearchInput' );
	await expect( input ).toBeFocused();
	await expect( input ).toHaveAccessibleName( /\S/ );
	await expectNoAxeViolations( page, '#ModalSuperSearchBox' );

	await submitSuperSearch( page, input, 'security' );
	await expect( modal.locator( '[data-super-search-body="1"] a' ).first() ).toBeVisible();
	await expectNoAxeViolations( page, '#ModalSuperSearchBox' );

	await submitSuperSearch( page, input, 'shieldguaranteedemptyreplacement987654321' );
	await expect( modal.locator( '[data-super-search-body="1"] h3' ) ).toHaveCount( 0 );
	await expect( modal.locator( '[data-super-search-body="1"] a' ) ).toHaveCount( 0 );
	await expect( modal.locator( '[data-super-search-body="1"] p' ).first() ).toBeVisible();
	await expectNoAxeViolations( page, '#ModalSuperSearchBox' );

	await modal.locator( '.shield-search-box__close' ).click();
	await expectModalHiddenWithoutAriaModal( page, '#ModalSuperSearchBox' );
	await expect( launcher ).toBeFocused();
} );

test( 'an IP address found by search opens its panel in place of the search dialog', async ( { page } ) => {
	await openShieldRoute( page, {
		nav: 'dashboard',
		nav_sub: 'overview',
	} );

	const launcher = page.locator( '#SuperSearchLaunchButton' );
	await launcher.click();
	const input = page.locator( '#ModalSuperSearchInput' );
	await expect( input ).toBeFocused();

	await submitSuperSearch( page, input, '203.0.113.5' );
	await page.locator( '#ModalSuperSearchBox .offcanvas_ip_analysis' ).first().click();

	await expect( page.locator( '#AptoOffcanvas.show' ) ).toBeVisible();
	await expectModalHiddenWithoutAriaModal( page, '#ModalSuperSearchBox' );

	await page.keyboard.press( 'Escape' );
	await expect( page.locator( '#AptoOffcanvas.show' ) ).toHaveCount( 0 );
	await expect( launcher ).toBeFocused();
} );

/**
 * A confirmation asked from inside the search dialog (Unblock, beside a blocked address) sits above it. The search
 * dialog pulls focus back into itself, so without care the confirmation can't be used by keyboard.
 */
test( 'a confirmation opened over the search dialog keeps keyboard focus', async ( { page } ) => {
	await openShieldRoute( page, {
		nav: 'dashboard',
		nav_sub: 'overview',
	} );

	await page.locator( '#SuperSearchLaunchButton' ).click();
	const input = page.locator( '#ModalSuperSearchInput' );
	await expect( input ).toBeFocused();

	const answer = page.evaluate( () => shieldServices.dialog().confirm( {
		message: 'Are you sure?',
		launcher: document.getElementById( 'ModalSuperSearchInput' ),
	} ) );
	const confirmDialog = page.locator( '[data-shield-accessible-dialog="1"]:not([aria-hidden="true"])' );
	await expect( confirmDialog ).toBeVisible();
	const focusInConfirm = () => page.evaluate(
		() => !!document.activeElement?.closest( '[data-shield-accessible-dialog="1"]' )
	);
	await expect.poll( focusInConfirm ).toBe( true );
	await page.keyboard.press( 'Tab' );
	expect( await focusInConfirm() ).toBe( true );
	await page.keyboard.press( 'Tab' );
	expect( await focusInConfirm() ).toBe( true );

	await page.keyboard.press( 'Escape' );
	expect( await answer ).toBe( false );
	await expect( input ).toBeFocused();
} );
