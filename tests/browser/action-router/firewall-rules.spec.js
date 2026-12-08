const { test, expect } = require( './support/shield-test' );
const { openShieldRoute } = require( './support/shield-browser' );

test.setTimeout( 180_000 );

test( 'the Firewall Rules page opens the rule\'s drawer and saves a rule\'s action', async ( { page, fixtureApi } ) => {
	await fixtureApi.withFirewallRulesFixture( async ( contract ) => {
		await openShieldRoute( page, contract.route );

		await page.locator( `#ShieldTable-FirewallRules [data-fwr-rule="${contract.rule_id}"]` ).first().click();
		const ruleDrawer = page.locator( '#AptoOffcanvas.show.offcanvas_firewall_rule' );
		await expect( ruleDrawer ).toBeVisible();
		await expect( ruleDrawer ).toContainText( String( contract.rule_id ) );

		// A fix opened from the rule's drawer lies on top of it: Escape, or a click on the rule's drawer showing beneath,
		// goes back to the rule's drawer, and the close button closes both.
		const fixDrawer = page.locator( `#AptoOffcanvas.show [data-fwr-fix-form="${contract.log_id}"]` );
		const openFix = async () => {
			await ruleDrawer.locator( `[data-fwr-fix="${contract.log_id}"]` ).click();
			await expect( fixDrawer ).toBeVisible();
		};
		await openFix();
		await page.keyboard.press( 'Escape' );
		await expect( fixDrawer ).toHaveCount( 0 );
		await expect( ruleDrawer ).toBeVisible();
		await openFix();
		// Keyboard focus stays in the top drawer, even going backwards past its first control.
		await page.keyboard.press( 'Shift+Tab' );
		expect( await page.evaluate( () => {
			const focused = document.activeElement;
			return document.getElementById( 'AptoOffcanvas' ).contains( focused ) && focused.closest( '.offcanvas-beneath' ) === null;
		} ) ).toBe( true );
		await page.locator( '#AptoOffcanvas.show > .offcanvas-beneath' ).click();
		await expect( fixDrawer ).toHaveCount( 0 );
		await expect( ruleDrawer ).toBeVisible();
		await openFix();
		await page.locator( '#AptoOffcanvas.show > .offcanvas-header .btn-close' ).click();
		await expect( page.locator( '#AptoOffcanvas.show' ) ).toHaveCount( 0 );

		const select = page.locator( `select[data-fwr-select="${contract.rule_id}"]` );
		await expect( select ).toBeEnabled();
		await select.selectOption( 'log' );
		await expect.poll( async () => ( await fixtureApi.inspectFirewallRulesFixture() ).overrides )
					.toEqual( { [ String( contract.rule_id ) ]: 'log' } );

		// Drawn again, the select shows what was saved.
		await openShieldRoute( page, contract.route );
		await expect( page.locator( `select[data-fwr-select="${contract.rule_id}"]` ) ).toHaveValue( 'log' );
	} );
} );

test( 'Fix on an activity log row allows the parameter, and the row shows it', async ( { page, fixtureApi } ) => {
	await fixtureApi.withFirewallRulesFixture( async ( contract ) => {
		await openShieldRoute( page, contract.log_route );

		const fix = page.locator( `[data-fwr-fix="${contract.log_id}"]` );
		await expect( fix ).toBeVisible();
		// Found by the rule name it recorded, as Apply takes the Fix button out of the row.
		const row = page.locator( '#ShieldTable-ActivityLog tbody tr' ).filter( { hasText: contract.name } ).first();
		await expect( row.locator( `[data-fwr-fix="${contract.log_id}"]` ) ).toBeVisible();
		await fix.click();

		const form = page.locator( `#AptoOffcanvas.show [data-fwr-fix-form="${contract.log_id}"]` );
		await expect( form ).toBeVisible();
		const apply = form.locator( '[data-fwr-apply]' );
		// Nothing is chosen for the admin.
		await expect( form.locator( 'input[name="fwr_fix"]:checked' ) ).toHaveCount( 0 );
		await expect( apply ).toBeDisabled();

		await form.locator( '#FwrFix-allow_param' ).check();
		await expect( apply ).toBeEnabled();
		await apply.click();

		await expect( page.locator( '#AptoOffcanvas.show' ) ).toHaveCount( 0 );
		await expect( row.locator( '.fwr-row-state' ) ).toHaveText( contract.badges.allowed );
		await expect( row.locator( '[data-fwr-fix]' ) ).toHaveCount( 0 );
		expect( ( await fixtureApi.inspectFirewallRulesFixture() ).allows ).toEqual( [
			{ rule: contract.rule_id, path: contract.path, param: contract.arg },
		] );

		// Drawn again from the server, the row still shows it.
		await openShieldRoute( page, contract.log_route );
		const redrawn = page.locator( '#ShieldTable-ActivityLog tbody tr' ).filter( { hasText: contract.name } ).first();
		await expect( redrawn.locator( '.fwr-row-state' ) ).toHaveText( contract.badges.allowed );
	} );
} );
