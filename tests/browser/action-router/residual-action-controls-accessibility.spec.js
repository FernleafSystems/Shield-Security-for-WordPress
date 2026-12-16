const { test, expect, openShieldRoute } = require( './support/shield-test' );
const { expectNoAxeViolations } = require( './support/accessibility' );
const { expectModalHiddenWithoutAriaModal, expectNamedDialog } = require( './support/modal-accessibility' );

function requestParams( request ) {
	return new URLSearchParams( request.postData() || '' );
}

function isShieldActionRequest( request, executeSlug, expectedPayload = {} ) {
	if ( request.method() !== 'POST' || !request.url().includes( '/admin-ajax.php' ) ) {
		return false;
	}

	const params = requestParams( request );
	if ( params.get( 'action' ) !== 'shield_action' || params.get( 'ex' ) !== executeSlug ) {
		return false;
	}

	return Object.entries( expectedPayload ).every( ( [ key, value ] ) => params.get( key ) === String( value ) );
}

function installNativeDialogGuard( page ) {
	const nativeDialogs = [];
	page.on( 'dialog', async ( dialog ) => {
		nativeDialogs.push( dialog.type() );
		await dialog.dismiss().catch( () => null );
	} );
	return nativeDialogs;
}

async function expectActionButton( locator ) {
	await expect( locator ).toBeVisible( { timeout: 20_000 } );
	await expect( locator ).toHaveRole( 'button' );
	await expect( locator ).toHaveAttribute( 'type', 'button' );
	expect( await locator.getAttribute( 'href' ) ).toBeNull();
}

async function expectSubmitControlWithoutHref( locator ) {
	await expect( locator ).toBeVisible();
	await expect( locator ).toBeEnabled();
	await expect( locator ).toHaveAttribute( 'type', 'submit' );
	expect( await locator.getAttribute( 'href' ) ).toBeNull();
	expect( await locator.evaluate( ( element ) => element.form instanceof HTMLFormElement ) ).toBe( true );
}

async function expectNetworkSyncWorkbenchVisible( page ) {
	await expect( page.locator( '[data-import-export-workbench="1"]' ) ).toBeVisible( { timeout: 15_000 } );
	await expect( page.locator( '[data-import-export-network-disabled="1"]' ) ).toHaveCount( 0 );
}

async function expectNetworkSyncDisabledStateVisible( page ) {
	await expect( page.locator( '[data-import-export-network-disabled="1"]' ) ).toBeVisible( { timeout: 15_000 } );
	await expect( page.locator( '[data-import-export-workbench="1"]' ) ).toHaveCount( 0 );
	await expect( page.locator( '#ShieldTable-ImportExportSites' ) ).toHaveCount( 0 );
}

test( 'debug contextual action controls are buttons and keep purge and print behavior', async ( { page } ) => {
	const nativeDialogs = installNativeDialogGuard( page );
	await openShieldRoute( page, {
		nav: 'tools',
		nav_sub: 'debug',
	} );
	const originalURL = page.url();

	await page.locator( '.page-action-menu-toggle' ).click();
	const purgeAction = page.locator( 'button.tool_purge_provider_ips.dropdown-item' );
	const printAction = page.locator( 'button.shield_div_print.dropdown-item' );
	await expectActionButton( purgeAction );
	await expectActionButton( printAction );
	await expectNoAxeViolations( page, '[data-operator-step-tabs="1"] .dropdown-menu' );

	const purgeRequest = page.waitForRequest(
		( request ) => isShieldActionRequest( request, 'tool_purge_provider_ips' ),
		{ timeout: 20_000 }
	);
	await purgeAction.click();
	await purgeRequest;
	expect( page.url() ).toBe( originalURL );

	await page.locator( '.page-action-menu-toggle' ).click();
	await page.evaluate( () => {
		window.__shieldPrintProbe = {
			html: '',
			prints: 0,
			writes: 0,
		};
		window.open = () => ( {
			document: {
				write: ( html ) => {
					window.__shieldPrintProbe.html = html;
					window.__shieldPrintProbe.writes++;
				},
			},
			print: () => {
				window.__shieldPrintProbe.prints++;
			},
		} );
	} );
	await printAction.click();
	await expect.poll( () => page.evaluate( () => window.__shieldPrintProbe.prints ) ).toBe( 1 );
	await expect.poll( () => page.evaluate( () => window.__shieldPrintProbe.writes ) ).toBe( 1 );
	expect( page.url() ).toBe( originalURL );
	expect( nativeDialogs ).toEqual( [] );
} );

test( 'IP rules delete button opens accessible confirm and sends the stable rule payload', async ( { page, fixtureApi } ) => {
	const nativeDialogs = installNativeDialogGuard( page );
	await fixtureApi.withIpRulesTableFixture( async ( fixture ) => {
		await openShieldRoute( page, {
			nav: 'ips',
			nav_sub: 'rules',
		} );

		const deleteAction = page.locator(
			`#ShieldTable-IpRules td.ip_linked button.ip_delete[data-rid="${ fixture.rule_id }"]`
		).first();
		await expectActionButton( deleteAction );

		await deleteAction.focus();
		await page.keyboard.press( 'Enter' );
		const confirmModal = page.locator( '[data-shield-accessible-dialog="1"][aria-modal="true"]:not([aria-hidden="true"])' );
		await expect( confirmModal ).toBeVisible();
		await expectNamedDialog( page, confirmModal );
		await expectNoAxeViolations( page, '[data-shield-accessible-dialog="1"]' );

		await confirmModal.locator( '.shield-accessible-dialog__cancel' ).click();
		await expectModalHiddenWithoutAriaModal( page, '[data-shield-accessible-dialog="1"]' );
		await expect( deleteAction ).toBeFocused();

		const deleteRequest = page.waitForRequest(
			( request ) => isShieldActionRequest( request, 'ip_rule_delete', { rid: fixture.rule_id } ),
			{ timeout: 20_000 }
		);
		await deleteAction.click();
		await expect( confirmModal ).toBeVisible();
		await expectNamedDialog( page, confirmModal );
		await confirmModal.locator( '.shield-accessible-dialog__confirm' ).click();
		await deleteRequest;

		expect( nativeDialogs ).toEqual( [] );
	} );
} );

test( 'import file submit control stays usable without an invalid href', async ( { page, fixtureApi } ) => {
	await fixtureApi.withImportExportFileFixture( async () => {
		await openShieldRoute( page, {
			nav: 'tools',
			nav_sub: 'importexport',
		} );

		await expect( page.locator( '[data-import-export-panel="file"]' ) ).toBeVisible();
		await expect( page.locator( '[data-import-export-sync-toggle]' ) ).toHaveCount( 0 );
		await expect( page.locator( '[data-sync-exclusions]' ) ).toHaveCount( 0 );
		await expectSubmitControlWithoutHref(
			page.locator( '#ImportExportFileForm #SubmitForm[type="submit"]' )
		);
		await expectNoAxeViolations( page, '#PageContainer-Apto' );
	} );
} );

test( 'network verification radios reveal and clear master key field', async ( { page, fixtureApi } ) => {
	await fixtureApi.withImportExportNetworkFixture( async () => {
		await openShieldRoute( page, {
			nav: 'tools',
			nav_sub: 'importexport',
		} );

		const networkPanel = page.locator( '[data-import-export-panel="network_sync"]' );
		const formPanel = page.locator( '[data-import-export-pane="connect"]' );
		const revealButton = page.locator( '[data-import-export-task="connect"]' );
		const secretField = page.locator( '[data-import-export-secret-field]' );
		const secretInput = page.locator( '#MasterSiteSecretKey' );
		const masterUrlInput = page.locator( '#MasterSiteUrl' );

		await expect( networkPanel ).toBeVisible();
		await expect( formPanel ).toBeHidden();
		await expect( revealButton ).toHaveAttribute( 'aria-expanded', 'false' );

		const unexpectedImportRequest = page.waitForRequest(
			( request ) => isShieldActionRequest( request, 'import_from_site' ),
			{ timeout: 750 }
		)
		.then( () => true )
		.catch( () => false );
		await revealButton.click();
		await expect( formPanel ).toBeVisible();
		await expect( revealButton ).toHaveAttribute( 'aria-expanded', 'true' );
		await expect( masterUrlInput ).toBeFocused();
		expect( await unexpectedImportRequest ).toBe( false );

		await expect( secretField ).toBeHidden();
		await expect( secretInput ).toBeDisabled();

		await expect( page.locator( '[data-import-export-link-choice][value="Y"]' ) ).toBeChecked();

		await page.locator( '[data-import-export-auth-choice="key"]' ).check();
		await expect( secretField ).toBeVisible();
		await expect( secretInput ).toBeEnabled();
		await secretInput.fill( 'master-secret-fixture' );

		await page.locator( '[data-import-export-auth-choice="trusted"]' ).check();
		await expect( secretField ).toBeHidden();
		await expect( secretInput ).toBeDisabled();
		await expect( secretInput ).toHaveValue( '' );

		const attempts = [];
		await page.route( '**/admin-ajax.php*', async route => {
			if ( !isShieldActionRequest( route.request(), 'import_from_site' ) ) {
				return route.continue();
			}
			attempts.push( requestParams( route.request() ) );
			await route.fulfill( { json: { success: false, data: { message: 'Try again' } } } );
		} );
		await masterUrlInput.fill( 'https://master.example.com' );
		await formPanel.locator( '[data-import-setup] button' ).click();
		const review = formPanel.locator( '[data-import-review]' );
		await expect( review ).toContainText( 'https://master.example.com' );
		await review.locator( '[data-sync-exclusions]' ).click();
		const drawer = page.locator( '#AptoOffcanvas' );
		await expect( drawer.getByRole( 'searchbox' ) ).toBeVisible();
		await drawer.locator( '.btn-close' ).click();
		await expect( review.locator( '[data-sync-exclusions]' ) ).toBeFocused();
		await expect( masterUrlInput ).toHaveValue( 'https://master.example.com' );
		const checks = review.getByRole( 'checkbox' );
		await checks.first().check();
		await review.locator( 'button[type=submit]' ).click();
		await expect( checks.last() ).toBeFocused();
		await review.locator( '[data-import-back]' ).click();
		await formPanel.locator( '[data-import-setup] button' ).click();
		await expect( checks.first() ).not.toBeChecked();
		expect( attempts ).toHaveLength( 0 );
		await checks.first().check();
		await checks.last().check();
		await review.locator( 'button[type=submit]' ).click();
		await expect( review.getByRole( 'status' ) ).toHaveText( 'Try again' );
		expect( attempts ).toHaveLength( 1 );
		expect( attempts[ 0 ].get( 'form_params[MasterSiteUrl]' ) ).toBe( 'https://master.example.com' );
		expect( attempts[ 0 ].get( 'form_params[ShieldNetwork]' ) ).toBe( 'Y' );
		await expectNoAxeViolations( page, '#PageContainer-Apto' );
	} );
} );

test( 'network invitation requires both confirmations and keeps failures beside the master', async ( { page, fixtureApi } ) => {
	await fixtureApi.withImportExportNetworkFixture( async ( { invite_id } ) => {
		await openShieldRoute( page, { nav: 'tools', nav_sub: 'importexport', network_invite: invite_id } );
		const review = page.locator( '[data-import-export-network-invite-review]' );
		const accept = review.locator( 'button[form="ImportExportNetworkInviteAcceptForm"]' );
		await expect( review.getByRole( 'link' ) ).toHaveAttribute( 'href', /plugin_export/ );
		await page.setViewportSize( { width: 375, height: 760 } );
		await review.locator( '[data-sync-exclusions]' ).click();
		const drawer = page.locator( '#AptoOffcanvas' );
		await drawer.getByRole( 'searchbox' ).fill( 'enable_tracking' );
		await expect( drawer.locator( '[data-key="enable_tracking"]' ) ).toBeVisible();
		expect( await drawer.locator( '.offcanvas-body' ).evaluate( body => body.scrollWidth <= body.clientWidth ) ).toBe( true );
		await drawer.locator( '.btn-close' ).click();
		await expect( drawer ).toBeHidden();
		await page.setViewportSize( { width: 1280, height: 720 } );
		await accept.click();
		await expect( review.getByRole( 'checkbox' ).first() ).toBeFocused();
		await expectNoAxeViolations( page, '#PageContainer-Apto' );

		await page.route( '**/admin-ajax.php*', async route => {
			if ( !isShieldActionRequest( route.request(), 'importexport_network_invite_accept' ) ) {
				return route.continue();
			}
			const params = requestParams( route.request() );
			expect( params.get( 'form_params[invite_id]' ) ).toBe( invite_id );
			expect( params.get( 'form_params[trust]' ) ).toBe( 'Y' );
			expect( params.get( 'form_params[confirm]' ) ).toBe( 'Y' );
			await route.fulfill( { json: { success: false, data: { message: 'Check the master' } } } );
		} );
		await review.getByRole( 'checkbox' ).first().check();
		await review.getByRole( 'checkbox' ).last().check();
		await accept.click();
		await expect( review.getByRole( 'status' ) ).toHaveText( 'Check the master' );
		await expect( accept ).toBeEnabled();
	}, [ 'invitation' ] );
} );

test( 'connected master sync-now button sends existing import request', async ( { page, fixtureApi } ) => {
	await fixtureApi.withImportExportNetworkFixture( async () => {
		await openShieldRoute( page, {
			nav: 'tools',
			nav_sub: 'importexport',
		} );

		const connectedState = page.locator( '[data-import-export-connected-master="1"]' );
		const syncButton = page.locator( '[data-import-export-sync-now="1"]' );

		await expect( connectedState ).toBeVisible( { timeout: 15_000 } );
		await expectActionButton( syncButton );
		await expect( syncButton ).toHaveAccessibleName( /\S/ );

		await page.route( '**/admin-ajax.php*', async ( route ) => {
			const request = route.request();
			if ( isShieldActionRequest( request, 'import_from_site' ) ) {
				await route.fulfill( {
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify( {
						success: true,
						data: {
							message: '',
							page_reload: false,
							show_toast: false,
						},
					} ),
				} );
				return;
			}

			await route.continue();
		} );

		const syncRequest = page.waitForRequest( ( request ) => {
			if ( !isShieldActionRequest( request, 'import_from_site' ) ) {
				return false;
			}

			const params = requestParams( request );
			return params.get( 'form_params[trust]' ) === 'Y'
				&& params.get( 'form_params[confirm]' ) === 'Y'
				&& params.get( 'form_params[MasterSiteUrl]' ) === ''
				&& params.get( 'form_params[MasterSiteSecretKey]' ) === ''
				&& params.get( 'form_params[ShieldNetwork]' ) === 'NC';
		}, { timeout: 20_000 } );

		await syncButton.click();
		await syncRequest;
		await expect( syncButton ).toBeEnabled( { timeout: 15_000 } );
		await expectNoAxeViolations( page, '#PageContainer-Apto' );
	}, [ 'connected-master' ] );
} );

test( 'connected master disconnect can be cancelled before the site is unlinked', async ( { page, fixtureApi } ) => {
	await fixtureApi.withImportExportNetworkFixture( async () => {
		await openShieldRoute( page, { nav: 'tools', nav_sub: 'importexport' } );
		const button = page.locator( '[data-import-export-disconnect]' );
		const dialog = page.locator( '[data-shield-accessible-dialog="1"][aria-modal="true"]' );
		await button.click();
		await expectNamedDialog( page, dialog );
		await dialog.locator( '.shield-accessible-dialog__cancel' ).click();
		await expect( button ).toBeFocused();
		await button.click();
		await dialog.locator( '.shield-accessible-dialog__confirm' ).click();
		await expect( page.locator( '#ImportSiteForm' ) ).toBeAttached( { timeout: 15_000 } );
	}, [ 'connected-master' ] );
} );

test( 'network sync toggle switches the pro workbench off and on', async ( { page, fixtureApi } ) => {
	await fixtureApi.withImportExportNetworkFixture( async () => {
		await openShieldRoute( page, {
			nav: 'tools',
			nav_sub: 'importexport',
		} );

		const toggle = page.locator( '[data-import-export-sync-toggle]' );

		await expect( page.locator( '[data-import-export-panel="network_sync"]' ) ).toBeVisible();
		await expect( toggle ).toBeChecked();
		await expectNetworkSyncWorkbenchVisible( page );

		const disableRequest = page.waitForRequest(
			( request ) => isShieldActionRequest( request, 'importexport_set_enabled', { enabled: 'N' } ),
			{ timeout: 20_000 }
		);
		await toggle.uncheck();
		await disableRequest;

		await expect( toggle ).not.toBeChecked( { timeout: 15_000 } );
		await expectNetworkSyncDisabledStateVisible( page );
		await expectNoAxeViolations( page, '#PageContainer-Apto' );

		const enableRequest = page.waitForRequest(
			( request ) => isShieldActionRequest( request, 'importexport_set_enabled', { enabled: 'Y' } ),
			{ timeout: 20_000 }
		);
		await toggle.check();
		await enableRequest;

		await expect( toggle ).toBeChecked( { timeout: 15_000 } );
		await expectNetworkSyncWorkbenchVisible( page );
	} );
} );
