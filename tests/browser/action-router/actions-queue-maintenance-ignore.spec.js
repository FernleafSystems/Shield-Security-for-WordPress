const { openShieldRoute, test, expect } = require( './support/shield-test' );
const { ActionsQueuePage } = require( './support/actions-queue-page' );
const { expectNoAxeViolations } = require( './support/accessibility' );

/**
 * Ignoring maintenance items from the Actions Queue landing refreshes the queue in place: the section that
 * was open stays open, and a group of like items can be ignored all at once, in one request. A group whose
 * items are all ignored stays in its lane, faded, with its items behind "N ignored" so they can be restored.
 * A to-do's row also opens it in a drawer, without getting in the way of the row's own buttons. A group of plugins or
 * themes, which all share one explanation, opens it from a small icon in its heading instead of from each row, beside a
 * small icon link to where they're managed.
 */

const section = ( page, key ) => page.locator( `[data-actions-queue-section-key="${key}"]` );

async function openReviewSection( page ) {
	await openShieldRoute( page, { nav: 'scans', nav_sub: 'overview' } );
	await new ActionsQueuePage( page ).showSectionsView();
	const head = section( page, 'review' ).locator( '[data-actions-queue-section-toggle="1"]' );
	if ( await head.getAttribute( 'aria-expanded' ) !== 'true' ) {
		await head.click();
	}
	await expect( head ).toHaveAttribute( 'aria-expanded', 'true' );
	// Review next's boxes start folded; open each to reach its items.
	const toggles = section( page, 'review' ).locator( '[data-actions-queue-box-toggle][aria-expanded="false"]' );
	while ( await toggles.count() > 0 ) {
		await toggles.first().click();
	}
	return head;
}

test( 'ignoring an item refreshes the queue in place and keeps Review next open', async ( { page, fixtureApi } ) => {
	await fixtureApi.withActionsQueueFixture( 'direct_table', async () => {
		const head = await openReviewSection( page );
		const ignores = section( page, 'review' ).locator( '[data-actions-queue-maintenance-kind="ignore"]' );
		const before = await ignores.count();
		test.skip( before === 0, 'This site has no maintenance items to ignore.' );

		const navigations = [];
		page.on( 'framenavigated', ( frame ) => frame === page.mainFrame() && navigations.push( frame.url() ) );

		const ignore = ignores.first();
		await expect( ignore ).toHaveAccessibleName( /\S/ );
		await ignore.click();
		await expect.poll( async () => ignores.count(), { timeout: 20_000 } ).toBe( before - 1 );
		await expect( head ).toHaveAttribute( 'aria-expanded', 'true' );
		// The boxes that were open stay open after the queue refreshes; ignored items stay behind their own button.
		await expect( section( page, 'review' ).locator(
			'[data-actions-queue-box-toggle]:not([data-actions-queue-box-toggle^="ignored:"])[aria-expanded="false"]'
		) ).toHaveCount( 0 );
		expect( navigations ).toEqual( [] );
	} );
} );

test( 'a to-do opens in its drawer from anywhere on its row, and from its name by keyboard', async ( { page, fixtureApi } ) => {
	await fixtureApi.withActionsQueueFixture( 'direct_table', async () => {
		await openReviewSection( page );
		const row = section( page, 'review' ).locator( '.actions-queue-row:has([data-actions-queue-row-drawer])' ).first();
		test.skip( await row.count() === 0, 'This site has no maintenance items.' );
		const drawer = page.locator( '#AptoOffcanvas' );
		// A drawer that found its item lays it out in rows; one that couldn't has none.
		const shownItem = drawer.locator( '.actions-queue-drawer .actions-queue-row--item' ).first();
		// A to-do's row has only what's done to it there and then: where it's put right is linked from its drawer.
		await expect( section( page, 'review' ).locator( '.actions-queue-row.is-actionable a.actions-queue-row__button' ) ).toHaveCount( 0 );

		// Off its name, at its icon, the row still opens it.
		await row.click( { position: { x: 20, y: 20 } } );
		await expect( shownItem ).toBeVisible();
		await drawer.locator( '.btn-close' ).click();
		await expect( drawer ).toBeHidden();

		await row.locator( '.actions-queue-row__open' ).focus();
		await page.keyboard.press( 'Enter' );
		await expect( shownItem ).toBeVisible();
	} );
} );

test( 'a group of plugins or themes opens its drawer from its heading, and none of its rows does', async ( { page, fixtureApi } ) => {
	// The fixture leaves a plugin installed and inactive, so the group is always there.
	await fixtureApi.withActionsQueueFixture( 'inactive_plugins', async () => {
		await openReviewSection( page );
		const group = section( page, 'review' ).locator( '[data-actions-queue-group-key="wp_plugins_inactive"]' );
		const info = group.locator( '.actions-queue-row-group__info' );
		await expect( info ).toHaveCount( 1 );
		await expect( group.locator( '.actions-queue-row--item' ).first() ).toBeVisible();
		await expect( group.locator( '.actions-queue-row [data-actions-queue-row-drawer]' ) ).toHaveCount( 0 );
		await expect( info ).toHaveAccessibleName( /\S/ );

		// The heading's icons are named, and each says what it is in a tooltip, on hover or keyboard focus, that
		// Escape dismisses.
		const manage = group.locator( '.actions-queue-row-group__manage' );
		await expect( manage ).toHaveCount( 1 );
		await expect( manage ).toHaveAccessibleName( /\S/ );
		await info.hover();
		await expect( page.locator( '.tooltip.show' ) ).toBeVisible();
		await page.keyboard.press( 'Escape' );
		await expect( page.locator( '.tooltip.show' ) ).toHaveCount( 0 );
		await manage.focus();
		await expect( page.locator( '.tooltip.show' ) ).toBeVisible();
		await expectNoAxeViolations( page, '[data-actions-queue-section-key="review"] [data-actions-queue-group-key="wp_plugins_inactive"]' );

		await info.click();
		const drawer = page.locator( '#AptoOffcanvas' );
		await expect( drawer.locator( '.actions-queue-drawer' ) ).toBeVisible();
		await drawer.locator( '.btn-close' ).click();
		await expect( drawer ).toBeHidden();
		await expect( info ).toBeFocused();
	} );
} );

test( 'a group folds and opens from anywhere on its heading except its own buttons', async ( { page, fixtureApi } ) => {
	await fixtureApi.withActionsQueueFixture( 'inactive_plugins', async () => {
		await openReviewSection( page );
		const group = section( page, 'review' ).locator( '[data-actions-queue-group-key="wp_plugins_inactive"]' );
		const head = group.locator( '.actions-queue-row-group__head' );
		const toggle = head.locator( '[data-actions-queue-box-toggle]' );
		await expect( toggle ).toHaveAttribute( 'aria-expanded', 'true' );

		// Well away from the name: in the space past the chevron, which follows the heading's icons.
		const headBox = await head.boundingBox();
		const chevronBox = await head.locator( '.actions-queue-box-toggle__chevron' ).boundingBox();
		const clear = { x: chevronBox.x + chevronBox.width + 16 - headBox.x, y: headBox.height / 2 };
		await head.click( { position: clear } );
		await expect( toggle ).toHaveAttribute( 'aria-expanded', 'false' );
		await expect( group.locator( '.actions-queue-row--item' ).first() ).toBeHidden();
		await head.click( { position: clear } );
		await expect( toggle ).toHaveAttribute( 'aria-expanded', 'true' );

		// The heading's own buttons only do what they do.
		await head.locator( '.actions-queue-row-group__info' ).click();
		await expect( page.locator( '#AptoOffcanvas .actions-queue-drawer' ) ).toBeVisible();
		await expect( toggle ).toHaveAttribute( 'aria-expanded', 'true' );
	} );
} );

test( 'a group of like items can be ignored all at once', async ( { page, fixtureApi } ) => {
	await fixtureApi.withActionsQueueFixture( 'direct_table', async () => {
		await openReviewSection( page );
		const ignoreAll = section( page, 'review' ).locator( '[data-actions-queue-maintenance-all="ignore"]' ).first();
		test.skip( await ignoreAll.count() === 0, 'This site has no group of like maintenance items.' );

		const group = ignoreAll.locator( 'xpath=ancestor::*[@data-actions-queue-group-key][1]' );
		const groupKey = await group.getAttribute( 'data-actions-queue-group-key' );
		const itemCount = await group.locator( '[data-actions-queue-maintenance-kind="ignore"]' ).count();
		const ignoreRequests = [];
		page.on( 'request', ( request ) => {
			if ( request.method() === 'POST' && request.url().includes( '/admin-ajax.php' )
				&& new URLSearchParams( request.postData() || '' ).get( 'ex' ) === 'maintenance_item_ignore' ) {
				ignoreRequests.push( request );
			}
		} );

		await ignoreAll.click();
		const ignoredGroup = page.locator( `[data-actions-queue-section-key="review"] .is-all-ignored[data-actions-queue-group-key="${groupKey}"]` );
		await expect( ignoredGroup ).toHaveCount( 1, { timeout: 30_000 } );
		expect( ignoreRequests ).toHaveLength( 1 );

		// Its items wait behind "N ignored", each with its way back.
		const showIgnored = ignoredGroup.locator( '[data-actions-queue-box-toggle^="ignored:"]' );
		await expect( showIgnored ).toContainText( String( itemCount ) );
		// The whole heading opens them, even clicked well away from the count.
		await ignoredGroup.locator( '.actions-queue-row-group__label' ).click();
		await expect( showIgnored ).toHaveAttribute( 'aria-expanded', 'true' );
		await expect( ignoredGroup.locator( '[data-actions-queue-maintenance-kind="unignore"]' ) ).toHaveCount( itemCount );

		// With them all ignored, they can all be brought back together, in one request.
		const unignoreRequests = [];
		page.on( 'request', ( request ) => {
			if ( request.method() === 'POST' && request.url().includes( '/admin-ajax.php' )
				&& new URLSearchParams( request.postData() || '' ).get( 'ex' ) === 'maintenance_item_unignore' ) {
				unignoreRequests.push( request );
			}
		} );
		await ignoredGroup.locator( '[data-actions-queue-maintenance-all="unignore"]' ).click();
		const restoredGroup = page.locator( `[data-actions-queue-section-key="review"] [data-actions-queue-group-key="${groupKey}"]:not(.is-all-ignored)` );
		await expect( restoredGroup ).toHaveCount( 1, { timeout: 30_000 } );
		expect( unignoreRequests ).toHaveLength( 1 );
		await expect( restoredGroup.locator( '[data-actions-queue-maintenance-kind="ignore"]' ) ).toHaveCount( itemCount );
	} );
} );
