const { openShieldRoute, test, expect } = require( './support/shield-test' );
const { ActionsQueuePage } = require( './support/actions-queue-page' );

/**
 * Abandoned plugins are listed in the Actions Queue itself. Ignoring one takes it out of the count but leaves it
 * a click away, faded, behind "1 ignored" in the group's heading, from where it can be restored.
 */

const section = ( page, key ) => page.locator( `[data-actions-queue-section-key="${key}"]` );
const abandonedGroup = ( page ) => page.locator( '[data-actions-queue-group-key="abandoned"]' );
const ignoredToggle = ( page ) => abandonedGroup( page ).locator( '[data-actions-queue-box-toggle="ignored:abandoned"]' );
const ignoreButtons = ( page ) => abandonedGroup( page ).locator( '[data-actions-queue-maintenance-kind="ignore"]' );
const restoreButtons = ( page ) => abandonedGroup( page ).locator( '[data-actions-queue-maintenance-kind="unignore"]' );

async function openQueue( page ) {
	await openShieldRoute( page, { nav: 'scans', nav_sub: 'overview' } );
	await new ActionsQueuePage( page ).showSectionsView();
}

async function openSection( page, key ) {
	const head = section( page, key ).locator( '[data-actions-queue-section-toggle="1"]' );
	if ( await head.getAttribute( 'aria-expanded' ) !== 'true' ) {
		await head.click();
	}
	await expect( head ).toHaveAttribute( 'aria-expanded', 'true' );
}

test( 'an abandoned plugin can be ignored in place, seen faded, and restored', async ( { page, fixtureApi } ) => {
	await fixtureApi.withActionsQueueFixture( 'abandoned_plugins', async () => {
		await openQueue( page );
		await openSection( page, 'critical' );

		await expect( ignoreButtons( page ) ).toHaveCount( 2 );
		await expect( abandonedGroup( page ).locator( '[data-actions-queue-maintenance-all="ignore"]' ) ).toBeVisible();
		await expect( ignoredToggle( page ) ).toHaveCount( 0 );

		const navigations = [];
		page.on( 'framenavigated', ( frame ) => frame === page.mainFrame() && navigations.push( frame.url() ) );

		await ignoreButtons( page ).first().click();
		await expect( ignoreButtons( page ) ).toHaveCount( 1, { timeout: 20_000 } );
		await expect( ignoredToggle( page ) ).toHaveText( /\b1\b/ );
		await expect( ignoredToggle( page ) ).toHaveAttribute( 'aria-expanded', 'false' );
		await expect( restoreButtons( page ) ).toBeHidden();

		await ignoredToggle( page ).click();
		await expect( ignoredToggle( page ) ).toHaveAttribute( 'aria-expanded', 'true' );
		const ignoredRow = abandonedGroup( page ).locator( '.actions-queue-row.is-ignored' );
		await expect( ignoredRow ).toBeVisible();
		await expect( ignoredRow ).toHaveCSS( 'opacity', '0.45' );

		await restoreButtons( page ).click();
		await expect( ignoreButtons( page ) ).toHaveCount( 2, { timeout: 20_000 } );
		await expect( ignoredToggle( page ) ).toHaveCount( 0 );
		expect( navigations ).toEqual( [] );
	} );
} );

test( 'with every abandoned plugin ignored, the group stays in its lane, never passing, and they can still be restored', async ( { page, fixtureApi } ) => {
	await fixtureApi.withActionsQueueFixture( 'abandoned_plugins', async () => {
		await openQueue( page );
		await openSection( page, 'critical' );

		const queueItem = page.locator( '#NavSideBar a[data-mode="actions"]' );
		const queueIcon = queueItem.locator( '.mode-icon > i' );
		await expect( queueItem ).toHaveAttribute( 'data-queue-status', 'critical' );
		const alertIcon = await queueIcon.getAttribute( 'class' );
		const queueChip = page.locator( '[data-operator-step-tabs-list="1"] .operator-step-tabs__tab.is-active' );
		await expect( queueChip ).toHaveAttribute( 'data-color-key', 'critical' );
		// The counts beside the plugin's name in the admin bar are the sidebar's, and they change together.
		const adminBarCritical = page.locator( '#wpadminbar [data-shield-attention-counters="1"] .shield-counter--issue' );
		await expect( adminBarCritical ).toHaveCount( 1 );

		await abandonedGroup( page ).locator( '[data-actions-queue-maintenance-all="ignore"]' ).click();
		// Ignored isn't passing: the group stays where it was, with nothing left to do in it.
		const allIgnoredGroup = section( page, 'critical' ).locator( '.is-all-ignored[data-actions-queue-group-key="abandoned"]' );
		await expect( allIgnoredGroup ).toHaveCount( 1, { timeout: 30_000 } );
		await expect( section( page, 'passing' ).locator( '[data-actions-queue-group-key="abandoned"]' ) ).toHaveCount( 0 );

		// With nothing critical left, the sidebar's queue item and the queue's breadcrumb stop being drawn as an
		// alert, on the same page.
		await expect( queueItem ).not.toHaveAttribute( 'data-queue-status', 'critical' );
		await expect( queueIcon ).not.toHaveClass( alertIcon );
		await expect( queueChip ).not.toHaveAttribute( 'data-color-key', 'critical' );
		await expect( queueItem.locator( '.mode-badge.status-critical' ) ).toHaveCount( 0 );
		await expect( adminBarCritical ).toHaveCount( 0 );

		// Ignored results count for nothing, in the sidebar or the admin bar. A fresh page also has to refresh in
		// place once it restores one, without an earlier action in the same page having prepared the queue.
		await openQueue( page );
		await expect( page.locator( '.mode-badge.status-critical' ) ).toHaveCount( 0 );
		await expect( page.locator( '#wpadminbar .shield-counter--issue' ) ).toHaveCount( 0 );

		await expect( allIgnoredGroup ).toHaveCount( 1 );
		await expect( section( page, 'passing' ).locator( '[data-actions-queue-group-key="abandoned"]' ) ).toHaveCount( 0 );
		await openSection( page, 'critical' );
		await expect( ignoredToggle( page ) ).toHaveText( /\b2\b/ );
		await expect( ignoreButtons( page ) ).toHaveCount( 0 );

		await ignoredToggle( page ).click();
		await expect( abandonedGroup( page ).locator( '.actions-queue-row.is-ignored' ) ).toHaveCount( 2 );

		// One restored, and the group has something to do again.
		await restoreButtons( page ).first().click();
		await expect( allIgnoredGroup ).toHaveCount( 0, { timeout: 20_000 } );
		await expect( ignoreButtons( page ) ).toHaveCount( 1 );
		await expect( queueItem ).toHaveAttribute( 'data-queue-status', 'critical' );
		await expect( adminBarCritical ).toHaveCount( 1 );
	} );
} );

/**
 * The dashboard's "N ignored" links to the queue with aq_focus=ignored, which opens the ignored items rather than
 * leaving them folded away behind the first tab.
 */
test( 'a link to what is ignored opens the ignored items', async ( { page, fixtureApi } ) => {
	await fixtureApi.withActionsQueueFixture( 'abandoned_plugins', async () => {
		await openQueue( page );
		await openSection( page, 'critical' );
		await abandonedGroup( page ).locator( '[data-actions-queue-maintenance-all="ignore"]' ).click();
		await expect( ignoreButtons( page ) ).toHaveCount( 0, { timeout: 30_000 } );

		await openShieldRoute( page, { nav: 'scans', nav_sub: 'overview', aq_focus: 'ignored' } );
		await expect( abandonedGroup( page ) ).toHaveClass( /is-linked/ );
		const ignoredRows = abandonedGroup( page ).locator( '.actions-queue-row.is-ignored' );
		await expect( ignoredRows ).toHaveCount( 2 );
		await expect( ignoredRows.first() ).toBeVisible();
	} );
} );
