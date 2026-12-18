const { openShieldRoute, test, expect } = require( './support/shield-test' );
const { expectNoAxeViolations } = require( './support/accessibility' );

test( 'expanded privacy rows align their logging columns and stack on phones', async ( { page } ) => {
	await page.setViewportSize( { width: 1280, height: 900 } );
	await openShieldRoute( page, { nav: 'reports', nav_sub: 'overview', workspace: 'privacy' } );
	const report = page.locator( '[data-reports-tabpanel="privacy"]' );
	const rows = report.locator( 'section details:visible' );
	await expect( rows.first() ).toBeVisible();
	const positions = [];
	for ( const row of await rows.all() ) {
		await row.locator( 'summary' ).click();
		const columns = row.locator( '.shield-privacy__detail > div' );
		const why = await columns.first().boundingBox();
		const logging = await columns.last().boundingBox();
		expect( logging.y ).toBeCloseTo( why.y, 0 );
		positions.push( [ logging.x, logging.width ] );
	}
	expect( positions.length ).toBeGreaterThan( 1 );
	for ( const position of positions ) {
		expect( position ).toEqual( positions[ 0 ] );
	}

	await page.setViewportSize( { width: 390, height: 844 } );
	const expanded = report.locator( 'section details[open]' ).last();
	const columns = expanded.locator( '.shield-privacy__detail > div' );
	const why = await columns.first().boundingBox();
	const logging = await columns.last().boundingBox();
	expect( logging.y ).toBeGreaterThanOrEqual( why.y + why.height );
	expect( logging.x ).toBeCloseTo( why.x, 0 );
} );

test( 'opening a privacy row keeps earlier rows open and in place', async ( { page } ) => {
	await openShieldRoute( page, { nav: 'reports', nav_sub: 'overview', workspace: 'privacy' } );
	const rows = page.locator( '.shield-privacy section details:visible' );
	const first = rows.first();
	const second = rows.nth( 1 );
	await first.locator( 'summary' ).click();
	const top = () => second.evaluate( el => el.getBoundingClientRect().top + window.scrollY );
	const start = await top();
	const background = row => row.evaluate( el => getComputedStyle( el ).backgroundColor );
	const active = await background( first );
	await second.locator( 'summary' ).click();
	await expect( first.locator( '.shield-privacy__detail' ) ).toBeVisible();
	expect( await top() ).toBeCloseTo( start, 0 );
	await expect.poll( () => background( second ) ).toBe( active );
	expect( await background( first ) ).not.toBe( active );
	await first.locator( 'h3' ).first().click();
	await expect.poll( () => background( first ) ).toBe( active );
	await first.locator( 'summary' ).click();
	await expect( second.locator( '.shield-privacy__detail' ) ).toBeVisible();
} );

test( 'the server clock explains logging and the file scanner opens its own settings', async ( { page } ) => {
	await openShieldRoute( page, { nav: 'reports', nav_sub: 'overview', workspace: 'privacy' } );
	const report = page.locator( '[data-reports-tabpanel="privacy"]' );
	const search = report.getByRole( 'searchbox' );
	await search.fill( 'server clock' );
	const note = report.locator( 'summary:visible [data-bs-toggle="tooltip"]' );
	await note.hover();
	await expect( page.getByRole( 'tooltip' ) ).toBeVisible();
	await page.keyboard.press( 'Escape' );
	await search.clear();
	const scanner = report.locator( 'section details:visible' ).filter( {
		has: page.locator( '[data-option_keys="enable_core_file_integrity_scan,file_scan_areas"]' ),
	} ).first();
	await scanner.locator( 'summary' ).click();
	await scanner.getByRole( 'button' ).click();
	await expect( page.locator( '#AptoOffcanvas [name="enable_core_file_integrity_scan"][role="switch"]' ) ).toBeVisible();
} );

test( 'the privacy report filters by provider and opens the password policy controls', async ( { page } ) => {
	await openShieldRoute( page, { nav: 'reports', nav_sub: 'overview', workspace: 'privacy' } );
	const report = page.locator( '[data-reports-tabpanel="privacy"]' );
	await report.locator( 'summary' ).first().click();
	await expectNoAxeViolations( page, '[data-reports-tabpanel="privacy"]' );
	const providers = report.getByRole( 'combobox' );
	await providers.selectOption( 'Postmark' );
	await expect( report.locator( 'section summary:visible' ) ).toHaveCount( 1 );
	await providers.selectOption( 'Shield Security' );
	await report.getByRole( 'searchbox' ).fill( 'Postmark' );
	await expect( report.locator( 'section summary:visible' ) ).toHaveCount( 1 );
	await report.getByRole( 'searchbox' ).clear();
	await providers.selectOption( 'Have I Been Pwned' );
	await report.locator( 'section summary:visible' ).click();
	await report.locator( 'button.zone_component_action:visible' ).click();
	const drawer = page.locator( '#AptoOffcanvas form' );
	await expect( drawer.locator( '[name="enable_password_policies"][role="switch"]' ) ).toBeVisible();
	await expect( drawer.locator( '[name="pass_prevent_pwned"][role="switch"]' ) ).toHaveCount( 1 );
} );

test( 'a privacy setting saved in the drawer moves the feature and returns to Privacy & Data', async ( { page } ) => {
	await openShieldRoute( page, { nav: 'reports', nav_sub: 'overview' } );
	await page.locator( '[data-reports-tab="privacy"]' ).click();
	const report = page.locator( '[data-reports-tabpanel="privacy"]' );
	const search = report.getByRole( 'searchbox' );
	const row = report.locator( 'details' ).filter( { has: page.locator( '[data-option_keys="enable_tracking"]' ) } );
	const change = async () => {
		await search.fill( 'usage statistics' );
		await row.locator( 'summary' ).click();
		await row.getByRole( 'button' ).click();
		const drawer = page.locator( '#AptoOffcanvas' );
		const field = drawer.locator( '[name="enable_tracking"][role="switch"]' );
		const before = await field.isChecked();
		await field.click();
		await Promise.all( [
			page.waitForEvent( 'load' ),
			drawer.locator( 'button[type="submit"]' ).click(),
		] );
		await expect( report ).toBeVisible();
		await search.fill( 'usage statistics' );
		await expect( report.locator( 'section' ).nth( before ? 1 : 0 ).locator( '[data-option_keys="enable_tracking"]' ) ).toHaveCount( 1 );
	};
	await change();
	await change();
} );
