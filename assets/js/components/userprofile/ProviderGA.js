import QRCode from 'qrcode'
import { ProviderBase } from "./ProviderBase";
import { AjaxService } from "../services/AjaxService";
import { ObjectOps } from "../../util/ObjectOps";
import { mfaConfirm } from "./MfaProfileDialog";

export class ProviderGA extends ProviderBase {

	run() {
		shieldEventsHandler_UserProfile.add_Click( '.shield_ga_remove', async ( targetEl ) => {
			if ( await mfaConfirm( {
				title: shieldStrings.string( 'dialog_confirm_title' ),
				message: shieldStrings.string( 'are_you_sure' ),
				confirmLabel: shieldStrings.string( 'confirm' ),
				cancelLabel: shieldStrings.string( 'cancel' ),
				danger: true,
				launcher: targetEl,
			} ) ) {
				this.sendReq( this._base_data.ajax.profile_ga_toggle, targetEl );
			}
		} );
		shieldEventsHandler_UserProfile.add_Click( '.shield-ga-setup', () => this.showSteps( true ) );
		shieldEventsHandler_UserProfile.add_Click( '.shield-ga-cancel', () => this.showSteps( false ) );
		shieldEventsHandler_UserProfile.add_Click( '.shield-ga-verify', () => this.verify() );
		shieldEventsHandler_UserProfile.add_Keydown( 'input[type=text].shield_gacode', ( targetEl, evt ) => {
			if ( evt.key === 'Enter' ) {
				evt.preventDefault();
				this.verify();
			}
		} );
		shieldEventsHandler_UserProfile.add_Keyup( 'input[type=text].shield_gacode', ( targetEl ) => {
			targetEl.value = targetEl.value.replace( /[^0-9]/g, '' );
		} );
	}

	showSteps( show ) {
		const start = this.container().querySelector( '.shield-ga-start' );
		const steps = this.container().querySelector( '.shield-ga-steps' );
		start.hidden = show;
		steps.hidden = !show;
		if ( show ) {
			steps.focus();
		}
		else {
			this.showError( '' );
			steps.querySelector( 'input.shield_gacode' ).value = '';
			start.querySelector( '.shield-ga-setup' ).focus();
		}
	}

	/**
	 * A refused code leaves the steps as they are, so the right code for the QR code already scanned can be entered.
	 * An accepted one draws the section again, showing the app as activated.
	 */
	verify() {
		const input = this.container().querySelector( 'input.shield_gacode' );
		const button = this.container().querySelector( '.shield-ga-verify' );
		if ( button.disabled ) {
			return;
		}
		if ( input.value.length === 0 ) {
			input.focus();
			return;
		}
		// Kept disabled through an accepted code, until the section is drawn again without it.
		button.disabled = true;
		this.showError( '' );
		( new AjaxService() )
		.send( ObjectOps.Merge( this._base_data.ajax.profile_ga_toggle, { ga_otp: input.value } ), false, true )
		.then( ( resp ) => {
			if ( resp?.success === true ) {
				this.profileRenderer.render();
			}
			else {
				button.disabled = false;
				this.showError( resp?.data?.message || shieldStrings.string( 'request_failed' ) );
				input.value = '';
				input.focus();
			}
		} );
	}

	showError( message ) {
		const error = this.container().querySelector( '.shield-ga-error' );
		error.hidden = message.length === 0;
		error.querySelector( 'p' ).textContent = message;
	}

	generateSVG() {
		let svgCodeCanvas = this.container().querySelector( '.shield-SvgQrCode' );
		if ( svgCodeCanvas ) {
			QRCode
			.toCanvas( svgCodeCanvas, svgCodeCanvas.dataset[ 'qr_url' ], {
				width: 200,
			} )
			.catch( err => console.error( err ) );
		}
	}

	postRender() {
		this.generateSVG();
	}
}
