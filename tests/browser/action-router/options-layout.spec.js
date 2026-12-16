const { test, expect } = require( './support/shield-test' );
const { expectShieldAjaxSuccess, waitForShieldAjaxAction } = require( './support/security-assertions' );
const { expectNoAxeViolations } = require( './support/accessibility' );
const { expectFocusWithin, expectNamedDialog } = require( './support/modal-accessibility' );
const { openShieldRoute } = require( './support/shield-browser' );

// Settings opened in a side panel are laid out as their Configure topic's panel, like Configure itself.
test( 'Integrations opens its Configure panel in an accessible side panel', async ( { page } ) => {
	await openShieldRoute( page, { nav: 'zones', nav_sub: 'overview' } );
	await page.locator( '#NavSideBar button[data-configure_panel="integrations:integrations"]' ).click();
	const canvas = page.locator( '#AptoOffcanvas' );
	await expect( canvas ).toHaveClass( /(^|\s)show(\s|$)/ );
	const form = canvas.locator( 'form.options_form_for--panel' );
	await expect( form ).toBeVisible();
	await expect( form.locator( '[data-option-key="enable_mainwp"]' ) ).toBeVisible();
	await expect( form.locator( '.shield-options-rail-save button[type="submit"]' ) ).toBeVisible();
	await expectNoAxeViolations( page, '#AptoOffcanvas' );
} );

test( 'Run Scan opens file areas beneath the file scanning switch', async ( { page } ) => {
	await openShieldRoute( page, { nav: 'scans', nav_sub: 'run', step: 'choose' } );
	await page.locator( '.shield-scan-choose__configure' ).click();
	const form = page.locator( '#AptoOffcanvas form.options_form_for--panel' );
	await expect( form ).toBeVisible();
	await expect( form.locator( '[data-option-key="enable_core_file_integrity_scan"]' ) ).toBeVisible();
	const areas = form.getByRole( 'group', { name: 'File Scan Areas', exact: true } );
	for ( const [ name, values ] of [
		[ 'File integrity', [ 'wp', 'plugins', 'themes' ] ],
		[ 'Malware detection', [ 'malware_php' ] ],
		[ 'Unidentified files', [ 'wpcontent', 'wproot' ] ],
	] ) {
		const group = areas.getByRole( 'group', { name } );
		await expect( group ).toBeVisible();
		expect( await group.getByRole( 'checkbox' ).evaluateAll( inputs => inputs.map( input => input.value ) ) ).toEqual( values );
	}
	await expect( form.locator( 'input[name="file_scan_areas[]"]' ) ).toHaveCount( 6 );
	// WordPress core files can be chosen on every plan.
	const core = areas.getByRole( 'checkbox', { name: 'WordPress core' } );
	await expect( core ).toBeEnabled();
	const wasChecked = await core.isChecked();
	await core.press( 'Space' );
	await expect( core ).toBeChecked( { checked: !wasChecked } );
	// A locked scan can open the upgrade dialog without losing an unsaved selection in the drawer.
	const locked = areas.getByRole( 'checkbox', { disabled: true } );
	await expect( locked ).toHaveCount( 5 );
	const upgrades = areas.getByRole( 'button', { name: /Pro only/ } );
	await expect( upgrades ).toHaveText( Array( 5 ).fill( 'Pro only' ) );
	const upgrade = areas.getByRole( 'button', { name: 'Pro only: PHP malware' } );
	await upgrade.click();
	const modal = page.locator( '#ShieldModalContainer' );
	await expectNamedDialog( page, modal, 'shield-pro-upsell-title' );
	await expectFocusWithin( modal );
	await page.keyboard.press( 'Escape' );
	await expect( modal ).toBeHidden();
	await expect( upgrade ).toBeFocused();
	await expect( core ).toBeChecked( { checked: !wasChecked } );
	// The drawer regains its focus trap when the upgrade dialog closes.
	await page.locator( '.shield-scan-choose__configure' ).focus();
	await expectFocusWithin( page.locator( '#AptoOffcanvas' ) );
	await areas.getByText( 'WordPress core', { exact: true } ).click();
	await expect( core ).toBeChecked( { checked: wasChecked } );
	expect( ( await form.locator( 'input[name="all_opts_keys"]' ).inputValue() ).split( ',' ).sort() )
		.toEqual( [ 'enable_core_file_integrity_scan', 'file_scan_areas' ] );
} );

test( 'Reports settings preview and restore real alert switches without changing the summary', async ( { page } ) => {
	await openShieldRoute( page, {
		nav: 'reports',
		nav_sub: 'overview',
		workspace: 'settings',
	} );

	const settings = page.locator( '[data-reports-tabpanel="settings"]' );
	await expect( settings.locator( '[data-configure-diagnosis="1"]' ) ).toBeVisible();
	await expect( settings.locator( '[data-configure-row-key="reports"] form.options_form_for--panel' ) ).toBeVisible( { timeout: 20_000 } );
	await expect( settings.locator( '[data-option-key="block_send_email_address"]' ) ).toBeVisible();
	const picker = settings.locator( '[data-alert-picker]' );
	const inputs = picker.locator( 'input[role="switch"]:enabled' );
	const selected = () => inputs.evaluateAll( fields => fields.filter( field => field.checked ).map( field => field.name ) );
	const before = await selected();
	const summary = settings.locator( '[name="frequency_info"]:checked' );
	const frequency = await summary.inputValue();
	await expect( picker.locator( '[data-enabled] > *' ) ).toHaveCount( before.length );
	const choices = picker.locator( '[data-keys]' );
	await choices.first().click();
	expect( await selected() ).toEqual( ( await inputs.evaluateAll( fields => fields.map( field => field.name ) ) )
		.filter( key => [ 'scan_alert_malware', 'scan_alert_vulnerabilities', 'instant_alert_filelocker' ].includes( key ) ) );
	await choices.nth( 1 ).click();
	expect( await selected() ).toContain( 'instant_alert_hidden_plugins' );
	expect( await selected() ).toContain( 'instant_alert_shield_deactivated' );
	expect( await selected() ).not.toContain( 'scan_alert_abandoned' );
	await choices.last().click();
	expect( await selected() ).toContain( 'scan_alert_abandoned' );
	expect( await selected() ).toContain( 'instant_alert_admin_login' );
	expect( await selected() ).not.toContain( 'instant_alert_firewall_block' );
	await picker.locator( '[data-customise]' ).click();
	await picker.locator( '[name="instant_alert_firewall_block"][role="switch"]' ).click();
	await expect( picker.locator( '[data-firewall-warning]' ) ).toBeVisible();
	await expect( picker.locator( '[data-keys][aria-pressed="true"]' ) ).toHaveCount( 0 );
	await picker.locator( '[data-restore]' ).click();
	expect( await selected() ).toEqual( before );
	await expect( summary ).toHaveValue( frequency );
	await expect( settings.locator( '[data-configure-savebar="1"]' ) ).toBeHidden();
} );

test( 'a custom alert choice survives saving and reloading Reports', async ( { page } ) => {
	await openShieldRoute( page, { nav: 'reports', nav_sub: 'overview', workspace: 'settings' } );
	const settings = page.locator( '[data-reports-tabpanel="settings"]' );
	const picker = settings.locator( '[data-alert-picker]' );
	const field = picker.locator( '[name="scan_alert_plugins"][role="switch"]' );
	const before = await field.isChecked();
	const save = async () => {
		await picker.locator( '[data-customise]' ).click();
		await field.click();
		const saved = waitForShieldAjaxAction( page, 'mod_options_save' );
		await settings.locator( '[data-configure-savebar-save="1"]' ).click();
		await expectShieldAjaxSuccess( await saved );
		await expect( settings.locator( '[data-configure-savebar="1"]' ) ).toBeHidden();
		await expect( picker.locator( '[data-restore]' ) ).toBeHidden();
	};
	await save();
	await page.reload();
	await expect( field ).toBeChecked( { checked: !before } );
	await save();
	await expect( field ).toBeChecked( { checked: before } );
} );
