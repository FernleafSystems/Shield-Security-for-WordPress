import { browserSupportsWebAuthn, startAuthentication } from '@simplewebauthn/browser';
import { Base64 } from "js-base64";
import { Login2faBase } from "./Login2faBase";
import { AjaxService } from "../services/AjaxService";

export class Login2faPasskey extends Login2faBase {

	init() {
		this.buttonStartPasskey = document.querySelector( 'button[name=icwp_wpsf_start_passkey]' );
		this.inputWanAuthAtt = document.querySelector( 'input[name=icwp_wpsf_passkey_otp]' );
		super.init();
	}

	canRun() {
		return ( this.buttonStartPasskey !== null ) && ( this.inputWanAuthAtt !== null );
	}

	run() {
		if ( browserSupportsWebAuthn() ) {
			this.statusRegion = document.createElement( 'span' );
			this.statusRegion.className = 'shield-login2fa-status shield-login2fa-status--error';
			this.statusRegion.setAttribute( 'role', 'status' );
			this.statusRegion.setAttribute( 'aria-live', 'assertive' );
			this.statusRegion.setAttribute( 'aria-atomic', 'true' );
			const anchor = this.buttonStartPasskey.closest( 'p' ) || this.buttonStartPasskey;
			anchor.insertAdjacentElement( 'afterend', this.statusRegion );

			if ( this._base_data.flags.passkey_auth_auto ) {
				this.auth();
			}
			shieldEventsHandler_Login2fa.add_Click( 'button[name=icwp_wpsf_start_passkey]', () => this.auth() );
		}
		else {
			this.buttonStartPasskey.setAttribute( 'disabled', 'disabled' );
		}
	}

	async auth() {
		this.buttonStartPasskey.disabled = true;
		this.statusRegion.textContent = '';
		try {
			const resp = await ( new AjaxService() ).send( this._base_data.ajax.passkey_auth_start, true, true );
			if ( !resp?.success || !resp.data?.challenge ) {
				return this.showFailure();
			}

			const attResp = await startAuthentication( resp.data.challenge );
			this.inputWanAuthAtt.value = Base64.encode( JSON.stringify( attResp ) );
			this.buttonStartPasskey.closest( 'form' ).requestSubmit();
		}
		catch {
			this.showFailure();
		}
	}

	showFailure() {
		this.buttonStartPasskey.disabled = false;
		if ( document.activeElement === document.body ) {
			this.buttonStartPasskey.focus();
		}
		this.statusRegion.textContent = this._base_data.strings.passkey_failed;
	}
}
