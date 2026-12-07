import { BaseAutoExecComponent } from "../BaseAutoExecComponent";
import { AjaxService } from "../services/AjaxService";
import { copyFromButton } from "../../util/CopyButton";

/**
 * The Shield Central page: gets a linking code, and shows it with when it runs out and a button to copy it.
 */
export class CentralLink extends BaseAutoExecComponent {

	run() {
		shieldEventsHandler_Main.add_Click( '[data-central-code-button="1"]', ( button ) => this.getCode( button ) );
		shieldEventsHandler_Main.add_Click( '[data-central-code-copy="1"]', ( button ) => copyFromButton( button ) );
	}

	getCode( button ) {
		const page = button.closest( '[data-shield-central="1"]' );
		const message = page.querySelector( '[data-central-code-message="1"]' );
		message.textContent = '';
		button.disabled = true;

		( new AjaxService() )
		.send( this._base_data.ajax.shield_central_create_pairing_token, false, true )
		.then( ( resp ) => {
			button.disabled = false;
			if ( resp?.success ) {
				this.showCode( page, button, resp.data.pairing_token, resp.data.expires_at );
			}
			else {
				message.textContent = message.dataset.failed;
				// Disabling the button dropped the keyboard's place on the page.
				button.focus();
			}
		} );
	}

	showCode( page, button, code, expiresAt ) {
		const field = page.querySelector( '[data-central-code="1"]' );
		field.value = code;
		page.querySelector( '[data-central-code-copy="1"]' ).dataset.copy = code;

		const expires = page.querySelector( '[data-central-code-expires="1"]' );
		expires.textContent = expires.dataset.text.replace(
			'%s',
			new Date( expiresAt ).toLocaleTimeString( [], { hour: '2-digit', minute: '2-digit' } )
		);

		page.querySelector( '[data-central-code-row="1"]' ).hidden = false;
		button.querySelector( '[data-central-code-button-label="1"]' ).textContent = button.dataset.labelAgain;
		field.focus();
		field.select();
	}
}
