import { markCurrentTab, showTabPanel } from "../../util/Tabs";

/**
 * Reports' tabs: charts, security reports, reporting settings and data sharing. Every tab
 * is on the page from the start, so each opens in place; the address follows, so a reload or a copied link
 * opens the same tab. The settings open on their first component.
 */
export class ReportsTabs {

	static LANDING = '[data-reports-landing="1"]';

	constructor() {
		shieldEventsHandler_Main.add_Click( `${ReportsTabs.LANDING} [data-reports-tab]`, ( tab ) => {
			this.activate( tab.closest( ReportsTabs.LANDING ), tab.getAttribute( 'data-reports-tab' ) || '' );
		}, true );

		// Once every component is running, since the settings use Configure's.
		const landing = document.querySelector( ReportsTabs.LANDING );
		if ( landing instanceof HTMLElement ) {
			this.setupPrivacy( landing );
			window.setTimeout( () => this.openSettings( landing, String( landing.dataset.reportsCurrentTab || '' ) ) );
		}
	}

	/** @param {HTMLElement} landing */
	setupPrivacy( landing ) {
		const report = landing.querySelector( '.shield-privacy' );
		const search = report?.querySelector( 'input' );
		const provider = report?.querySelector( 'select' );
		const empty = report?.querySelector( '.shield-privacy__empty' );
		if ( !report || !search || !provider || !( empty instanceof HTMLElement ) ) {
			return;
		}

		const sections = Array.from( report.querySelectorAll( 'section' ) );
		report.querySelectorAll( 'section details' ).forEach( row => {
			const highlight = () => {
				if ( row.hasAttribute( 'open' ) ) {
					report.querySelector( 'section details.is-active' )?.classList.remove( 'is-active' );
					row.classList.add( 'is-active' );
				}
				else {
					row.classList.remove( 'is-active' );
				}
			};
			row.addEventListener( 'toggle', highlight );
			row.addEventListener( 'focusin', highlight );
			row.addEventListener( 'click', highlight );
		} );

		const update = () => {
			const query = search.value.trim().toLowerCase();
			let total = 0;
			sections.forEach( section => {
				const more = section.querySelector( 'button.shield-privacy__more' );
				const count = section.querySelector( '.badge' );
				if ( !( more instanceof HTMLButtonElement ) || !count ) {
					return;
				}
				const expanded = more.getAttribute( 'aria-expanded' ) === 'true';
				const limit = Number( section.dataset.limit );
				let matches = 0;
				section.querySelectorAll( 'details' ).forEach( row => {
					const text = row.textContent.toLowerCase();
					const match = ( !provider.value || Array.from( row.querySelectorAll( '.shield-privacy__provider' ) )
						.some( label => label.textContent === provider.value ) )
						&& ( query === 'ip' ? /\bip(v[46])?\b/.test( text ) : text.includes( query ) );
					if ( match ) {
						matches++;
					}
					row.hidden = !match || ( !expanded && !query && !provider.value && matches > limit );
				} );
				section.hidden = matches === 0;
				count.textContent = String( matches );
				total += matches;
				more.hidden = !!query || !!provider.value || matches <= limit;
				more.querySelectorAll( 'span' ).forEach( ( label, i ) => label.hidden = expanded === ( i === 0 ) );
			} );
			empty.hidden = total !== 0;
		};

		report.querySelectorAll( '.shield-privacy__more' ).forEach( button => {
			button.addEventListener( 'click', () => {
				button.setAttribute( 'aria-expanded', String( button.getAttribute( 'aria-expanded' ) !== 'true' ) );
				update();
			} );
		} );
		search.addEventListener( 'input', update );
		provider.addEventListener( 'change', update );
		update();
	}

	/**
	 * @param {Element|null} landing
	 * @param {string} key
	 */
	activate( landing, key ) {
		if ( !( landing instanceof HTMLElement ) || key === '' ) {
			return;
		}
		landing.dataset.reportsCurrentTab = key;
		const link = markCurrentTab( landing, 'data-reports-tab', key );
		if ( link instanceof HTMLAnchorElement && link.href !== window.location.href ) {
			window.history.replaceState( window.history.state, '', link.href );
		}
		showTabPanel( landing, 'data-reports-tabpanel', key );
		this.openSettings( landing, key );
	}

	/**
	 * The settings show as Configure's component list, opening on its first component.
	 * @param {HTMLElement} landing
	 * @param {string} key
	 */
	openSettings( landing, key ) {
		const panel = landing.querySelector( `[data-reports-tabpanel="${key}"][data-configure-embed="1"]` );
		const diagnosis = panel?.querySelector( '[data-configure-diagnosis="1"]' );
		if ( !( panel instanceof HTMLElement ) || !( diagnosis instanceof HTMLElement ) || panel.dataset.reportsSettingsOpened === '1' ) {
			return;
		}
		panel.dataset.reportsSettingsOpened = '1';
		shieldAppMain?.components?.configure_zone_tools?.ensureOnePanelOpen( diagnosis );
	}
}
