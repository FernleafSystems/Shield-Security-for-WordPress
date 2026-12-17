const { test, expect } = require( './support/shield-test' );
const { expectNoAxeViolations } = require( './support/accessibility' );
const { expectConnectedNonEmptyReference } = require( './support/modal-accessibility' );
const { openShieldRoute } = require( './support/shield-browser' );

async function expectNonEmptyAriaLabel( locator ) {
	expect(
		await locator.evaluate( ( node ) => ( node.getAttribute( 'aria-label' ) || '' ).trim().length > 0 )
	).toBe( true );
}

function isReportsChartRequest( request ) {
	const params = new URLSearchParams( request.postData() || '' );
	return request.method() === 'POST'
		&& request.url().includes( '/admin-ajax.php' )
		&& params.get( 'ex' ) === 'render_chart_trends';
}

async function exerciseReportsChart( page ) {
	const form = page.locator( '[data-reports-trends-form="1"]' );
	const events = form.locator( 'input[name="event_keys[]"]' );
	const period = form.locator( 'select[name="period_key"]' );
	const pause = form.locator( '#ShieldReportsTrendsPause' );
	const results = form.locator( '[data-reports-chart-results="1"]' );
	const chartPeriod = results.locator( '[data-reports-chart-period="1"]' );
	await expect( results ).toBeVisible( { timeout: 20_000 } );
	await expect( pause ).not.toBeChecked();

	const initialPeriod = await period.inputValue();
	const otherPeriod = period.locator( 'option:not(:checked)' ).first();
	const otherLabel = await otherPeriod.textContent();
	const requests = [];
	await page.route( '**/admin-ajax.php*', ( route ) => {
		if ( !isReportsChartRequest( route.request() ) ) {
			return route.fallback();
		}
		requests.push( route );
		// Hold the first update so the busy state can be checked without racing WordPress.
		if ( requests.length > 1 ) {
			return route.continue();
		}
	} );

	await period.selectOption( await otherPeriod.getAttribute( 'value' ) );
	await expect.poll( () => requests.length ).toBe( 1 );
	await expect( period ).toBeDisabled();
	await expect( form.locator( 'input[name="event_keys[]"]:enabled' ) ).toHaveCount( 0 );
	await expect( form.getByRole( 'status' ) ).toBeVisible();
	await requests[ 0 ].fulfill( { json: { success: false, data: {} } } );
	await expect( form.getByRole( 'alert' ) ).toBeVisible();
	await expect( period ).toBeEnabled();

	// Keep a valid selection even when the saved chart has only one event.
	const initialEvents = await events.evaluateAll( inputs => inputs.map( input => input.checked ) );
	const legend = results.locator( '[data-reports-chart-legend="1"]' );
	const initialLegend = await legend.textContent();
	const toggled = initialEvents.slice( 1 ).some( Boolean ) ? events.first() : events.nth( 1 );
	await toggled.press( 'Space' );
	await expect( chartPeriod ).toHaveText( otherLabel );
	await expect( toggled ).toBeFocused();
	await expect( results ).toBeVisible();
	await expect( legend ).not.toHaveText( initialLegend );
	expect( requests ).toHaveLength( 2 );

	await pause.check();
	for ( const event of await events.all() ) {
		if ( await event.isChecked() ) {
			await event.press( 'Space' );
		}
	}
	await pause.uncheck();
	await expect( form.locator( '[data-reports-chart-empty="1"]' ) ).toBeVisible();
	await expect( results ).toBeHidden();
	expect( requests ).toHaveLength( 2 );

	await pause.check();
	for ( const [ index, selected ] of initialEvents.entries() ) {
		if ( selected ) {
			await events.nth( index ).press( 'Space' );
		}
	}
	await period.selectOption( initialPeriod );
	expect( requests ).toHaveLength( 2 );
	await pause.uncheck();
	await expect( chartPeriod ).toHaveText( await period.locator( 'option:checked' ).textContent() );
	await expect( results ).toBeVisible();
	await expect( pause ).toBeEnabled();
	expect( requests ).toHaveLength( 3 );
	await expect( legend ).toHaveText( initialLegend );
}

const routeAccessibilitySmokeScenarios = [
	{
		id: 'actions-overview',
		route: { nav: 'scans', nav_sub: 'overview' },
		rootSelector: '[data-actions-landing="1"]',
	},
	{
		id: 'configure-overview',
		route: { nav: 'zones', nav_sub: 'overview' },
		rootSelector: '[data-configure-landing="1"]',
	},
	{
		id: 'investigate-overview',
		route: { nav: 'activity', nav_sub: 'overview' },
		rootSelector: '[data-investigate-landing="1"]',
	},
	{
		id: 'reports-overview',
		route: { nav: 'reports', nav_sub: 'overview' },
		rootSelector: '[data-reports-landing="1"]',
	},
	{
		id: 'reports-list',
		route: { nav: 'reports', nav_sub: 'overview', workspace: 'list' },
		rootSelector: '[data-reports-tabpanel="list"]',
	},
	{
		id: 'reports-charts',
		route: { nav: 'reports', nav_sub: 'overview', workspace: 'charts' },
		rootSelector: '[data-reports-tabpanel="charts"]',
		exercise: exerciseReportsChart,
	},
	{
		id: 'activity-log',
		route: { nav: 'activity', nav_sub: 'logs' },
		rootSelector: '[data-investigate-tabpanel="activity"]',
	},
	{
		id: 'web-request-log',
		route: { nav: 'traffic', nav_sub: 'logs' },
		rootSelector: '#ShieldTable-TrafficViewer',
	},
	{
		id: 'sessions',
		route: { nav: 'activity', nav_sub: 'sessions' },
		rootSelector: '#ShieldTable-SessionsViewer',
	},
	{
		id: 'debug',
		route: { nav: 'tools', nav_sub: 'debug' },
		rootSelector: '[data-operator-step-tabs="1"]',
	},
	{
		id: 'manual-scan',
		route: { nav: 'scans', nav_sub: 'run' },
		rootSelector: '#StartScans',
	},
	{
		id: 'traffic-live',
		route: { nav: 'traffic', nav_sub: 'live' },
		rootSelector: '#SectionTrafficLiveLogs',
	},
	{
		id: 'ip-rules',
		route: { nav: 'ips', nav_sub: 'rules' },
		rootSelector: '[data-investigate-tabpanel="ip_rules"]',
	},
];

test( 'dashboard overview passes axe smoke', async ( { page } ) => {
	await openShieldRoute( page, {
		nav: 'dashboard',
		nav_sub: 'overview',
	} );

	await expect( page.locator( '#PageContainer-Apto' ) ).toBeVisible();
	const recentEvents = page.locator( '.dashboard-recent-events' );
	const recentEventItems = recentEvents.locator( '.dashboard-recent-events__item' );
	await expect( recentEvents ).toHaveRole( 'list' );
	expect( await recentEventItems.count() ).toBeGreaterThan( 0 );
	await expect( recentEventItems.first() ).toHaveRole( 'listitem' );
	await expect( recentEventItems.first() ).toHaveAccessibleName( /\S/ );

	// Each event row shows what happened and when, side by side.
	const firstEvent = recentEventItems.first();
	await expect( firstEvent.locator( '.dashboard-recent-events__label' ) ).toBeVisible();
	await expect( firstEvent.locator( '.dashboard-recent-events__time' ) ).toBeVisible();
	await expectNoAxeViolations( page, '#PageContainer-Apto' );
} );

async function expectAccessibleAdminShell( page ) {
	const shell = page.locator( '#PageContainer-Apto' );
	await expect( shell ).toHaveAttribute( 'role', 'region' );
	await expectConnectedNonEmptyReference( page, shell, 'aria-labelledby' );

	await expect( page.locator( '#wpbody' ) ).toHaveAttribute( 'role', 'main' );
	await expect( page.getByRole( 'main' ) ).toHaveCount( 1 );

	const shellTitle = page.locator( '#ShieldAdminShellTitle' );
	await expect( shellTitle ).toHaveCount( 1 );
	await expect( shellTitle ).toHaveAccessibleName( /\S/ );
	await expect( shell ).toHaveAccessibleName( /\S/ );

	const contentPane = page.locator( '#PageMainBody_Inner-Apto' );
	await expect( contentPane ).toHaveCount( 1 );
	await expect( contentPane ).toHaveRole( 'group' );
	await expectNonEmptyAriaLabel( contentPane );

	const sidebar = page.locator( '#PageMainSide-Apto' );
	await expect( sidebar ).toHaveCount( 1 );
	await expect( sidebar ).toHaveRole( 'group' );
	await expectNonEmptyAriaLabel( sidebar );

	const navigation = page.locator( 'nav#NavSideBar' );
	await expect( navigation ).toHaveCount( 1 );
	await expect( navigation ).toHaveRole( 'navigation' );
	await expectNonEmptyAriaLabel( navigation );
}

test( 'admin shell exposes stable accessibility landmarks', async ( { page } ) => {
	await openShieldRoute( page, {
		nav: 'dashboard',
		nav_sub: 'overview',
	} );

	await expectAccessibleAdminShell( page );
	await expectNoAxeViolations( page, '#PageContainer-Apto' );
} );

for ( const scenario of routeAccessibilitySmokeScenarios ) {
	test( `${scenario.id} route preserves admin shell and scoped axe contract`, async ( { page } ) => {
		await openShieldRoute( page, scenario.route );

		await expect( page.locator( scenario.rootSelector ) ).toBeVisible();
		if ( scenario.exercise ) {
			await scenario.exercise( page );
		}
		await expectAccessibleAdminShell( page );
		await expectNoAxeViolations( page, '#PageContainer-Apto' );
	} );
}

test( 'plugin investigate page preserves accessible admin shell for a loaded subject state', async ( { page } ) => {
	await openShieldRoute( page, {
		nav: 'activity',
		nav_sub: 'by_plugin',
		plugin_slug: 'wp-simple-firewall/icwp-wpsf.php',
	} );

	await expect( page.locator( '[data-investigate-subject-header="1"]' ) ).toBeVisible();
	await expectAccessibleAdminShell( page );
	await expectNoAxeViolations( page, '#PageContainer-Apto' );
} );
