import { announceGlobal } from "../components/ui/ShieldA11y";

/**
 * Copies a button's data-copy text, and says so on the button for a moment (its data-copied text), as WordPress
 * does for application passwords. The clipboard API needs a secure page and may be refused; then the older copy
 * command does the same.
 */
export function copyFromButton( button ) {
	const text = button.dataset.copy;
	const copyCommand = () => {
		const area = document.createElement( 'textarea' );
		area.value = text;
		document.body.appendChild( area );
		area.select();
		const copied = document.execCommand( 'copy' );
		area.remove();
		button.focus();
		return copied ? Promise.resolve() : Promise.reject();
	};
	( navigator.clipboard ? navigator.clipboard.writeText( text ).catch( copyCommand ) : copyCommand() )
	.then( () => {
		if ( !button.dataset.label ) {
			button.dataset.label = button.textContent;
		}
		button.textContent = button.dataset.copied;
		announceGlobal( button.dataset.copied );
		setTimeout( () => button.textContent = button.dataset.label, 2000 );
	} ).catch( () => null );
}
