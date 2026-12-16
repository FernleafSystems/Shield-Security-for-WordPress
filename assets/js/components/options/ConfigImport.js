import { AjaxService } from "../services/AjaxService";
import { BaseComponent } from "../BaseComponent";
import { Forms } from "../../util/Forms";
import { ObjectOps } from "../../util/ObjectOps";
import { OffCanvasService } from "../ui/OffCanvasService";
import { OptionsFormSubmit } from "./OptionsFormSubmit";

export class ConfigImport extends BaseComponent {

	init() {
		shieldEventsHandler_Main.add_Submit( 'form#ImportSiteForm', ( form ) => {
			if ( form.querySelector( '[data-import-review]' ).hidden ) {
				this.showReview( form, true );
				return;
			}
			this.submitImport( form, this._base_data.ajax.import_from_site, Forms.Serialize( form ) );
		} );
		shieldEventsHandler_Main.add_Click( '[data-import-back]', ( button ) => {
			this.showReview( button.closest( 'form' ), false );
		} );
		shieldEventsHandler_Main.add_Submit( '#ImportExportNetworkInviteAcceptForm, #ImportExportNetworkInviteRejectForm', ( form ) => {
			const action = form.id === 'ImportExportNetworkInviteAcceptForm'
				? this._base_data.ajax.network_invite_accept : this._base_data.ajax.network_invite_reject;
			this.submitImport( form.closest( '[data-import-export-network-invite-review]' ), action, Forms.Serialize( form ) );
		} );
		shieldEventsHandler_Main.add_Click( '[data-import-export-task]', ( targetEl ) => {
			this.selectNetworkTask( targetEl );
		} );
		shieldEventsHandler_Main.add_Click( '[data-import-export-copy-key]', ( button ) => {
			this.copyMasterKey( button );
		} );
		shieldEventsHandler_Main.add_Change( '#ImportExportSitesSendInvites', ( checkbox ) => {
			checkbox.form.querySelector( '[data-invite]' ).hidden = !checkbox.checked;
			checkbox.form.querySelector( '[data-add]' ).hidden = checkbox.checked;
		} );
		shieldEventsHandler_Main.add_Change( '[data-import-export-auth-choice]', ( targetEl ) => {
			this.syncConnectionFormState( targetEl );
		} );
		shieldEventsHandler_Main.add_Change( '[data-import-export-sync-toggle]', ( targetEl ) => {
			this.setSyncEnabled( targetEl );
		} );
		shieldEventsHandler_Main.add_Click( '[data-import-export-disconnect]', ( targetEl ) => {
			this.disconnectMasterSite( targetEl );
		} );
		shieldEventsHandler_Main.add_Click( '[data-import-export-sync-now]', ( targetEl ) => {
			this.syncNowFromConnectedMaster( targetEl );
		} );
		shieldEventsHandler_Main.add_Click( '[data-import-export-add-clients]', ( targetEl ) => {
			this.openAddClientSites( targetEl );
		} );
		shieldEventsHandler_Main.add_Click( '[data-sync-profile]', button => this.openProfile( button ) );
		shieldEventsHandler_Main.add_Click( '[data-sync-exclusions]', button => {
			OffCanvasService.RenderCanvas( this._base_data.ajax.render_sync_exclusions, { launcher: button } );
		} );
		shieldEventsHandler_Main.add_Click( '[data-import-export-profile-copy-from-master]', ( targetEl ) => {
			this.copyProfileFromMaster( targetEl );
		} );
		shieldEventsHandler_Main.add_Submit(
			'#ImportExportSitesAuthoriseUrlsForm',
			( targetEl ) => this.submitAuthoriseUrlsForm( targetEl )
		);

		const profile = document.querySelector( '[data-open-profile]' );
		const canvas = document.getElementById( 'AptoOffcanvas' );
		canvas?.addEventListener( 'hide.bs.offcanvas', event => this.leaveEditor( event ), true );
		canvas?.addEventListener( 'click', event => {
			if ( event.target.closest( '.offcanvas-back' ) ) {
				this.leaveEditor( event );
			}
		}, true );
		if ( profile ) {
			this.openProfile( profile );
			const url = new URL( window.location.href );
			url.searchParams.delete( 'sync_profile' );
			window.history.replaceState( window.history.state, '', url );
		}
		document.querySelectorAll( 'form#ImportSiteForm' ).forEach( ( form ) => this.syncConnectionFormState( form ) );
	}

	showReview( form, reviewing ) {
		const setup = form.querySelector( '[data-import-setup]' );
		const review = form.querySelector( '[data-import-review]' );
		setup.hidden = reviewing;
		review.hidden = !reviewing;
		review.disabled = !reviewing;
		if ( reviewing ) {
			const mode = form.querySelector( '[data-import-export-link-choice]:checked' );
			const address = review.querySelector( 'legend' );
			address.textContent = form.elements.MasterSiteUrl.value;
			review.querySelector( '[data-import-summary]' ).textContent = mode.dataset.summary;
			review.querySelector( '[data-import-export-primary-action] span' ).textContent = mode.dataset.actionLabel;
			address.focus();
		}
		else {
			form.elements.trust.checked = false;
			form.elements.confirm.checked = false;
			review.querySelector( '[data-import-result]' ).textContent = '';
			form.elements.MasterSiteUrl.focus();
		}
	}

	async submitImport( container, action, params ) {
		if ( container.getAttribute( 'aria-busy' ) === 'true' ) {
			return;
		}
		const status = container.querySelector( '[data-import-result]' );
		const buttons = container.querySelectorAll( 'button' );
		container.setAttribute( 'aria-busy', 'true' );
		buttons.forEach( button => button.disabled = true );
		const response = await ( new AjaxService() ).send(
			ObjectOps.Merge( action, { form_params: params } ), false, true
		);
		status.textContent = response?.data?.message || status.dataset.error;
		container.removeAttribute( 'aria-busy' );
		if ( !response?.data?.page_reload ) {
			buttons.forEach( button => button.disabled = false );
		}
	}

	selectNetworkTask( targetEl ) {
		const button = targetEl instanceof Element ? targetEl.closest( '[data-import-export-task]' ) : null;
		if ( !( button instanceof HTMLButtonElement ) ) {
			return;
		}

		const key = button.dataset.importExportTask;
		const workbench = button.closest( '[data-import-export-workbench]' );
		if ( !( workbench instanceof HTMLElement ) || typeof key !== 'string' || key.length < 1 ) {
			return;
		}

		workbench.querySelector( '.import-export-detail' ).hidden = false;
		workbench.querySelectorAll( '[data-import-export-task]' ).forEach( ( taskButton ) => {
			const isActive = taskButton === button;
			taskButton.classList.toggle( 'active', isActive );
			taskButton.setAttribute( 'aria-expanded', isActive ? 'true' : 'false' );
		} );

		workbench.querySelectorAll( '[data-import-export-pane]' ).forEach( ( pane ) => {
			if ( !( pane instanceof HTMLElement ) ) {
				return;
			}
			const isActive = pane.dataset.importExportPane === key;
			pane.hidden = !isActive;
			if ( isActive ) {
				pane.querySelector( '[data-import-review]:not([hidden]) legend, [data-import-setup]:not([hidden]) #MasterSiteUrl' )?.focus();
			}
		} );
	}

	syncConnectionFormState( targetEl ) {
		const form = targetEl instanceof Element ? targetEl.closest( 'form#ImportSiteForm' ) : null;
		if ( !( form instanceof HTMLFormElement ) ) {
			return;
		}

		const keyOption = form.querySelector( '[data-import-export-auth-choice="key"]' );
		const secretField = form.querySelector( '[data-import-export-secret-field]' );
		const secretInput = form.querySelector( '#MasterSiteSecretKey' );
		const useSecretKey = keyOption instanceof HTMLInputElement && keyOption.checked;

		if ( secretField instanceof HTMLElement ) {
			secretField.classList.toggle( 'd-none', !useSecretKey );
		}
		if ( secretInput instanceof HTMLInputElement ) {
			secretInput.disabled = !useSecretKey;
			if ( !useSecretKey ) {
				secretInput.value = '';
			}
		}
	}

	setSyncEnabled( targetEl ) {
		const toggle = targetEl instanceof Element ? targetEl.closest( '[data-import-export-sync-toggle]' ) : null;
		if ( !( toggle instanceof HTMLInputElement ) ) {
			return;
		}

		toggle.disabled = true;
		( new AjaxService() )
		.send( ObjectOps.Merge(
			this._base_data.ajax.set_enabled,
			{ enabled: toggle.checked ? 'Y' : 'N' }
		) )
		.finally( () => {
			toggle.disabled = false;
		} );
	}

	async disconnectMasterSite( targetEl ) {
		const button = targetEl.closest( '[data-import-export-disconnect]' );
		if ( button instanceof HTMLButtonElement && button.dataset.confirmMessage && await shieldServices.dialog().confirm( {
			message: button.dataset.confirmMessage,
			confirmLabel: button.textContent.trim(),
			launcher: button,
		} ) ) {
			await ( new AjaxService() ).send( this._base_data.ajax.disconnect_master );
		}
	}

	syncNowFromConnectedMaster( targetEl ) {
		const button = targetEl instanceof Element ? targetEl.closest( '[data-import-export-sync-now]' ) : null;
		if ( button instanceof HTMLButtonElement ) {
			this.submitImport( button.closest( '[data-import-export-connected-master]' ), this._base_data.ajax.import_from_site, {
				trust: 'Y',
				confirm: 'Y',
				MasterSiteUrl: '',
				MasterSiteSecretKey: '',
				ShieldNetwork: 'NC',
			} );
		}
	}

	openAddClientSites( targetEl ) {
		const button = targetEl instanceof Element ? targetEl.closest( '[data-import-export-add-clients]' ) : null;
		OffCanvasService.RenderCanvas(
			this._base_data.ajax.render_authorise_urls_offcanvas,
			{ launcher: button instanceof HTMLElement ? button : null }
		).finally();
	}

	openProfile( button ) {
		const addSites = button.closest( '#ImportExportSitesAuthoriseUrlsForm' );
		if ( addSites ) {
			// Back renders a fresh drawer. Restore the draft, keeping the freshly rendered master key.
			const canvas = addSites.closest( '.offcanvas' );
			const urls = addSites.elements.urls.value;
			const confirmed = addSites.elements.confirm.checked;
			const sendInvites = addSites.querySelector( '#ImportExportSitesSendInvites' ).checked;
			const restore = () => {
				const form = canvas.querySelector( '#ImportExportSitesAuthoriseUrlsForm' );
				if ( !form ) {
					return;
				}
				form.elements.urls.value = urls;
				form.elements.confirm.checked = confirmed;
				const invites = form.querySelector( '#ImportExportSitesSendInvites' );
				invites.checked = sendInvites;
				invites.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			};
			canvas.addEventListener( 'shield:offcanvas-return', restore, { once: true } );
			canvas.addEventListener( 'hidden.bs.offcanvas', () => canvas.removeEventListener( 'shield:offcanvas-return', restore ), { once: true } );
		}
		this.renderProfile( { launcher: button } );
	}

	async renderProfile( options ) {
		if ( await OffCanvasService.RenderCanvas( this._base_data.ajax.render_sync_profile, options ) ) {
			const form = document.querySelector( '#AptoOffcanvas form[data-context="import_export_profile"]' );
			if ( form ) {
				OptionsFormSubmit.savedProfiles.set( form, Forms.Serialize( form, true ) );
				if ( options.historyMode === OffCanvasService.HISTORY_MODE_REPLACE ) {
					form.querySelector( '[data-import-export-profile-copy-from-master]' )?.focus();
				}
			}
		}
	}

	async leaveEditor( event ) {
		const form = event.currentTarget.querySelector( 'form.import-export-profile-options-form' );
		if ( !form ) {
			return;
		}
		if ( form.getAttribute( 'aria-busy' ) === 'true' ) {
			event.preventDefault();
			return;
		}
		const saved = OptionsFormSubmit.savedProfiles.get( form );
		if ( saved && saved !== Forms.Serialize( form, true ) ) {
			event.preventDefault();
			const back = event.type === 'click';
			if ( await shieldServices.dialog().confirm( {
				message: form.dataset.discardMessage,
				confirmLabel: form.dataset.discardLabel,
				launcher: document.activeElement,
			} ) ) {
				OptionsFormSubmit.savedProfiles.delete( form );
				if ( back ) {
					OffCanvasService.Back();
				}
				else {
					OffCanvasService.CloseCanvas();
				}
			}
		}
	}

	async copyMasterKey( button ) {
		const input = button.form.querySelector( '#ImportExportMasterSecretKey' );
		const result = button.form.querySelector( '[data-copy-result]' );
		let copied = false;
		try {
			await navigator.clipboard.writeText( input.value );
			copied = true;
		}
		catch {
			// On HTTP or when clipboard access is denied, leave the key selected if copying fails.
			input.focus();
			input.select();
			try {
				copied = document.execCommand( 'copy' );
			}
			catch {
				copied = false;
			}
			if ( copied ) {
				button.focus();
			}
		}
		result.textContent = copied ? button.dataset.copied : button.dataset.manual;
	}

	async copyProfileFromMaster( button ) {
		if ( button.disabled || this.profileCopyRequestRunning ) {
			return;
		}
		const form = button.form;
		this.profileCopyRequestRunning = true;
		try {
			const confirmed = await shieldServices.dialog().confirm( {
				message: button.dataset.confirmMessage,
				confirmLabel: button.dataset.confirmLabel,
				launcher: button,
			} );
			if ( !confirmed || !OptionsFormSubmit.beginProfileMutation( form ) ) {
				return;
			}

			try {
				const response = await ( new AjaxService() ).send( this._base_data.ajax.profile_copy_from_master );
				if ( response?.success && form.isConnected ) {
					await this.renderProfile( {
						historyMode: OffCanvasService.HISTORY_MODE_REPLACE,
					} );
				}
			}
			finally {
				OptionsFormSubmit.endProfileMutation( form );
			}
		}
		finally {
			this.profileCopyRequestRunning = false;
		}
	}

	submitAuthoriseUrlsForm( form ) {
		if ( !( form instanceof HTMLFormElement ) || this.authoriseUrlsRequestRunning ) {
			return;
		}

		this.authoriseUrlsRequestRunning = true;
		const submitButton = form.querySelector( 'button[type="submit"]' );
		if ( submitButton instanceof HTMLButtonElement ) {
			submitButton.disabled = true;
		}

		( new AjaxService() )
		.send( ObjectOps.Merge(
			this._base_data.ajax.authorise_urls_submit,
			{ 'form_data': Object.fromEntries( new FormData( form ) ) }
		), false, true )
		.then( ( resp ) => {
			if ( resp?.success ) {
				OffCanvasService.CloseCanvas();
				shieldServices.notification().showMessage( resp.data.message, true );
			}
			else {
				const status = form.querySelector( '[data-import-result]' );
				status.textContent = resp?.data?.message || status.dataset.error;
				form.querySelector( 'textarea' ).oninput = () => {
					status.textContent = '';
				};
			}
		} )
		.finally( () => {
			this.authoriseUrlsRequestRunning = false;
			if ( submitButton instanceof HTMLButtonElement ) {
				submitButton.disabled = false;
			}
		} );
	}
}
