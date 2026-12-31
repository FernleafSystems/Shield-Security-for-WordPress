// Adapted from Markdesk BeaconContact (MIT, see Beacon.js).
import { h } from 'preact';
import { useLayoutEffect, useRef, useState } from 'preact/hooks';
import { Base64 } from 'js-base64';
import { Forms } from '../../util/Forms';
import { AjaxService } from '../services/AjaxService';
import { focusElement } from '../ui/ShieldA11y';

export function BeaconContact( { strings, ajax, contact, hidden } ) {
	const [ status, setStatus ] = useState( 'idle' );
	const email = useRef();
	const notice = useRef();
	const pending = useRef( false );
	const sending = status === 'sending';
	const needsLogin = status === 'session';

	useLayoutEffect( () => {
		if ( !hidden && !sending ) {
			focusElement( notice.current || email.current );
		}
	}, [ hidden, status ] );

	async function submit( event ) {
		event.preventDefault();
		const form = event.currentTarget;
		if ( pending.current || needsLogin ) {
			return;
		}
		pending.current = true;
		setStatus( 'sending' );
		try {
			// Shield's encoded JSON form preserves pasted code and URLs through WordPress slashing.
			const service = new AjaxService();
			const response = await service.req( {
				...ajax, form_params: Base64.encode( Forms.Serialize( form, true ) ), form_enc: [ 'b64', 'json' ]
			} );
			if ( service.isAuthRefreshResponse( response ) || service.isSessionChangedResponse( response ) ) {
				setStatus( 'session' );
			}
			else {
				setStatus( response.success === true ? 'sent' : 'error' );
			}
		}
		catch {
			setStatus( 'error' );
		}
		finally {
			pending.current = false;
		}
	}

	return h( 'div', { class: 'mdb-content', hidden },
		status === 'sent' ? h( 'div', { class: 'mdb-empty' },
			h( 'p', { ref: notice, tabIndex: -1, role: 'status' }, strings.sent ),
			h( 'button', { type: 'button', class: 'mdb-retry', onClick: () => setStatus( 'idle' ) }, strings.another )
		) : h( 'form', { class: 'mdb-contact', onSubmit: submit, 'aria-busy': sending },
			h( 'label', null, strings.email,
				h( 'input', { ref: email, name: 'email', type: 'email', required: true, maxLength: 254, readOnly: sending } ) ),
			h( 'label', null, strings.subject,
				h( 'input', { name: 'subject', type: 'text', required: true, readOnly: sending } ) ),
			h( 'label', null, strings.message,
				h( 'textarea', { name: 'message', rows: 6, required: true, readOnly: sending } ) ),
			( needsLogin || status === 'error' ) && h( 'div', { class: 'mdb-form-error', ref: notice, tabIndex: -1, role: 'alert' },
				needsLogin ? strings.session_error : strings.send_error,
				h( 'a', { class: 'mdb-retry', href: contact, target: '_blank', rel: 'noopener noreferrer' }, strings.support + ' ↗' )
			),
			!needsLogin && h( 'button', { class: 'mdb-submit', type: 'submit', disabled: sending },
				sending ? strings.sending : strings.send )
		)
	);
}
