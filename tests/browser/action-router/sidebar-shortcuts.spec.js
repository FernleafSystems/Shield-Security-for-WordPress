const { test, expect, openShieldRoute } = require( './support/shield-test' );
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
		await expect( add ).toHaveCount( 0 );

		await network.click();
		await expect( add ).toHaveAccessibleName( 'Add shortcut to Network Sync' );
		await fileLink.click();
		await expect( file ).toHaveAttribute( 'aria-selected', 'true' );

		await openShieldRoute( page, { nav: 'reports', nav_sub: 'overview' } );
		await expect( fileLink ).toHaveCount( 1 );
		await fileLink.click();
		await expect( file ).toHaveAttribute( 'aria-selected', 'true' );
		await expect( add ).toHaveCount( 0 );
		await remove.first().click();
		await expect( sidebar.getByRole( 'group', { name: /Remove this shortcut.*Import\/Export File/ } ) ).toBeVisible();
		await sidebar.getByRole( 'button', { name: 'Cancel' } ).click();
		await expect( remove ).toHaveCount( 2 );
		for ( const remaining of [ 1, 0 ] ) {
			await remove.first().click();
			await sidebar.getByRole( 'button', { name: 'Remove', exact: true } ).click();
			await expect( remove ).toHaveCount( remaining );
		}
		await page.reload();
		await expect( add ).toBeVisible();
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
		await expect( sidebar.getByRole( 'button', { name: /Add shortcut/ } ) ).toHaveCount( 0 );
	}, [ 'connected-master', 'managed-shortcuts' ] );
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
			await expect( add ).toHaveCount( 0 );
			await openShieldRoute( page );
			await sidebar.getByRole( 'link', { name: new RegExp( '^' + label ) } ).click();
			await expect( tab ).toHaveAttribute( 'aria-current', 'page' );
			await expect( add ).toHaveCount( 0 );
			await remove.click();
			await sidebar.getByRole( 'button', { name: 'Remove', exact: true } ).click();
			await expect( add ).toBeVisible();
		}
	} );
} );
