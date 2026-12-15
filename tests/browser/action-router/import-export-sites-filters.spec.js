const { test, expect, openShieldRoute } = require( './support/shield-test' );
const { expectNoAxeViolations } = require( './support/accessibility' );

// Shield wraps its AJAX reply in markers; the JSON sits between them.
const [ OPEN, CLOSE ] = [ '##APTO_OPEN##', '##APTO_CLOSE##' ];

function isSitesTableRequest( request ) {
	return request.method() === 'POST'
		   && decodeURIComponent( request.postData() || '' ).includes( 'importexport_sites_table_action' );
}

function selectsSyncState( request ) {
	return /searchPanes[^&]*sync_state/.test( decodeURIComponent( request.postData() || '' ) );
}

function findTableData( node ) {
	if ( node === null || typeof node !== 'object' ) {
		return null;
	}
	if ( node.datatable_data ) {
		return node.datatable_data;
	}
	for ( const value of Object.values( node ) ) {
		const found = findTableData( value );
		if ( found !== null ) {
			return found;
		}
	}
	return null;
}

/**
 * Fetches a table load's real reply and hands back a way to answer the page with it, changed as the test needs.
 */
async function fetchTableReply( route ) {
	const response = await route.fetch();
	const text = await response.text();
	const json = JSON.parse( text.slice( text.indexOf( OPEN ) + OPEN.length, text.lastIndexOf( CLOSE ) ) );
	return {
		table: findTableData( json ),
		fulfill: () => route.fulfill( { response, body: OPEN + JSON.stringify( json ) + CLOSE } ),
	};
}

async function openClientSites( page ) {
	await openShieldRoute( page, { nav: 'tools', nav_sub: 'importexport' } );
	await page.locator( '[data-import-export-task="clients"]' ).click();

	const clients = page.locator( '[data-import-export-pane="clients"]' );
	const siteRows = clients.locator( '#ShieldTable-ImportExportSites > tbody > tr:has(td.url)' );
	await expect( siteRows ).toHaveCount( 1, { timeout: 20_000 } );
	return {
		clients,
		siteRows,
		tabs: clients.locator( '[data-import-export-sync-state]' ),
		queueFilter: clients.locator( '[data-import-export-queue-filter]' ),
	};
}

test( 'managed client sites are filtered by sync state from the statuses sites have', async ( { page, fixtureApi } ) => {
	await fixtureApi.withImportExportNetworkFixture( async () => {
		const { clients, siteRows, tabs, queueFilter } = await openClientSites( page );

		// One button selects the rows on show, which the actions on selected sites then apply to, and deselects them again.
		const selectAll = clients.locator( 'button.select-all' );
		await expect( clients.locator( 'button.queue-sync' ) ).toBeDisabled();
		const selectLabel = ( await selectAll.innerText() ).trim();
		await selectAll.click();
		await expect( siteRows.first() ).toHaveClass( /selected/ );
		await expect( clients.locator( 'button.bulk-remove' ) ).toBeEnabled();
		await expect( clients.locator( 'button.retry-invitation' ) ).toBeDisabled();
		await expect( clients.locator( 'button.queue-sync' ) ).toBeEnabled( { enabled: await siteRows.locator( '[data-import-export-site-action="queue_sync"]' ).count() > 0 } );
		await expect( selectAll ).not.toHaveText( selectLabel );
		await selectAll.click();
		await expect( siteRows.first() ).not.toHaveClass( /selected/ );
		await expect( clients.locator( 'button.queue-sync' ) ).toBeDisabled();
		await expect( selectAll ).toHaveText( selectLabel );

		// One site: a tab for every site and a tab for the one state it's in, each counting that site.
		await expect( tabs ).toHaveCount( 2 );
		await expect( tabs.locator( '.import-export-sites-states__count' ) ).toHaveText( [ '1', '1' ] );
		await expect( tabs.first() ).toHaveAttribute( 'aria-pressed', 'true' );
		// With one queue status across every site, there's no queue filter to offer.
		await expect( queueFilter ).toBeHidden();

		const filteredLoad = page.waitForResponse( ( response ) => isSitesTableRequest( response.request() )
			&& selectsSyncState( response.request() ) );
		await tabs.nth( 1 ).click();
		await filteredLoad;
		await expect( tabs.nth( 1 ) ).toHaveAttribute( 'aria-pressed', 'true' );
		await expect( tabs.first() ).toHaveAttribute( 'aria-pressed', 'false' );
		await expect( siteRows ).toHaveCount( 1 );

		// Every load brings its own statuses, counts and total, and the filters are redrawn from them.
		await page.route( '**/admin-ajax.php', async ( route ) => {
			if ( !isSitesTableRequest( route.request() ) ) {
				return route.continue();
			}
			const reply = await fetchTableReply( route );
			reply.table.searchPanes.total = 9;
			reply.table.searchPanes.total_label = 'nine sentinel sites';
			reply.table.searchPanes.options.sync_state.push( {
				label: 'Later state sentinel',
				value: 'problem',
				count: 4,
				count_label: 'four sentinel sites',
			} );
			reply.table.searchPanes.options.queue_status_key.push( { label: 'Later queue sentinel', value: 'processing', count: 4 } );
			return reply.fulfill();
		} );
		await clients.locator( 'button.table-refresh' ).click();
		await expect( tabs ).toHaveCount( 3 );
		await expect( tabs.locator( '.import-export-sites-states__count' ) ).toHaveText( [ '9', '1', '4' ] );
		// A screen reader is given each number in words, in place of the bare number.
		await expect( tabs.first() ).toHaveAccessibleName( /\S nine sentinel sites$/ );
		await expect( tabs.nth( 2 ) ).toHaveAccessibleName( 'Later state sentinel four sentinel sites' );
		await expect( tabs.nth( 1 ) ).toHaveAttribute( 'aria-pressed', 'true' );
		await expect( queueFilter ).toBeVisible();
		await expect( queueFilter.locator( 'option' ) ).toHaveCount( 3 );
		await expectNoAxeViolations( page, '[data-import-export-pane="clients"]' );
		await page.unrouteAll( { behavior: 'ignoreErrors' } );
	}, [ 'profile-client' ] );
} );

test( 'managed client sites show the newest load when an older one answers last', async ( { page, fixtureApi } ) => {
	await fixtureApi.withImportExportNetworkFixture( async () => {
		const { clients, siteRows, tabs } = await openClientSites( page );

		// The reload's reply is held back, and would empty the table if it were shown.
		let releaseReload;
		const reloadHeld = new Promise( ( resolve ) => {
			releaseReload = resolve;
		} );
		let reloadAnswered;
		const reloadReplied = new Promise( ( resolve ) => {
			reloadAnswered = resolve;
		} );
		await page.route( '**/admin-ajax.php', async ( route ) => {
			if ( !isSitesTableRequest( route.request() ) || selectsSyncState( route.request() ) ) {
				return route.continue();
			}
			const reply = await fetchTableReply( route );
			reply.table.data = [];
			reply.table.recordsFiltered = 0;
			await reloadHeld;
			await reply.fulfill();
			reloadAnswered();
		} );
		const reloadSent = page.waitForRequest( ( request ) => isSitesTableRequest( request ) && !selectsSyncState( request ) );
		await clients.locator( 'button.table-refresh' ).click();
		await reloadSent;

		// A filter chosen by keyboard while that reload is under way starts a newer load, which answers first.
		const filteredLoad = page.waitForResponse( ( response ) => isSitesTableRequest( response.request() )
			&& selectsSyncState( response.request() ) );
		await tabs.nth( 1 ).focus();
		await page.keyboard.press( 'Enter' );
		await filteredLoad;
		await expect( tabs.nth( 1 ) ).toHaveAttribute( 'aria-pressed', 'true' );
		await expect( siteRows ).toHaveCount( 1 );
		// Choosing a filter redraws the tabs; the keyboard stays on the one chosen.
		await expect( tabs.nth( 1 ) ).toBeFocused();

		releaseReload();
		await reloadReplied;
		// Time for the page to have handled the older reply, had it been going to.
		await page.evaluate( () => new Promise( ( resolve ) => window.requestAnimationFrame( () => window.requestAnimationFrame( resolve ) ) ) );
		await expect( siteRows ).toHaveCount( 1 );
		await expect( tabs.nth( 1 ) ).toHaveAttribute( 'aria-pressed', 'true' );
		await page.unrouteAll( { behavior: 'ignoreErrors' } );
	}, [ 'profile-client' ] );
} );
