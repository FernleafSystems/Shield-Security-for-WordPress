import { BaseAutoExecComponent } from "../BaseAutoExecComponent";
import { AjaxService } from "../services/AjaxService";
import { ObjectOps } from "../../util/ObjectOps";
import { Forms } from "../../util/Forms";

/**
 * The protection level picker, wherever it's shown (the setup guide, the welcome wizard, Configure). Every level's
 * comparison with the site's settings is already on the page; choosing a level shows its comparison, names it on
 * the apply button and sets it as the form's choice. Only what a level would change is listed, until the count
 * of what it leaves alone is clicked. The setup guide and the wizard submit their own steps; a picker anywhere
 * else carries the action that applies its level.
 */
export class ProtectionLevelPicker extends BaseAutoExecComponent {

	run() {
		document.addEventListener( 'click', ( evt ) => {
			const target = evt.target instanceof Element ? evt.target : null;
			const picker = target?.closest( '[data-protection-levels="1"]' );
			if ( !picker ) {
				return;
			}

			const choice = target.closest( '[data-protection-level]' );
			if ( choice instanceof HTMLElement ) {
				const level = choice.dataset.protectionLevel;
				picker.querySelectorAll( '[data-protection-level]' ).forEach(
					( other ) => other.setAttribute( 'aria-pressed', String( other === choice ) )
				);
				picker.querySelectorAll( '[data-protection-level-comparison]' ).forEach( ( comparison ) => {
					comparison.hidden = comparison.dataset.protectionLevelComparison !== level;
				} );
				picker.querySelector( '[data-protection-levels-choice="1"]' ).value = level;
				const apply = picker.querySelector( '[data-protection-levels-apply="1"]' );
				apply.textContent = choice.dataset.applyLabel;
				apply.disabled = false;
			}
			else if ( target.closest( '[data-protection-levels-show-unchanged="1"]' ) ) {
				// One choice for the whole step, so it holds from one level's list to the next.
				const showsEverything = picker.classList.toggle( 'shows-everything' );
				picker.querySelectorAll( '[data-protection-levels-show-unchanged="1"]' ).forEach(
					( toggle ) => toggle.setAttribute( 'aria-pressed', String( showsEverything ) )
				);
			}
		} );

		document.addEventListener( 'submit', ( evt ) => {
			const form = evt.target;
			if ( form instanceof HTMLFormElement
				&& form.matches( '[data-protection-levels="1"][data-protection-levels-action]' ) ) {
				evt.preventDefault();
				this.apply( form );
			}
		} );
	}

	/**
	 * Once a level is applied, the reply says so and names the page to open again, which the request itself opens.
	 * @param {HTMLFormElement} form
	 */
	apply( form ) {
		const apply = form.querySelector( '[data-protection-levels-apply="1"]' );
		apply.disabled = true;
		( new AjaxService() )
		.send( ObjectOps.Merge( JSON.parse( form.dataset.protectionLevelsAction ), { form_params: Forms.Serialize( form ) } ) )
		.then( ( resp ) => {
			if ( !resp?.success ) {
				apply.disabled = false;
				shieldServices.dialog().message( {
					title: shieldStrings.string( 'request_failed' ),
					message: resp?.data?.message || '',
					launcher: form,
					showTitle: true,
				} );
			}
		} )
		.catch( () => {
			apply.disabled = false;
		} );
	}
}
