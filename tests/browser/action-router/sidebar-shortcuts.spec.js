const { test, expect, openShieldRoute } = require( './support/shield-test' );
const { expectShieldAjaxSuccess, waitForShieldAjaxAction } = require( './support/security-assertions' );
const { expectNoAxeViolations } = require( './support/accessibility' );

test( 'sidebar saves the page and current tab once, restores the tab and confirms removal', async ( { page, fixtureApi } ) => {
	await fixtureApi.withImportExportNetworkFixture( async () => {
		await openShieldRoute( page, { nav: 'tools', nav_sub: 'importexport' } );
		const sidebar = page.locator( '#NavSideBar' );
		const add = sidebar.getByRole( 'button', { name: 'Add shortcut' } );
		const tabChoice = sidebar.getByRole( 'button', { name: /Current tab/ } );
		const pageChoice = sidebar.getByRole( 'button', { name: /Whole page/ } );
		const file = page.getByRole( 'tab', { name: 'Import/Export File' } );
		const network = page.getByRole( 'tab', { name: 'Network Sync' } );
		const fileLink = sidebar.getByRole( 'link', { name: /Import\/Export File/ } );
		const remove = sidebar.getByRole( 'button', { name: /Remove shortcut/ } );

		await file.click();
		await add.focus();
		await expect( page.getByRole( 'tooltip' ) ).toContainText( /Import \/ Export.*Import\/Export File/ );
		await add.press( 'Enter' );
		await expect( tabChoice ).toContainText( 'Import/Export File' );
		await expect( pageChoice ).toBeVisible();
		await expectNoAxeViolations( page, '#NavSideBar' );
		await page.keyboard.press( 'Escape' );
		await expect( add ).toBeFocused();
		await add.click();
		await tabChoice.click();
		await expect( fileLink ).toBeVisible();
		await expect( add ).toHaveAccessibleName( 'Add shortcut to Import / Export' );
		await expect( add ).not.toHaveAttribute( 'aria-expanded' );
		await add.press( 'Enter' );
		await expect( remove ).toHaveCount( 2 );
		await expect( add ).toBeDisabled();

		await network.click();
		await expect( add ).toHaveAccessibleName( 'Add shortcut to Network Sync' );
		await fileLink.click();
		await expect( file ).toHaveAttribute( 'aria-selected', 'true' );

		await openShieldRoute( page, { nav: 'reports', nav_sub: 'overview' } );
		await expect( fileLink ).toHaveCount( 1 );
		await fileLink.click();
		await expect( file ).toHaveAttribute( 'aria-selected', 'true' );
		await expect( add ).toBeDisabled();
		await remove.first().click();
		await expect( sidebar.getByRole( 'group', { name: /Remove this shortcut.*Import\/Export File/ } ) ).toBeVisible();
		await sidebar.getByRole( 'button', { name: 'No', exact: true } ).click();
		await expect( remove.first() ).toBeFocused();
		await expect( remove ).toHaveCount( 2 );
		for ( const remaining of [ 1, 0 ] ) {
			await remove.first().click();
			await sidebar.getByRole( 'button', { name: 'Yes', exact: true } ).click();
			await expect( remove ).toHaveCount( remaining );
		}
		await page.reload();
		await expect( add ).toBeEnabled();
		await expect( fileLink ).toHaveCount( 0 );
	}, [ 'profile-client' ] );
} );

test( 'a managed shortcut is announced and cannot be removed or added again', async ( { page, fixtureApi } ) => {
	await fixtureApi.withImportExportNetworkFixture( async () => {
		await openShieldRoute( page, { nav: 'tools', nav_sub: 'importexport' } );
		const sidebar = page.locator( '#NavSideBar' );
		await sidebar.getByRole( 'link', { name: /Import\/Export File.*Managed by your master site/ } ).click();
		await expect( page.getByRole( 'tab', { name: 'Import/Export File' } ) ).toHaveAttribute( 'aria-selected', 'true' );
		await expect( sidebar.getByRole( 'button', { name: /Remove shortcut/ } ) ).toHaveCount( 0 );
		await sidebar.getByRole( 'button', { name: 'Add shortcut to Import / Export' } ).click();
		await expect( sidebar.getByRole( 'button', { name: /Remove shortcut/ } ) ).toHaveCount( 1 );
		await expect( sidebar.getByRole( 'button', { name: /Add shortcut/ } ) ).toBeDisabled();
	}, [ 'connected-master', 'managed-shortcuts' ] );
} );

test( 'the sidebar explains unavailable shortcuts and names the default tab before saving', async ( { page, fixtureApi } ) => {
	// Leave room for all three links so focusing the saved shortcut does not scroll Add away from the pointer.
	await page.setViewportSize( { width: 1440, height: 960 } );
	await fixtureApi.withImportExportNetworkFixture( async () => {
		const sidebar = page.locator( '#NavSideBar' );
		const add = sidebar.getByRole( 'button', { name: 'Add shortcut' } );
		const tip = page.getByRole( 'tooltip' );
		await openShieldRoute( page, { nav: 'dashboard', nav_sub: 'overview' } );
		await expect( add ).toBeVisible();
		await expect( add ).toBeDisabled();
		await add.focus();
		await expect( tip ).toHaveText( await add.getAttribute( 'data-disabled' ) );
		await page.keyboard.press( 'Escape' );
		await expect( tip ).toHaveCount( 0 );
		await add.press( 'Enter' );
		await expect( sidebar.getByRole( 'button', { name: /Remove shortcut/ } ) ).toHaveCount( 0 );

		for ( const [ nav, label ] of [ [ 'zones', 'Search' ], [ 'reports', 'Charts & Trends' ], [ 'activity', 'Lookup' ] ] ) {
			await openShieldRoute( page, { nav, nav_sub: 'overview' } );
			await expect( add ).toBeEnabled();
			await add.hover();
			await expect( tip ).toContainText( label );
			await add.click();
			await expect( add ).toBeDisabled();
			await expect( sidebar.getByRole( 'link', { name: new RegExp( '^' + label ) } ) ).toBeVisible();
			// The pointer has stayed on Add throughout the save.
			await expect( tip ).toHaveText( await add.getAttribute( 'data-saved' ) );
		}
	} );
} );

test( 'Actions Queue shortcuts reopen the selected tab', async ( { page, fixtureApi } ) => {
	await fixtureApi.withImportExportNetworkFixture( async () => {
		await openShieldRoute( page, { nav: 'scans', nav_sub: 'overview' } );
		const sidebar = page.locator( '#NavSideBar' );
		const add = sidebar.getByRole( 'button', { name: 'Add shortcut' } );
		for ( const label of [ 'Review next', 'Fix now', 'Passing' ] ) {
			const tab = page.getByRole( 'tab', { name: new RegExp( label ) } );
			await tab.click();
			await expect( add ).toHaveAccessibleName( 'Add shortcut to ' + label );
			await add.click();
			await expect( add ).toBeDisabled();
			await openShieldRoute( page );
			await sidebar.getByRole( 'link', { name: new RegExp( '^' + label ) } ).click();
			await expect( tab ).toHaveAttribute( 'aria-selected', 'true' );
			await expect( add ).toBeDisabled();
		}

		// A saved link should also work for someone who prefers the sections layout.
		const setLayout = async ( name ) => {
			const saved = waitForShieldAjaxAction( page, 'set_ui_preference' );
			await page.getByRole( 'group', { name: 'Layout', exact: true } ).getByRole( 'button', { name } ).click();
			await expectShieldAjaxSuccess( await saved );
		};
		await setLayout( 'Sections' );
		try {
			await sidebar.getByRole( 'link', { name: /^Passing/ } ).click();
			await expect( page.locator( '[data-actions-queue-section-key="passing"] [data-actions-queue-section-toggle]' ) )
			.toHaveAttribute( 'aria-expanded', 'true' );
			await expect( add ).toBeDisabled();
		}
		finally {
			await setLayout( 'Tabs' );
		}
	} );
} );

test( 'shortcut choices follow the visible mode tab and survive a new page load', async ( { page, fixtureApi } ) => {
	await fixtureApi.withImportExportNetworkFixture( async () => {
		const sidebar = page.locator( '#NavSideBar' );
		const add = sidebar.getByRole( 'button', { name: 'Add shortcut' } );
		const remove = sidebar.getByRole( 'button', { name: /Remove shortcut/ } );
		for ( const [ nav, mode, role, label ] of [
			[ 'activity', 'Investigate', 'link', 'WP Activity Log' ],
			[ 'zones', 'Configure', 'button', 'Login' ],
			[ 'reports', 'Reports', 'link', 'Security Reports' ],
		] ) {
			await openShieldRoute( page, { nav, nav_sub: 'overview' } );
			const tab = page.getByRole( 'navigation', { name: mode, exact: true } )
			.getByRole( role, { name: label, exact: true } );
			await tab.click();
			await expect( add ).toHaveAccessibleName( 'Add shortcut to ' + label );
			await add.click();
			await expect( remove ).toHaveCount( 1 );
			await expect( add ).toBeDisabled();
			await openShieldRoute( page );
			await sidebar.getByRole( 'link', { name: new RegExp( '^' + label ) } ).click();
			await expect( tab ).toHaveAttribute( 'aria-current', 'page' );
			await expect( add ).toBeDisabled();
			await remove.click();
			await sidebar.getByRole( 'button', { name: 'Yes', exact: true } ).click();
			await expect( add ).toBeEnabled();
		}
	} );
} );
