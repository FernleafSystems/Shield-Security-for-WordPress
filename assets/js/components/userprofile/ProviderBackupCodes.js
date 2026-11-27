import { ProviderBase } from "./ProviderBase";
import { AjaxService } from "../services/AjaxService";
import { mfaAlert, mfaConfirm } from "./MfaProfileDialog";

export class ProviderBackupCodes extends ProviderBase {
	run() {
		shieldEventsHandler_UserProfile.add_Click( '.shield-gen-backup-login-code', ( targetEl ) => this.generate( targetEl ) );
		shieldEventsHandler_UserProfile.add_Click( '.shield-del-backup-login-code', async ( targetEl ) => {
			if ( await this.confirmAction( targetEl ) ) {
				this.sendReq( this._base_data.ajax.profile_backup_codes_del, targetEl );
			}
		} );
	}

	/**
	 * The new code is shown once, in the section drawn again to show there's a code. Only its hash is kept.
	 */
	generate( launcher ) {
		launcher.disabled = true;
		( new AjaxService() )
		.send( this._base_data.ajax.profile_backup_codes_gen, false, true )
		.then( ( resp ) => {
			if ( resp?.success !== true ) {
				launcher.disabled = false;
				return mfaAlert( {
					title: shieldStrings.string( 'request_failed' ),
					message: resp?.data?.message || shieldStrings.string( 'request_failed' ),
					confirmLabel: shieldStrings.string( 'continue' ),
					launcher,
				} );
			}
			return this.profileRenderer.render().then( () => {
				const shown = this.container().querySelector( '.shield-backup-code-new' );
				if ( shown ) {
					shown.querySelector( 'input' ).value = resp.data.code;
					shown.querySelector( '.shield-mfa-copy' ).dataset.copy = resp.data.code;
					shown.hidden = false;
					shown.querySelector( 'input' ).focus();
				}
			} );
		} );
	}

	confirmAction( launcher ) {
		return mfaConfirm( {
			title: shieldStrings.string( 'dialog_confirm_title' ),
			message: shieldStrings.string( 'are_you_sure' ),
			confirmLabel: shieldStrings.string( 'confirm' ),
			cancelLabel: shieldStrings.string( 'cancel' ),
			danger: true,
			launcher,
		} );
	}
}
