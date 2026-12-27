import { AjaxService } from '../services/AjaxService';

export class InvestigateUserTimeline {

	static initializeWithin( panel ) {
		const root = panel.querySelector( '[data-user-timeline]' );
		if ( !root ) {
			return;
		}
		const timeline = new InvestigateUserTimeline( root );
		if ( root.closest( '.tab-pane' ).classList.contains( 'active' ) ) {
			timeline.load();
		}
		else {
			panel.querySelector( '#tab-navlink-user-timeline' ).addEventListener(
				'shown.bs.tab', () => timeline.load(), { once: true }
			);
		}
	}

	constructor( root ) {
		this.root = root;
		this.action = JSON.parse( root.dataset.userTimeline );
		root.removeAttribute( 'data-user-timeline' );
		this.days = root.querySelector( '.user-timeline__days' );
		this.order = root.querySelector( 'select' );
		this.more = root.querySelector( '.user-timeline__more' );
		this.warning = root.querySelector( '[role="alert"]' );
		this.loading = root.querySelector( '.user-timeline__loading' );
		this.failed = root.querySelector( '.user-timeline__failed' );
		this.empty = root.querySelector( '.user-timeline__empty' );
		this.filter = root.querySelector( '[aria-pressed="true"]' );
		for ( const button of root.querySelectorAll( '.user-timeline__filters button' ) ) {
			button.addEventListener( 'click', () => {
				if ( button !== this.filter ) {
					this.filter.setAttribute( 'aria-pressed', 'false' );
					this.filter = button;
					this.filter.setAttribute( 'aria-pressed', 'true' );
					this.load();
				}
			} );
		}
		this.order.addEventListener( 'change', () => this.load() );
		this.more.addEventListener( 'click', () => {
			if ( this.loading.hidden ) {
				this.load( this.cursor );
			}
		} );
	}

	async load( cursor = null ) {
		if ( !cursor ) {
			this.days.replaceChildren();
			this.warning.hidden = true;
			this.cursor = null;
			this.lastDay = '';
		}
		this.empty.hidden = true;
		this.failed.hidden = true;
		this.loading.hidden = false;
		this.more.setAttribute( 'aria-disabled', 'true' );
		const request = new AjaxService().bg( {
			...this.action,
			group: this.filter.value,
			order_dir: this.order.value,
			...cursor,
		} );
		this.pending = request;
		const response = await request;
		if ( !this.root.isConnected || this.pending !== request ) {
			return;
		}

		this.loading.hidden = true;
		this.more.removeAttribute( 'aria-disabled' );
		const page = response?.data;
		const ok = response?.success && Array.isArray( page?.entries );
		this.more.firstElementChild.hidden = !ok;
		this.more.lastElementChild.hidden = ok;
		if ( !ok ) {
			this.failed.hidden = false;
			this.more.hidden = false;
			return;
		}

		if ( page.legacy_available === false ) {
			this.warning.hidden = false;
		}
		const firstNewRow = this.appendEntries( page.entries );
		const last = page.entries.at( -1 );
		this.cursor = page.has_more && last ? { cursor_time: last.updated_at, cursor_id: last.id } : null;
		this.empty.hidden = !this.warning.hidden || this.days.childElementCount > 0;
		if ( !this.more.hidden && document.activeElement === this.more ) {
			( firstNewRow || this.days.querySelector( 'details:last-child summary' ) || this.order ).focus();
		}
		this.more.hidden = !this.cursor;
	}

	appendEntries( entries ) {
		let firstNewRow = null;
		const template = this.root.querySelector( 'template' );
		for ( const entry of entries ) {
			if ( this.lastDay !== entry.day ) {
				const heading = document.createElement( 'h3' );
				heading.textContent = entry.day;
				this.days.append( heading );
				this.lastDay = entry.day;
			}
			const row = template.content.firstElementChild.cloneNode( true );
			const time = row.querySelector( 'time' );
			time.textContent = entry.time;
			time.dateTime = new Date( entry.updated_at * 1000 ).toISOString();
			row.querySelector( '.user-timeline__action' ).textContent = entry.action;
			row.querySelector( '.user-timeline__context' ).textContent = entry.context ? ' · ' + entry.context : '';
			row.querySelector( '.user-timeline__actor' ).textContent = entry.actor;
			row.querySelector( '.user-timeline__affected' ).textContent = entry.affected;
			const ip = row.querySelector( '.user-timeline__ip' );
			if ( entry.ip && entry.ip_href ) {
				ip.querySelector( 'a' ).href = entry.ip_href;
				ip.querySelector( 'span' ).textContent = entry.ip;
			}
			else {
				ip.hidden = true;
			}
			const request = row.querySelector( '.user-timeline__request' );
			request.hidden = !entry.rid;
			request.querySelector( 'span' ).textContent = entry.rid;
			this.days.append( row );
			firstNewRow ||= row.querySelector( 'summary' );
		}
		return firstNewRow;
	}
}
