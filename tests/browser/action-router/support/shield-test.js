const base = require( '@playwright/test' );
const AxeBuilder = require( '@axe-core/playwright' ).default;
const fs = require( 'fs' );
const path = require( 'path' );

const SHIELD_PAGE = 'icwp-wpsf-plugin';

function buildShieldUrl( params = {} ) {
	const search = new URLSearchParams( {
		page: SHIELD_PAGE,
		...params,
	} );

	return `/wp-admin/admin.php?${search.toString()}`;
}

function laneMap() {
	const rawMap = process.env.SHIELD_BROWSER_LANE_MAP || '';
	if ( !rawMap ) {
		throw new Error( 'SHIELD_BROWSER_LANE_MAP must be set. Use composer test:browser or php bin/shield test:browser.' );
	}

	const parsed = JSON.parse( rawMap );
	if ( !parsed || typeof parsed !== 'object' || Array.isArray( parsed ) ) {
		throw new Error( 'SHIELD_BROWSER_LANE_MAP must decode to an object.' );
	}

	return parsed;
}

function laneForParallelIndex( parallelIndex ) {
	const lane = laneMap()[ String( parallelIndex ) ];
	if ( !lane || typeof lane !== 'object' ) {
		throw new Error( `No browser lane configured for parallel index ${parallelIndex}.` );
	}

	for ( const key of [ 'laneIndex', 'baseUrl', 'fixtureToken', 'authStatePath', 'outputDir' ] ) {
		if ( lane[ key ] === undefined || lane[ key ] === null || String( lane[ key ] ).trim() === '' ) {
			throw new Error( `Browser lane ${parallelIndex} is missing ${key}.` );
		}
	}

	return {
		laneIndex: Number( lane.laneIndex ),
		baseUrl: String( lane.baseUrl ),
		fixtureToken: String( lane.fixtureToken ),
		authStatePath: String( lane.authStatePath ),
		outputDir: String( lane.outputDir ),
	};
}

async function loginAndWriteStorageState( browser, lane ) {
	fs.mkdirSync( path.dirname( lane.authStatePath ), { recursive: true } );
	const context = await browser.newContext( { baseURL: lane.baseUrl } );
	const page = await context.newPage();

	await page.goto( '/wp-admin/', { waitUntil: 'load' } );
	const loginForm = page.locator( '#loginform' );
	if ( await loginForm.count() ) {
		await submitWordPressLogin( page );
	}

	await context.storageState( { path: lane.authStatePath } );
	await context.close();
}

async function clearOverlayLayers( page ) {
	await page.evaluate( () => {
		const selectors = [
			'.modal-backdrop',
			'.modal.show',
		];

		for ( const selector of selectors ) {
			document.querySelectorAll( selector ).forEach( ( node ) => {
				node.remove();
			} );
		}
	} ).catch( () => {} );
}

async function dismissBlockingDialogs( page ) {
	if ( page.isClosed() ) {
		return;
	}

	const closeButtons = [
		'.modal.show .btn-close',
		'.modal.show [data-bs-dismiss="modal"]',
	];

	for ( const selector of closeButtons ) {
		const button = await page.$( selector );
		if ( button ) {
			await button.click( { timeout: 250 } ).catch( () => {} );
			await page.waitForTimeout( 150 );
		}
	}

	const hasOverlay = (
		( await page.$( '.modal.show' ) ) ||
		( await page.$( '.modal-backdrop' ) )
	) !== null;
	if ( hasOverlay ) {
		await page.keyboard.press( 'Escape' ).catch( () => {} );
		await page.waitForTimeout( 250 );
	}

	await clearOverlayLayers( page );
}

async function loginIfNeeded( page ) {
	const loginForm = page.locator( '#loginform' );
	if ( !( await loginForm.count() ) ) {
		return;
	}

	await submitWordPressLogin( page );
}

async function submitWordPressLogin( page ) {
	const loginForm = page.locator( '#loginform' );
	const submit = loginForm.locator( '#wp-submit' );

	await base.expect( loginForm ).toBeVisible( { timeout: 20_000 } );
	await fillWordPressLoginForm( loginForm );
	await Promise.all( [
		page.waitForURL(
			( url ) => url.pathname.includes( '/wp-admin/' ),
			{ waitUntil: 'domcontentloaded', timeout: 20_000 }
		),
		submit.click(),
	] );
}

async function fillWordPressLoginForm( loginForm, username = 'admin', password = 'password' ) {
	for ( let attempt = 0; attempt < 3; attempt++ ) {
		const values = await loginForm.evaluate( ( form, { username, password } ) => {
			const setValue = ( selector, value ) => {
				const input = form.querySelector( selector );
				if ( input === null ) {
					throw new Error( `Unable to locate WordPress login field "${selector}".` );
				}
				input.value = value;
				input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
				input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
				return input.value;
			};

			return {
				username: setValue( '#user_login', username ),
				password: setValue( '#user_pass', password ),
			};
		}, { username, password } );

		if ( values.username === username && values.password === password ) {
			return;
		}
	}

	throw new Error( 'Unable to populate WordPress login credentials.' );
}

async function waitForShieldPage( page ) {
	await dismissBlockingDialogs( page );
	await base.expect( page.locator( '#PageContainer-Apto' ) ).toBeVisible();
	await base.expect( page.locator( '#PageMain-Shield' ) ).toBeVisible();
}

async function openShieldRoute( page, params = {} ) {
	const url = buildShieldUrl( params );

	await page.goto( url, { waitUntil: 'load' } );
	await loginIfNeeded( page );
	if ( !page.url().includes( 'page=' + SHIELD_PAGE ) ) {
		await page.goto( url, { waitUntil: 'load' } );
	}

	await waitForShieldPage( page );
	return url;
}

/**
 * Records each page load from here on: a reload or a move to another page, never the address a page updates in place.
 */
function recordPageLoads( page ) {
	const loads = [];
	page.on( 'request', ( request ) => {
		if ( request.isNavigationRequest() && request.frame() === page.mainFrame() ) {
			loads.push( request.url() );
		}
	} );
	return loads;
}

async function postFixtureRequest( requestContext, fixture, action, args = [] ) {
	const response = await requestContext.post( '/wp-json/shield-browser-test/v1/fixture', {
		data: {
			fixture,
			action,
			args,
		},
	} );
	const payload = await response.json();
	if ( !response.ok() || payload?.ok !== true ) {
		const code = payload?.error?.code || `http_${response.status()}`;
		const message = payload?.error?.message || 'Browser fixture request failed.';
		throw new Error( `${code}: ${message}` );
	}

	return payload.data;
}

/**
 * Each fixture request gets a connection of its own. Reused, one can be closed by the site, idle, just as a
 * request goes out on it, and the request fails with "socket hang up".
 */
function newFixtureRequestContext( playwright, lane, storageState ) {
	return playwright.request.newContext( {
		baseURL: lane.baseUrl,
		storageState,
		extraHTTPHeaders: {
			'X-Shield-Browser-Fixture-Token': lane.fixtureToken,
			Connection: 'close',
		},
	} );
}

async function createFixtureApi( playwright, lane, authStatePath ) {
	const request = await newFixtureRequestContext( playwright, lane, authStatePath );

	async function runFixture( fixture, action, args = [] ) {
		if ( fixture !== 'security-admin' ) {
			return postFixtureRequest( request, fixture, action, args );
		}

		const securityAdminRequest = await newFixtureRequestContext( playwright, lane, authStatePath );
		try {
			return await postFixtureRequest( securityAdminRequest, fixture, action, args );
		}
		finally {
			await securityAdminRequest.dispose();
		}
	}

	return {
		cleanupAll: () => runFixture( '__all__', 'cleanup' ),
		dispose: () => request.dispose(),
		fixtureApi: {
			renderScanProgressFixture: ( state ) => runFixture( 'scan-progress', 'render', [ state ] ),
			async withActionsQueueFixture( scenario, runScenario ) {
				let seeded = false;
				let result;
				let leftoverPaths = [];
				try {
					const contract = await runFixture( 'actions-queue', 'seed', [ scenario ] );
					seeded = true;
					result = await runScenario( contract );
				}
				finally {
					if ( seeded ) {
						leftoverPaths = ( await runFixture( 'actions-queue', 'cleanup' ) ).leftover_paths;
					}
				}
				// Only reached when the scenario passed, so a leftover never hides the scenario's own failure.
				if ( leftoverPaths.length > 0 ) {
					throw new Error( `Actions Queue fixture cleanup couldn't remove: ${leftoverPaths.join( ', ' )}` );
				}
				return result;
			},
			async inspectDashboardDefaultsFixture() {
				return runFixture( 'dashboard-defaults', 'inspect' );
			},
			async resetDashboardDefaultsFixture() {
				return runFixture( 'dashboard-defaults', 'reset-defaults' );
			},
			async prepareDashboardActionsAllClearFixture() {
				return runFixture( 'dashboard-defaults', 'prepare-actions-all-clear' );
			},
			async prepareDashboardMaintenanceWarningFixture() {
				return runFixture( 'dashboard-defaults', 'prepare-maintenance-warning' );
			},
			// Switches Central linking on for the site, with no connection or codes left over.
			async withCentralFixture( runScenario ) {
				try {
					return await runScenario( await runFixture( 'central', 'reset' ) );
				}
				finally {
					await runFixture( 'central', 'cleanup' );
				}
			},
			/**
			 * One offence recorded just now, so the dashboard has an activity stat to show.
			 */
			async withDashboardActivityFixture( runScenario ) {
				let seeded = false;
				try {
					const contract = await runFixture( 'dashboard-activity', 'seed' );
					seeded = true;
					return await runScenario( contract );
				}
				finally {
					if ( seeded ) {
						await runFixture( 'dashboard-activity', 'cleanup' );
					}
				}
			},
			async withDashboardDefaultsFixture( runScenario ) {
				let seeded = false;
				try {
					const contract = await runFixture( 'dashboard-defaults', 'seed' );
					seeded = true;
					return await runScenario( contract );
				}
				finally {
					if ( seeded ) {
						await runFixture( 'dashboard-defaults', 'cleanup' );
					}
				}
			},
			async withImportExportFileFixture( runScenario ) {
				let seeded = false;
				try {
					const contract = await runFixture( 'import-export-file', 'seed' );
					seeded = true;
					return await runScenario( contract );
				}
				finally {
					if ( seeded ) {
						await runFixture( 'import-export-file', 'cleanup' );
					}
				}
			},
			async withImportExportNetworkFixture( runScenario, args = [] ) {
				let seeded = false;
				try {
					const contract = await runFixture( 'import-export-network', 'seed', args );
					seeded = true;
					return await runScenario( contract );
				}
				finally {
					if ( seeded ) {
						await runFixture( 'import-export-network', 'cleanup' );
					}
				}
			},
			async withIpAnalysisActivityMetaFixture( runScenario ) {
				let seeded = false;
				try {
					const contract = await runFixture( 'ip-analysis-activity-meta', 'seed' );
					seeded = true;
					return await runScenario( contract );
				}
				finally {
					if ( seeded ) {
						await runFixture( 'ip-analysis-activity-meta', 'cleanup' );
					}
				}
			},
			async inspectIpAnalysisActivityMetaFixture() {
				return runFixture( 'ip-analysis-activity-meta', 'inspect' );
			},
			async withUserTimelineFixture( runScenario ) {
				const fixture = await runFixture( 'user-timeline', 'seed' );
				try {
					return await runScenario( fixture );
				}
				finally {
					await runFixture( 'user-timeline', 'cleanup' );
				}
			},
			async withIpDetectBackgroundFixture( runScenario ) {
				let seeded = false;
				try {
					const contract = await runFixture( 'ip-detect-background', 'seed' );
					seeded = true;
					return await runScenario( contract );
				}
				finally {
					if ( seeded ) {
						await runFixture( 'ip-detect-background', 'cleanup' );
					}
				}
			},
			async withIpRulesTableFixture( runScenario ) {
				let seeded = false;
				try {
					const contract = await runFixture( 'ip-rules-table', 'seed' );
					seeded = true;
					return await runScenario( contract );
				}
				finally {
					if ( seeded ) {
						await runFixture( 'ip-rules-table', 'cleanup' );
					}
				}
			},
			async inspectLicenseClearFixture() {
				return runFixture( 'license-clear', 'inspect' );
			},
			async inspectLiveTrafficToggleFixture() {
				return runFixture( 'live-traffic-toggle', 'inspect' );
			},
			async inspectReportEmailHoldFixture() {
				return runFixture( 'report-email-hold', 'inspect' );
			},
			async withLicenseClearFixture( runScenario ) {
				let seeded = false;
				try {
					const contract = await runFixture( 'license-clear', 'seed' );
					seeded = true;
					return await runScenario( contract );
				}
				finally {
					if ( seeded ) {
						await runFixture( 'license-clear', 'cleanup' );
					}
				}
			},
			async inspectPluginDisabledFixture() {
				return runFixture( 'plugin-disabled', 'inspect' );
			},
			async withPluginDisabledFixture( runScenario ) {
				let seeded = false;
				try {
					const contract = await runFixture( 'plugin-disabled', 'seed' );
					seeded = true;
					return await runScenario( contract );
				}
				finally {
					if ( seeded ) {
						await runFixture( 'plugin-disabled', 'cleanup' );
					}
				}
			},
			async withFirewallRulesFixture( runScenario ) {
				let seeded = false;
				try {
					const contract = await runFixture( 'firewall-rules', 'seed' );
					seeded = true;
					return await runScenario( contract );
				}
				finally {
					if ( seeded ) {
						await runFixture( 'firewall-rules', 'cleanup' );
					}
				}
			},
			async inspectFirewallRulesFixture() {
				return runFixture( 'firewall-rules', 'inspect' );
			},
			async withLiveTrafficToggleFixture( runScenario ) {
				let seeded = false;
				try {
					const contract = await runFixture( 'live-traffic-toggle', 'seed' );
					seeded = true;
					return await runScenario( contract );
				}
				finally {
					if ( seeded ) {
						await runFixture( 'live-traffic-toggle', 'cleanup' );
					}
				}
			},
			async withReportEmailHoldFixture( runScenario ) {
				let seeded = false;
				try {
					const contract = await runFixture( 'report-email-hold', 'seed' );
					seeded = true;
					return await runScenario( contract );
				}
				finally {
					if ( seeded ) {
						await runFixture( 'report-email-hold', 'cleanup' );
					}
				}
			},
			async withMainwpSitesFixture( runScenario ) {
				let seeded = false;
				try {
					const contract = await runFixture( 'mainwp-sites', 'seed' );
					seeded = true;
					return await runScenario( contract );
				}
				finally {
					if ( seeded ) {
						await runFixture( 'mainwp-sites', 'cleanup' );
					}
				}
			},
			async withUnlicensedFixture( runScenario ) {
				let seeded = false;
				try {
					const contract = await runFixture( 'unlicensed', 'seed' );
					seeded = true;
					return await runScenario( contract );
				}
				finally {
					if ( seeded ) {
						await runFixture( 'unlicensed', 'cleanup' );
					}
				}
			},
			async inspectLoginGuardCoreFixture() {
				return runFixture( 'login-guard-core', 'inspect' );
			},
			async withLoginGuardCoreFixture( scenario, runScenario ) {
				if ( typeof scenario !== 'string' || scenario.trim() === '' ) {
					throw new Error( 'Login Guard Core fixture scenario is required.' );
				}
				if ( typeof runScenario !== 'function' ) {
					throw new Error( 'Login Guard Core fixture callback is required.' );
				}
				let seeded = false;
				try {
					const contract = await runFixture( 'login-guard-core', 'seed', [ scenario ] );
					seeded = true;
					return await runScenario( contract );
				}
				finally {
					if ( seeded ) {
						await runFixture( 'login-guard-core', 'cleanup' );
					}
				}
			},
			async inspectMfaProfileFixture() {
				return runFixture( 'mfa-profile', 'inspect' );
			},
			async withMfaProfileFixture( runScenario ) {
				let seeded = false;
				try {
					const contract = await runFixture( 'mfa-profile', 'seed' );
					seeded = true;
					return await runScenario( contract );
				}
				finally {
					if ( seeded ) {
						await runFixture( 'mfa-profile', 'cleanup' );
					}
				}
			},
			async inspectNotBotAltchaFixture( ip = '' ) {
				return runFixture( 'notbot-altcha', 'inspect', [ ip ] );
			},
			async addNotBotIp( ip ) {
				return runFixture( 'notbot-altcha', 'add-ip', [ ip ] );
			},
			async setNotBotMode( mode ) {
				return runFixture( 'notbot-altcha', 'mode', [ mode ] );
			},
			async setNotBotTiming( timing ) {
				return runFixture( 'notbot-altcha', 'timing', [ JSON.stringify( timing ) ] );
			},
			async withNotBotAltchaFixture( ipOrRunScenario, maybeRunScenario ) {
				let seeded = false;
				const runScenario = typeof ipOrRunScenario === 'function' ? ipOrRunScenario : maybeRunScenario;
				const args = typeof ipOrRunScenario === 'function' ? [] : [ String( ipOrRunScenario ) ];
				try {
					const contract = await runFixture( 'notbot-altcha', 'seed', args );
					seeded = true;
					return await runScenario( contract );
				}
				finally {
					if ( seeded ) {
						await runFixture( 'notbot-altcha', 'cleanup' );
					}
				}
			},
			async withPublicBlockRecoveryFixture( scenario, runScenario ) {
				let seeded = false;
				try {
					const contract = await runFixture( 'public-block-recovery', 'seed', [ scenario ] );
					seeded = true;
					return await runScenario( contract );
				}
				finally {
					if ( seeded ) {
						await runFixture( 'public-block-recovery', 'cleanup' );
					}
				}
			},
			async inspectSecurityAdminFixture() {
				return runFixture( 'security-admin', 'inspect' );
			},
			async withSecurityAdminFixture( scenario, runScenario ) {
				if ( typeof scenario !== 'string' || scenario.trim() === '' ) {
					throw new Error( 'Security Admin fixture scenario is required.' );
				}
				if ( typeof runScenario !== 'function' ) {
					throw new Error( 'Security Admin fixture callback is required.' );
				}
				let seeded = false;
				try {
					const contract = await runFixture( 'security-admin', 'seed', [ scenario ] );
					seeded = true;
					return await runScenario( contract );
				}
				finally {
					if ( seeded ) {
						await runFixture( 'security-admin', 'cleanup' );
					}
				}
			},
			async withSecurityHeadersFixture( runScenario ) {
				let seeded = false;
				try {
					const contract = await runFixture( 'security-headers', 'seed' );
					seeded = true;
					return await runScenario( contract );
				}
				finally {
					if ( seeded ) {
						await runFixture( 'security-headers', 'cleanup' );
					}
				}
			},
			/**
			 * @param {'dismissed'|'first_run'|'protection_level'} scenario the guide closed for good, untouched on a site
			 *   installed just now, or as it is with the settings a protection level sets kept aside to be put back
			 */
			async withSetupGuideStateFixture( scenario, runScenario ) {
				let seeded = false;
				try {
					const contract = await runFixture( 'setup-guide-state', 'seed', [ scenario ] );
					seeded = true;
					return await runScenario( contract );
				}
				finally {
					if ( seeded ) {
						await runFixture( 'setup-guide-state', 'cleanup' );
					}
				}
			},
		},
	};
}

const test = base.test.extend( {
	lane: [
		async ( {}, use, testInfo ) => {
			await use( laneForParallelIndex( testInfo.parallelIndex ) );
		},
		{ scope: 'worker' },
	],
	authStatePath: [
		async ( { browser, lane }, use ) => {
			await loginAndWriteStorageState( browser, lane );
			await use( lane.authStatePath );
		},
		{ scope: 'worker' },
	],
	fixtureApi: [
		async ( { playwright, lane, authStatePath }, use ) => {
			const api = await createFixtureApi( playwright, lane, authStatePath );
			await api.cleanupAll();
			try {
				await use( api.fixtureApi );
			}
			finally {
				await api.cleanupAll();
				await api.dispose();
			}
		},
		{ scope: 'worker' },
	],
	fixtureRequest: [
		async ( { playwright, lane }, use ) => {
			const request = await newFixtureRequestContext( playwright, lane );
			try {
				await use( request );
			}
			finally {
				await request.dispose();
			}
		},
		{ scope: 'worker' },
	],
	// Tests in a lane share one admin user, so reset per-user display choices before each test.
	resetUserUiState: [
		async ( { fixtureRequest }, use ) => {
			await postFixtureRequest( fixtureRequest, 'user-ui-state', 'reset' );
			await use();
		},
		{ auto: true },
	],
	context: async ( { browser, lane, authStatePath }, use ) => {
		if ( !fs.existsSync( authStatePath ) ) {
			await loginAndWriteStorageState( browser, lane );
		}
		const context = await browser.newContext( {
			baseURL: lane.baseUrl,
			storageState: authStatePath,
		} );
		await use( context );
		await context.close();
	},
} );

module.exports = {
	AxeBuilder,
	buildShieldUrl,
	dismissBlockingDialogs,
	fillWordPressLoginForm,
	expect: base.expect,
	openShieldRoute,
	recordPageLoads,
	submitWordPressLogin,
	test,
	waitForShieldPage,
};
