const { test, expect } = require( './support/shield-test' );
const { openShieldRoute } = require( './support/shield-browser' );

/**
 * Where a search result takes you: in Configure's search, a setting or a topic opens in place, and a page that has
 * its own screen (Hide Login) goes there. Both search boxes search from two characters, so "ip" can be searched.
 */

const diagnosis = ( page ) => page.locator( '[data-configure-diagnosis="1"]' );

function isSearchFor( response, renderSlug, query ) {
	const params = new URLSearchParams( response.request().postData() || '' );
	return params.get( 'render_slug' ) === renderSlug && params.get( 'search' ) === query;
}

async function configureSearch( page, query ) {
	await openShieldRoute( page, { nav: 'zones', nav_sub: 'overview' } );
	const response = page.waitForResponse( ( r ) => isSearchFor( r, 'render_configure_search_results', query ), { timeout: 20_000 } );
	await page.locator( '[data-configure-search-input="1"]' ).fill( query );
	await response;
	return page.locator( '[data-configure-search-body="1"] .shield-search-results__item' );
}

async function dialogSearch( page, query ) {
	await openShieldRoute( page, { nav: 'dashboard', nav_sub: 'overview' } );
	await page.locator( '#SuperSearchLaunchButton' ).click();
	const input = page.locator( '#ModalSuperSearchInput' );
	await expect( input ).toBeFocused();
	const response = page.waitForResponse( ( r ) => isSearchFor( r, 'render_super_search_results', query ), { timeout: 20_000 } );
	await input.fill( query );
	await response;
	return page.locator( '[data-super-search-body="1"] .shield-search-results__item' );
}

test( 'both search boxes search two letters', async ( { page } ) => {
	await expect( ( await configureSearch( page, 'ip' ) ).first() ).toBeVisible();
	await expect( ( await dialogSearch( page, 'ip' ) ).first() ).toBeVisible();
} );

test( 'a setting found in Configure opens in place, in its topic', async ( { page } ) => {
	const best = ( await configureSearch( page, 'pwned passwords' ) ).first();
	await best.click();

	await expect( diagnosis( page ) ).toHaveAttribute( 'data-configure-zone', 'accounts' );
	await expect( diagnosis( page ).locator( '[data-configure-row-key="passwords"] form.options_form_for--panel' ) ).toBeVisible();
} );

test( 'a topic found in Configure opens its row', async ( { page } ) => {
	const best = ( await configureSearch( page, 'rate limiting' ) ).first();
	await best.click();

	await expect( diagnosis( page ) ).toHaveAttribute( 'data-configure-zone', 'attacks' );
	await expect( diagnosis( page ).locator( '[data-configure-row-key="rate_limiting"] form.options_form_for--panel' ) ).toBeVisible();
} );

test( 'a page found in Configure goes to its own page', async ( { page } ) => {
	const best = ( await configureSearch( page, 'hide login' ) ).first();
	await expect( best ).toHaveAttribute( 'href', /nav_sub=loginhide/ );

	await Promise.all( [ page.waitForURL( /nav_sub=loginhide/ ), best.click() ] );
} );

test( 'both searches open alert switches in Reports settings', async ( { page } ) => {
	for ( const search of [ configureSearch, dialogSearch ] ) {
		const results = await search( page, 'firewall blocks' );
		const alert = results.and( page.locator( '[href*="config_item=instant_alert_firewall_block"]' ) ).first();
		await expect( alert ).toHaveAttribute( 'href', /workspace=settings/ );
		await alert.click();
		await expect( page.locator( '[data-reports-tabpanel="settings"] [name="instant_alert_firewall_block"][role="switch"]' ) ).toBeFocused();
	}
} );
