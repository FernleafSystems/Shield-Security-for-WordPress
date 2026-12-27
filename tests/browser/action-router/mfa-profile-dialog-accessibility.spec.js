const { AxeBuilder, test, expect } = require( './support/shield-test' );

function requestParams( request ) {
	return new URLSearchParams( request.postData() || '' );
}

function requestMatchesPayload( request, payload ) {
	if ( request.method() !== 'POST' || !request.url().includes( '/admin-ajax.php' ) ) {
		return false;
	}

	const params = requestParams( request );
	return Object.entries( payload ).every( ( [ key, value ] ) => {
		if ( [ 'ajaxurl', '_wpnonce', '_rest_url' ].includes( key ) || typeof value === 'object' ) {
			return true;
		}
		return params.get( key ) === String( value );
	} );
}

function isMfaProfileRenderRequest( request ) {
	if ( request.method() !== 'POST' || !request.url().includes( '/admin-ajax.php' ) ) {
		return false;
	}

	const params = requestParams( request );
	return params.get( 'action' ) === 'shield_action'
		&& params.get( 'ex' ) === 'ajax_render'
		&& params.get( 'render_slug' ) === 'user_mfa_config_form';
}

function parseShieldAjaxPayload( raw ) {
	const openJsonTag = '##APTO_OPEN##';
	const closeJsonTag = '##APTO_CLOSE##';
	const openIndex = raw.indexOf( openJsonTag );
	const closeIndex = raw.lastIndexOf( closeJsonTag );
	if ( openIndex < 0 || closeIndex <= openIndex ) {
		throw new Error( 'Shield AJAX response was not wrapped.' );
	}

	return JSON.parse( raw.substring( openIndex + openJsonTag.length, closeIndex ) );
}

async function waitForMfaProfileRenderResponse( page ) {
	return page.waitForResponse( ( candidate ) => {
		return candidate.ok() && isMfaProfileRenderRequest( candidate.request() );
	}, { timeout: 20_000 } );
}

async function renderDataFromResponse( response ) {
	const payload = parseShieldAjaxPayload( await response.text() );
	const renderData = payload?.data?.render_data;
	if ( !renderData?.vars?.providers ) {
		throw new Error( 'MFA profile render response did not include provider data.' );
	}
	return renderData;
}

async function userprofileBootstrapData( page ) {
	return page.evaluate( () => window.shield_vars_userprofile.comps.userprofile );
}

async function openMfaProfile( page, fixture ) {
	const renderResponse = waitForMfaProfileRenderResponse( page );
	await page.goto( fixture.profile_path, { waitUntil: 'load' } );
	await expect( page.locator( '#ShieldMfaUserProfileForm' ) ).toBeVisible();
	const renderData = await renderDataFromResponse( await renderResponse );
	await expect( page.locator( '#ShieldUserProfileMFA' ) ).toBeVisible( { timeout: 20_000 } );
	return renderData;
}

async function openMfaEditProfile( page, fixture ) {
	await page.goto( fixture.edit_path, { waitUntil: 'load' } );
	await expect( page.locator( '.shield_user_mfa_container' ).first() ).toBeVisible();
	await expect( page.locator( '.shield_mfa_remove_all' ) ).toBeVisible( { timeout: 20_000 } );
}

async function expectConnectedReference( page, element, attribute, { visible = false } = {} ) {
	const referenceId = await element.getAttribute( attribute );
	expect( referenceId || '' ).not.toHaveLength( 0 );
	const reference = page.locator( `#${referenceId}` );
	await expect( reference ).toHaveCount( 1 );
	if ( visible ) {
		await expect( reference ).toBeVisible();
	}
	return referenceId;
}

async function expectNamedMfaDialog( page ) {
	const dialog = page.locator( '[data-shield-accessible-dialog="1"]' );
	await expect( dialog ).toBeVisible();
	await expect( dialog ).toHaveAttribute( 'role', 'dialog' );
	await expect( dialog ).toHaveAttribute( 'aria-modal', 'true' );
	await expectConnectedReference( page, dialog, 'aria-labelledby' );
	await expect( dialog ).toHaveAccessibleName( /\S/ );
	expect( await dialog.evaluate( ( node ) => node.contains( document.activeElement ) ) ).toBe( true );
	return dialog;
}

async function expectMfaDialogTitleState( dialog, { hidden = false } = {} ) {
	const title = dialog.locator( '.shield-accessible-dialog__title' );
	await expect( dialog ).toHaveAccessibleName( /\S/ );
	if ( hidden ) {
		await expect( title ).toHaveClass( /__title--hidden/ );
	}
	else {
		await expect( title ).not.toHaveClass( /__title--hidden/ );
		await expect( title ).toBeVisible();
	}
}

async function expectMfaDialogHidden( page ) {
	const dialog = page.locator( '[data-shield-accessible-dialog="1"]' );
	await expect( dialog ).toHaveAttribute( 'aria-hidden', 'true' );
}

async function expectNoMfaDialog( page ) {
	await expect( page.locator( '[data-shield-accessible-dialog="1"]:not([aria-hidden="true"])' ) ).toHaveCount( 0 );
}

async function expectNoAxeViolations( page ) {
	const results = await new AxeBuilder( { page } )
	.include( '[data-shield-accessible-dialog="1"]:not([aria-hidden="true"])' )
	.analyze();

	expect( results.violations, JSON.stringify( results.violations, null, 2 ) ).toEqual( [] );
}

async function expectVisibleActionButtonsNamed( dialog, expectedCount ) {
	const buttons = dialog.locator(
		'.shield-accessible-dialog__actions button:not([hidden]):not([disabled]):not([aria-hidden="true"])'
	);

	await expect( buttons ).toHaveCount( expectedCount );
	for ( let index = 0; index < expectedCount; index++ ) {
		await expect( buttons.nth( index ) ).toBeVisible();
		await expect( buttons.nth( index ) ).toHaveAccessibleName( /\S/ );
	}
}

function installNativeDialogGuard( page ) {
	const nativeDialogs = [];
	page.on( 'dialog', async ( dialog ) => {
		nativeDialogs.push( dialog.type() );
		await dialog.dismiss().catch( () => null );
	} );
	return nativeDialogs;
}

/**
 * WordPress warns about unsaved changes when its profile form's fields aren't as they were when the page was drawn.
 * Shield's 2FA fields are drawn into that form afterwards and are sent as they're used, never with the form.
 */
test( 'drawing the 2FA section does not leave the WordPress profile form looking changed', async ( { page, fixtureApi } ) => {
	const nativeDialogs = installNativeDialogGuard( page );
	await fixtureApi.withMfaProfileFixture( async ( fixture ) => {
		await openMfaProfile( page, fixture );

		const controls = page.locator( '#ShieldMfaUserProfileForm' ).locator( 'input, select, textarea, button' );
		expect( await controls.count() ).toBeGreaterThan( 0 );
		expect( await controls.evaluateAll( ( all ) => all.filter( ( control ) => control.form !== null ).length ) ).toBe( 0 );

		// The browser only asks about leaving a page that has been used, so the page is clicked first.
		await page.locator( '#ShieldUserProfileMFA' ).click( { position: { x: 2, y: 2 } } );
		await page.goto( fixture.profile_path, { waitUntil: 'load' } );
		expect( nativeDialogs ).toEqual( [] );
	} );
} );

test( 'backup-code remove confirm uses accessible modal and cancel does not send ajax', async ( { page, fixtureApi } ) => {
	const nativeDialogs = installNativeDialogGuard( page );
	await fixtureApi.withMfaProfileFixture( async ( fixture ) => {
		const renderData = await openMfaProfile( page, fixture );
		let matchingRequests = 0;
		page.on( 'request', ( request ) => {
			if ( requestMatchesPayload( request, renderData.vars.providers.backupcode.ajax.profile_backup_codes_del ) ) {
				matchingRequests++;
			}
		} );

		const launcher = page.locator( '.shield-del-backup-login-code' );
		await expect( launcher ).toBeVisible();
		await launcher.click();

		const dialog = await expectNamedMfaDialog( page );
		await expectMfaDialogTitleState( dialog );
		await expectVisibleActionButtonsNamed( dialog, 2 );
		await dialog.locator( '.shield-accessible-dialog__cancel' ).click();
		await expectMfaDialogHidden( page );
		await expect( launcher ).toBeFocused();
		expect( matchingRequests ).toBe( 0 );
		expect( nativeDialogs ).toEqual( [] );
	} );
} );

test( 'invalid yubikey alert does not expose an empty cancel action', async ( { page, fixtureApi } ) => {
	const nativeDialogs = installNativeDialogGuard( page );
	await fixtureApi.withMfaProfileFixture( async ( fixture ) => {
		await openMfaProfile( page, fixture );

		const launcher = page.locator( 'input.shield_yubi_otp' );
		await expect( launcher ).toBeVisible();
		await launcher.fill( 'bad' );
		await launcher.press( 'Enter' );

		const dialog = await expectNamedMfaDialog( page );
		await expectMfaDialogTitleState( dialog, { hidden: true } );
		await expectVisibleActionButtonsNamed( dialog, 1 );
		expect( await dialog.locator( '.shield-accessible-dialog__cancel' ).evaluate( ( button ) => {
			return button.hidden
				&& button.disabled
				&& button.getAttribute( 'aria-hidden' ) === 'true'
				&& window.getComputedStyle( button ).display === 'none';
		} ) ).toBe( true );
		await dialog.locator( '.shield-accessible-dialog__confirm' ).click();
		await expectMfaDialogHidden( page );
		await expect( launcher ).toBeFocused();
		expect( nativeDialogs ).toEqual( [] );
	} );
} );

test( 'yubikey records use the shared MFA records table shape', async ( { page, fixtureApi } ) => {
	await fixtureApi.withMfaProfileFixture( async ( fixture ) => {
		await openMfaProfile( page, fixture );

		const removeButton = page.locator( '.shield_remove_yubi[data-yubikeyid="cccccccccccc"]' );
		await expect( removeButton ).toBeVisible();

		const row = removeButton.locator( 'xpath=ancestor::tr[1]' );
		await expect( row.locator( 'td' ) ).toHaveCount( 4 );
		await expect( row.locator( 'td' ).first() ).toContainText( 'cccccccccccc' );

		const table = row.locator( 'xpath=ancestor::table[1]' );
		await expect( table ).toHaveClass( /shield-mfa-records-table/ );
		await expect( table.locator( 'thead th' ) ).toHaveCount( 4 );
	} );
} );

/**
 * Removing the code redraws the section, which mustn't change the authenticator app's QR code: the app may already
 * hold the one shown. Once removed, a new code is made without asking and shown once, ready to copy.
 */
test( 'backup-code remove and generate mutate fixture-inspected records', async ( { page, fixtureApi } ) => {
	const nativeDialogs = installNativeDialogGuard( page );
	await page.context().grantPermissions( [ 'clipboard-read', 'clipboard-write' ] );
	await fixtureApi.withMfaProfileFixture( async ( fixture ) => {
		const renderData = await openMfaProfile( page, fixture );
		const genPayload = renderData.vars.providers.backupcode.ajax.profile_backup_codes_gen;
		const delPayload = renderData.vars.providers.backupcode.ajax.profile_backup_codes_del;
		const scanned = ( await fixtureApi.inspectMfaProfileFixture() ).google_auth.temp_secret;

		await page.locator( '.shield-del-backup-login-code' ).click();
		const dialog = await expectNamedMfaDialog( page );
		const deleteResponse = page.waitForResponse( ( response ) => {
			return response.ok() && requestMatchesPayload( response.request(), delPayload );
		}, { timeout: 20_000 } );
		await dialog.locator( '.shield-accessible-dialog__confirm' ).click();
		await deleteResponse;
		await expectMfaDialogHidden( page );

		// Once the section is drawn again, its QR code is still the one first shown.
		const generate = page.locator( '.shield-gen-backup-login-code' );
		await expect( generate ).toBeVisible();
		await expect( page.locator( '.shield-ga-steps .shield-mfa-copy' ) ).toHaveAttribute( 'data-copy', scanned );
		let inspected = await fixtureApi.inspectMfaProfileFixture();
		expect( inspected.user_record_counts.backupcode || 0 ).toBe( 0 );
		expect( inspected.google_auth.temp_secret ).toBe( scanned );
		const generateResponse = page.waitForResponse( ( response ) => {
			return response.ok() && requestMatchesPayload( response.request(), genPayload );
		}, { timeout: 20_000 } );
		await generate.click();
		const code = parseShieldAjaxPayload( await ( await generateResponse ).text() ).data.code;

		const shown = page.locator( '.shield-backup-code-new' );
		await expect( shown ).toBeVisible();
		await expect( shown.locator( 'input' ) ).toHaveValue( code );
		await expectNoMfaDialog( page );
		inspected = await fixtureApi.inspectMfaProfileFixture();
		expect( inspected.user_record_counts.backupcode ).toBe( 1 );

		await shown.locator( '.shield-mfa-copy' ).click();
		await expect.poll( () => page.evaluate( () => navigator.clipboard.readText() ) ).toBe( code );
		expect( nativeDialogs ).toEqual( [] );
	} );
} );

/**
 * A mistyped code mustn't make a new secret and QR code: the app already holds the one that was scanned.
 */
test( 'a wrong authenticator code can be followed by the right one for the QR code already scanned', async ( { page, fixtureApi } ) => {
	const nativeDialogs = installNativeDialogGuard( page );
	await fixtureApi.withMfaProfileFixture( async ( fixture ) => {
		await openMfaProfile( page, fixture );
		const scanned = ( await fixtureApi.inspectMfaProfileFixture() ).google_auth;
		const secretShown = page.locator( '#shield_ga_secret' );
		await expect( secretShown ).toBeHidden();
		await page.locator( '.shield-ga-setup' ).click();
		await expect( secretShown ).toHaveText( scanned.temp_secret.match( /.{4}/g ).join( ' ' ) );
		await expect( page.locator( '.shield-ga-steps .shield-mfa-copy' ) ).toHaveAttribute( 'data-copy', scanned.temp_secret );

		const otpInput = page.locator( 'input.shield_gacode' );
		const error = page.locator( '.shield-ga-error' );
		await expect( error ).toBeHidden();
		await otpInput.fill( scanned.current_otp === '000000' ? '000001' : '000000' );
		await page.locator( '.shield-ga-verify' ).click();

		// Told it was wrong in place, with the same QR code still there and the field ready for another go.
		await expect( error ).toBeVisible();
		await expectNoMfaDialog( page );
		await expect( secretShown ).toBeVisible();
		await expect( otpInput ).toHaveValue( '' );
		await expect( otpInput ).toBeFocused();
		let inspected = await fixtureApi.inspectMfaProfileFixture();
		expect( inspected.google_auth.temp_secret ).toBe( scanned.temp_secret );
		expect( inspected.user_record_counts[ fixture.ga_provider_slug ] || 0 ).toBe( 0 );

		// Enter verifies as the button does.
		await otpInput.fill( inspected.google_auth.current_otp );
		await otpInput.press( 'Enter' );
		await expect( page.locator( '.shield_ga_remove' ) ).toBeVisible();
		await expectNoMfaDialog( page );

		inspected = await fixtureApi.inspectMfaProfileFixture();
		expect( inspected.user_record_counts[ fixture.ga_provider_slug ] ).toBe( 1 );
		expect( nativeDialogs ).toEqual( [] );
	} );
} );

test( 'google authenticator setup and removal use action payloads and mutate inspected records', async ( { page, fixtureApi } ) => {
	const nativeDialogs = installNativeDialogGuard( page );
	await fixtureApi.withMfaProfileFixture( async ( fixture ) => {
		const renderData = await openMfaProfile( page, fixture );
		const gaProvider = renderData.vars.providers[ fixture.ga_provider_slug ];
		expect( gaProvider ).toBeDefined();
		expect( gaProvider.ajax.profile_ga_toggle.ex ).toBe( fixture.ga_action.slug );
		for ( const key of fixture.ga_action.payload_keys ) {
			expect( Object.prototype.hasOwnProperty.call( gaProvider.ajax.profile_ga_toggle, key ) ).toBe( true );
		}

		let inspected = await fixtureApi.inspectMfaProfileFixture();
		expect( inspected.google_auth.provider_slug ).toBe( fixture.ga_provider_slug );
		expect( inspected.google_auth.temp_secret ).toMatch( /^[A-Z2-7]{32}$/ );
		expect( inspected.google_auth.current_otp ).toMatch( /^\d{6}$/ );

		const activatePayload = {
			...gaProvider.ajax.profile_ga_toggle,
			ga_otp: inspected.google_auth.current_otp,
		};
		const activateResponse = page.waitForResponse( ( response ) => {
			return response.ok() && requestMatchesPayload( response.request(), activatePayload );
		}, { timeout: 20_000 } );

		const otpInput = page.locator( 'input.shield_gacode' );
		await expect( otpInput ).toBeHidden();
		await page.locator( '.shield-ga-setup' ).click();
		await expect( page.locator( '.shield-ga-steps' ) ).toBeFocused();
		await otpInput.fill( inspected.google_auth.current_otp );
		await page.locator( '.shield-ga-verify' ).click();
		await activateResponse;

		// The section is drawn again to say so; nothing pops up.
		const removeLauncher = page.locator( '.shield_ga_remove' );
		await expect( removeLauncher ).toBeVisible();
		await expectNoMfaDialog( page );
		inspected = await fixtureApi.inspectMfaProfileFixture();
		expect( inspected.user_record_counts[ fixture.ga_provider_slug ] ).toBe( 1 );

		await removeLauncher.click();
		const dialog = await expectNamedMfaDialog( page );
		await expectVisibleActionButtonsNamed( dialog, 2 );

		const removeResponse = page.waitForResponse( ( response ) => {
			return response.ok() && requestMatchesPayload( response.request(), gaProvider.ajax.profile_ga_toggle );
		}, { timeout: 20_000 } );
		await dialog.locator( '.shield-accessible-dialog__confirm' ).click();
		await removeResponse;

		await expect( page.locator( '.shield-ga-setup' ) ).toBeVisible();
		await expectNoMfaDialog( page );
		inspected = await fixtureApi.inspectMfaProfileFixture();
		expect( inspected.user_record_counts[ fixture.ga_provider_slug ] || 0 ).toBe( 0 );
		expect( nativeDialogs ).toEqual( [] );
	} );
} );

// The browser lane uses HTTP. Exercise SimpleWebAuthn and the real profile redraw, with a stand-in
// for the authenticator and the two registration responses that require a matching ceremony.
async function mockPasskeyRegistration( page, ajax, presets = [], errors = [] ) {
	await page.evaluate( ( errors ) => {
		window.passkeyCreations = 0;
		navigator.credentials.create = async () => {
			window.passkeyCreations++;
			if ( errors.length ) {
				throw new DOMException( 'private browser detail', errors.shift() );
			}
			const bytes = new Uint8Array( [ 1 ] ).buffer;
			return {
				id: 'AQ', rawId: bytes, type: 'public-key',
				response: { attestationObject: bytes, clientDataJSON: bytes },
				getClientExtensionResults: () => ( {} ),
			};
		};
	}, errors );

	const calls = { starts: 0, verified: [] };
	await page.route( '**/admin-ajax.php*', ( route ) => {
		const request = route.request();
		if ( requestMatchesPayload( request, ajax.passkey_start_registration ) ) {
			const data = {
				challenge: { challenge: 'AQ', user: { id: 'profile' } },
				passkey_label: presets[ calls.starts++ ] ?? '',
			};
			return route.fulfill( { json: { success: true, data } } );
		}
		if ( requestMatchesPayload( request, ajax.passkey_verify_registration ) ) {
			const params = requestParams( request );
			calls.verified.push( { label: params.get( 'label' ), id: JSON.parse( params.get( 'reg' ) ).id } );
			return route.fulfill( { json: { success: true, data: {} } } );
		}
		return route.continue();
	} );
	return calls;
}

test( 'passkey registration failures give one safe dialog and allow another attempt', async ( { page, fixtureApi } ) => {
	await fixtureApi.withMfaProfileFixture( async ( fixture ) => {
		const { ajax, strings } = ( await openMfaProfile( page, fixture ) ).vars.providers.passkey;
		const register = page.locator( '.shield_passkey_reg' );
		const errors = [ 'NotAllowedError', 'UnknownError', 'InvalidStateError' ];
		const calls = await mockPasskeyRegistration( page, ajax, Array( 4 ).fill( 'Phone' ), errors );
		let failStart = true;
		await page.route( '**/admin-ajax.php*', ( route ) => {
			if ( failStart && requestMatchesPayload( route.request(), ajax.passkey_start_registration ) ) {
				failStart = false;
				return route.fulfill( { json: { success: false, data: { message: 'private start detail' } } } );
			}
			return route.fallback();
		} );

		for ( const [ attempt, message ] of [ strings.failed, strings.failed, strings.failed, strings.already_registered ].entries() ) {
			await register.click();
			const dialog = await expectNamedMfaDialog( page );
			await expect( dialog ).toHaveAccessibleDescription( message );
			expect( await page.evaluate( () => window.passkeyCreations ) ).toBe( attempt );
			await dialog.locator( '.shield-accessible-dialog__confirm' ).click();
			await expect( register ).toBeFocused();
			await expectNoMfaDialog( page );
			expect( calls.verified ).toEqual( [] );
		}

		const redraw = waitForMfaProfileRenderResponse( page );
		await register.click();
		await redraw;
		expect( calls.verified ).toEqual( [ { label: 'Phone', id: 'AQ' } ] );
	} );
} );

test( 'passkey creation waits for a valid label and can be retried after cancellation', async ( { page, fixtureApi } ) => {
	await fixtureApi.withMfaProfileFixture( async ( fixture ) => {
		const renderData = await openMfaProfile( page, fixture );
		const calls = await mockPasskeyRegistration( page, renderData.vars.providers.passkey.ajax );
		const register = page.locator( '.shield_passkey_reg' );
		await register.click();
		const dialog = await expectNamedMfaDialog( page );
		await dialog.locator( '.shield-accessible-dialog__cancel' ).click();
		await expect( register ).toBeFocused();
		await expectNoMfaDialog( page );
		expect( await page.evaluate( () => window.passkeyCreations ) ).toBe( 0 );
		expect( calls ).toEqual( { starts: 1, verified: [] } );

		await register.click();
		const input = dialog.getByRole( 'textbox' );
		const confirm = dialog.locator( '.shield-accessible-dialog__confirm' );
		await input.fill( 'bad!' );
		await confirm.click();
		await expect( input ).toHaveAttribute( 'aria-invalid', 'true' );
		expect( await page.evaluate( () => window.passkeyCreations ) ).toBe( 0 );

		await input.fill( 'Laptop_1' );
		const redraw = waitForMfaProfileRenderResponse( page );
		await confirm.click();
		await redraw;
		expect( await page.evaluate( () => window.passkeyCreations ) ).toBe( 1 );
		expect( calls ).toEqual( { starts: 2, verified: [ { label: 'Laptop_1', id: 'AQ' } ] } );
	} );
} );

async function removePasskey( page, button ) {
	await button.click();
	const dialog = await expectNamedMfaDialog( page );
	const confirm = dialog.locator( '.shield-accessible-dialog__confirm' );
	await confirm.click();
	// Acknowledge the result so the profile redraws.
	await expectMfaDialogTitleState( dialog, { hidden: true } );
	await confirm.click();
	await expect( button ).toHaveCount( 0 );
}

test( 'passkey registration starts once, skips only valid presets and survives profile redraws', async ( { page, fixtureApi } ) => {
	await fixtureApi.withMfaProfileFixture( async ( fixture ) => {
		const renderData = await openMfaProfile( page, fixture );
		const ajax = renderData.vars.providers.passkey.ajax;
		const calls = await mockPasskeyRegistration( page, ajax, [ 'Phone', 'A label too long for a passkey' ] );
		const register = page.locator( '.shield_passkey_reg' );
		await expect( register ).toBeEnabled();
		const redraw = waitForMfaProfileRenderResponse( page );
		// Both clicks run in the same turn, before the first start request can resolve.
		await register.evaluate( ( button ) => {
			button.click();
			button.click();
		} );
		await redraw;
		expect( calls ).toEqual( { starts: 1, verified: [ { label: 'Phone', id: 'AQ' } ] } );
		expect( await page.evaluate( () => window.passkeyCreations ) ).toBe( 1 );
		await expectNoMfaDialog( page );

		await removePasskey( page, page.getByRole( 'button', { name: /Desk Key/ } ) );
		await register.click();
		const dialog = await expectNamedMfaDialog( page );
		await expect( dialog.getByRole( 'textbox' ) ).toBeVisible();
		await dialog.locator( '.shield-accessible-dialog__cancel' ).click();
		await expect( register ).toBeFocused();
		expect( calls.starts ).toBe( 2 );
		expect( await page.evaluate( () => window.passkeyCreations ) ).toBe( 1 );
	} );
} );

test( 'without WebAuthn, passkey removal still requires confirmation and registration stays disabled', async ( { page, fixtureApi } ) => {
	await page.addInitScript( () => {
		window.PublicKeyCredential = undefined;
	} );
	await fixtureApi.withMfaProfileFixture( async ( fixture ) => {
		const renderData = await openMfaProfile( page, fixture );
		const ajax = renderData.vars.providers.passkey.ajax;
		let removals = 0;
		page.on( 'request', ( request ) => {
			if ( requestMatchesPayload( request, ajax.passkey_remove_registration ) ) {
				removals++;
			}
		} );

		const register = page.locator( '.shield_passkey_reg' );
		await expect( register ).toBeDisabled();
		const desk = page.getByRole( 'button', { name: /Desk Key/ } );
		const spare = page.getByRole( 'button', { name: /Spare Key/ } );
		await desk.click();
		const dialog = await expectNamedMfaDialog( page );
		await dialog.locator( '.shield-accessible-dialog__cancel' ).click();
		await expect( desk ).toBeFocused();
		expect( removals ).toBe( 0 );

		await removePasskey( page, desk );
		await expect( spare ).toBeVisible();
		await expect( register ).toBeDisabled();
		expect( removals ).toBe( 1 );
		expect( ( await fixtureApi.inspectMfaProfileFixture() ).user_record_counts.passkey ).toBe( 1 );
		await removePasskey( page, spare );
		expect( removals ).toBe( 2 );
		await expect( register ).toBeDisabled();
	} );
} );

test( 'yubikey label prompt is labelled and validates inline', async ( { page, fixtureApi } ) => {
	const nativeDialogs = installNativeDialogGuard( page );
	await fixtureApi.withMfaProfileFixture( async ( fixture ) => {
		const renderData = await openMfaProfile( page, fixture );
		let matchingRequests = 0;
		page.on( 'request', ( request ) => {
			if ( requestMatchesPayload( request, renderData.vars.providers.yubi.ajax.profile_yubikey_toggle ) ) {
				matchingRequests++;
			}
		} );

		const launcher = page.locator( 'input.shield_yubi_otp' );
		await expect( launcher ).toBeVisible();
		await launcher.fill( 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa' );
		await launcher.press( 'Enter' );

		const dialog = await expectNamedMfaDialog( page );
		const input = dialog.locator( '#ShieldMfaDialogInput' );
		const inputLabel = dialog.locator( 'label[for="ShieldMfaDialogInput"]' );
		await expect( inputLabel ).toHaveCount( 1 );
		await expect( input ).toHaveAccessibleName( /\S/ );

		await input.fill( 'bad!' );
		await dialog.locator( '.shield-accessible-dialog__confirm' ).click();
		await expect( input ).toHaveAttribute( 'aria-invalid', 'true' );
		const validationId = await expectConnectedReference( page, input, 'aria-describedby', { visible: true } );
		await expect( page.locator( `#${validationId}` ) ).toHaveAttribute( 'role', 'alert' );

		await dialog.locator( '.shield-accessible-dialog__cancel' ).click();
		await expectMfaDialogHidden( page );
		await expect( launcher ).toBeFocused();
		expect( matchingRequests ).toBe( 0 );
		expect( nativeDialogs ).toEqual( [] );
	} );
} );

test( 'remove-all confirm on user-edit profile uses accessible modal', async ( { page, fixtureApi } ) => {
	const nativeDialogs = installNativeDialogGuard( page );
	await fixtureApi.withMfaProfileFixture( async ( fixture ) => {
		await openMfaEditProfile( page, fixture );
		const data = await userprofileBootstrapData( page );
		let matchingRequests = 0;
		page.on( 'request', ( request ) => {
			if ( requestMatchesPayload( request, data.ajax.mfa_remove_all ) ) {
				matchingRequests++;
			}
		} );

		const launcher = page.locator( '.shield_mfa_remove_all' );
		await launcher.click();

		const dialog = await expectNamedMfaDialog( page );
		await dialog.locator( '.shield-accessible-dialog__cancel' ).click();
		await expectMfaDialogHidden( page );
		await expect( launcher ).toBeFocused();
		expect( matchingRequests ).toBe( 0 );
		expect( nativeDialogs ).toEqual( [] );
	} );
} );

test( 'active MFA profile dialog has no scoped axe violations', async ( { page, fixtureApi } ) => {
	const nativeDialogs = installNativeDialogGuard( page );
	await fixtureApi.withMfaProfileFixture( async ( fixture ) => {
		await openMfaProfile( page, fixture );

		await page.locator( '.shield-del-backup-login-code' ).click();
		const dialog = await expectNamedMfaDialog( page );
		await expectNoAxeViolations( page );
		await dialog.locator( '.shield-accessible-dialog__cancel' ).click();
		await expectMfaDialogHidden( page );
		expect( nativeDialogs ).toEqual( [] );
	} );
} );
