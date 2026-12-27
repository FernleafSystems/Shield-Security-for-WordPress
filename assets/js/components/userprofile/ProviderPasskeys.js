import { browserSupportsWebAuthn, startRegistration } from '@simplewebauthn/browser';
import { AjaxService } from "../services/AjaxService";
import { ObjectOps } from "../../util/ObjectOps";
import { ProviderBase } from "./ProviderBase";
import { isValidMfaDeviceLabel, mfaAlert, mfaConfirm, mfaPrompt } from "./MfaProfileDialog";

export class ProviderPasskeys extends ProviderBase {

	run() {
		shieldEventsHandler_UserProfile.add_Click( '.shield_remove_passkey', async ( targetEl ) => {
			if ( await mfaConfirm( {
				title: shieldStrings.string( 'dialog_confirm_title' ),
				message: this._base_data.strings.are_you_sure,
				confirmLabel: shieldStrings.string( 'confirm' ),
				cancelLabel: shieldStrings.string( 'cancel' ),
				danger: true,
				launcher: targetEl,
			} ) ) {
				this.sendReq( ObjectOps.Merge( this._base_data.ajax.passkey_remove_registration, targetEl.dataset ), targetEl );
			}
		} );
	}

	postRender() {
		const selector = 'button.shield_passkey_reg';
		const button = this.container().querySelector( selector );
		if ( button && browserSupportsWebAuthn() ) {
			shieldEventsHandler_UserProfile.add_Click( selector, ( targetEl ) => this.runRegister( targetEl ) );
			button.disabled = false;
		}
	}

	async runRegister( launcher = null ) {
		// A second start would replace the challenge for the registration in progress.
		if ( this.registering ) {
			return;
		}

		this.registering = true;
		try {
			const strings = this._base_data.strings;
			const showFailure = ( message ) => mfaAlert( {
				title: shieldStrings.string( 'request_failed' ),
				message,
				launcher,
			} );
			let resp;
			try {
				resp = await ( new AjaxService() )
				.send( ObjectOps.Merge( this._base_data.ajax.passkey_start_registration ), false, true );
			}
			catch {
				await showFailure( strings.failed );
				return;
			}
			if ( resp?.data?.session_changed ) {
				if ( !AjaxService.sessionChangedDialogOpen ) {
					await showFailure( resp.data.message );
				}
				return;
			}
			if ( !resp?.success || !resp.data?.challenge ) {
				await showFailure( strings.failed );
				return;
			}

			const preset = resp.data.passkey_label;
			const label = isValidMfaDeviceLabel( preset ) ? preset : await this.promptForLabel( launcher );
			if ( label === null ) {
				return;
			}

			let attResp;
			try {
				attResp = await startRegistration( resp.data.challenge );
			}
			catch ( error ) {
				await showFailure( error?.name === 'InvalidStateError' ? strings.already_registered : strings.failed );
				return;
			}
			await this.sendReq( ObjectOps.Merge( this._base_data.ajax.passkey_verify_registration, {
				label, reg: JSON.stringify( attResp ),
			} ), launcher );
		}
		finally {
			this.registering = false;
		}
	}

	promptForLabel( launcher ) {
		return mfaPrompt( {
			title: shieldStrings.string( 'dialog_prompt_title' ),
			message: this._base_data.strings.label_prompt_dialog,
			label: this._base_data.strings.label_prompt_label,
			value: '',
			confirmLabel: shieldStrings.string( 'confirm' ),
			cancelLabel: shieldStrings.string( 'cancel' ),
			launcher,
			validate: ( value ) => {
				if ( typeof value !== 'string' || value.length === 0 ) {
					return this._base_data.strings.err_no_label;
				}
				return isValidMfaDeviceLabel( value ) || this._base_data.strings.err_invalid_label;
			},
		} );
	}

}
