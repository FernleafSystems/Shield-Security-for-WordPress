import { BaseComponent } from "../BaseComponent";
import { Forms } from "../../util/Forms";
import { OffCanvasService } from "../ui/OffCanvasService";
import { sendEncodedOptionsSave } from "./OptionsSaveRequest";

export class OptionsFormSubmit extends BaseComponent {

	static savedProfiles = new WeakMap();

	static beginProfileMutation( form ) {
		if ( !( form instanceof HTMLFormElement ) || !form.matches( 'form.import-export-profile-options-form' ) ) {
			return true;
		}
		if ( form.getAttribute( 'aria-busy' ) === 'true' ) {
			return false;
		}

		form.setAttribute( 'aria-busy', 'true' );
		form.querySelectorAll( [
			'[data-import-export-profile-sync-toggle]',
			'[data-import-export-profile-group-sync-toggle]',
			'[data-import-export-profile-copy-from-master]',
			'button[type="submit"]',
		].join( ',' ) ).forEach( ( control ) => {
			if ( control instanceof HTMLButtonElement && !control.disabled ) {
				if ( control === document.activeElement ) {
					control.dataset.restoreFocus = '1';
				}
				control.dataset.importExportProfileMutationDisabled = '1';
				control.disabled = true;
			}
		} );

		return true;
	}

	static endProfileMutation( form ) {
		if ( !( form instanceof HTMLFormElement ) || !form.matches( 'form.import-export-profile-options-form' ) ) {
			return;
		}

		form.querySelectorAll( '[data-import-export-profile-mutation-disabled="1"]' ).forEach( ( control ) => {
			if ( control instanceof HTMLButtonElement ) {
				control.disabled = false;
				delete control.dataset.importExportProfileMutationDisabled;
			}
		} );
		form.removeAttribute( 'aria-busy' );
		const previous = form.querySelector( '[data-restore-focus]' );
		if ( previous ) {
			delete previous.dataset.restoreFocus;
			if ( form.isConnected && document.activeElement === document.body ) {
				const target = previous.offsetParent ? previous : form.querySelector( '[data-excluded-only]' );
				target?.focus( { preventScroll: true } );
			}
		}
	}

	init() {
		shieldEventsHandler_Main.add_Submit( 'form.options_form_for', ( targetEl ) => this.#submitOptionsForm( targetEl ) );
	}

	/**
	 * @param {HTMLFormElement} form
	 * @return {HTMLInputElement|null} the confirm field that doesn't match its password, if any
	 */
	static findPasswordMismatch( form ) {
		for ( const passwordField of form.querySelectorAll( 'input[type=password]' ) ) {
			if ( passwordField.value && passwordField.value.length > 0 ) {
				const confirmPass = form.querySelector( '#' + passwordField.id + '_confirm' );
				if ( confirmPass && ( confirmPass.value.length === 0 || passwordField.value !== confirmPass.value ) ) {
					return confirmPass;
				}
			}
		}
		return null;
	}

	#submitOptionsForm( form ) {
		const confirmPass = OptionsFormSubmit.findPasswordMismatch( form );
		if ( confirmPass === null ) {
			this.#sendForm( form );
		}
		else {
			confirmPass.classList.add( 'is-invalid' );
			shieldServices.dialog().message( {
				message: 'Form not submitted due to error: security admin PIN and confirm PIN do not match.',
				launcher: confirmPass,
			} );
		}
	};

	#sendForm( form ) {
		const actionKey = form.dataset.optionsSaveAction;
		if ( !actionKey || !( actionKey in this._base_data.ajax ) ) {
			return;
		}
		const formData = Forms.Serialize( form );
		if ( !OptionsFormSubmit.beginProfileMutation( form ) ) {
			return;
		}

		let request;
		try {
			request = sendEncodedOptionsSave( this._base_data.ajax[ actionKey ], formData );
		}
		catch ( error ) {
			OptionsFormSubmit.endProfileMutation( form );
			throw error;
		}

		request
		.then( ( resp ) => {
			if ( form.dataset.context === 'reports_privacy' && !resp?.success ) {
				return;
			}
			if ( form.dataset.context === 'import_export_profile' && !resp?.data?.page_reload ) {
				if ( resp?.success ) {
					OptionsFormSubmit.savedProfiles.set( form, JSON.stringify( formData ) );
					form.dispatchEvent( new CustomEvent( 'shield:import-export-profile-saved', {
						bubbles: true,
						detail: { shareShortcuts: resp.data.share_shortcuts },
					} ) );
				}
				return;
			}
			setTimeout( () => {
				if ( form.dataset[ 'context' ] === 'expansion' && !resp.data.page_reload ) {
					form.dispatchEvent( new CustomEvent( 'shield:expansion-form-saved', {
						bubbles: true
					} ) );
				}
				else if ( form.dataset[ 'context' ] === 'offcanvas' && !resp.data.page_reload ) {
					// Saved settings opened from another drawer go back to it, drawn afresh; otherwise the drawer closes.
					// A save that failed stays, as does a drawer that's already been moved on from.
					if ( !resp?.success || !form.isConnected ) {
						return;
					}
					if ( OffCanvasService.HasPrevious() ) {
						OffCanvasService.Back().finally();
					}
					else {
						OffCanvasService.CloseCanvas();
					}
				}
				else {
					window.location.reload();
				}
			}, 1000 );
		} )
		.catch( () => null )
		.finally( () => OptionsFormSubmit.endProfileMutation( form ) );
	};
}
