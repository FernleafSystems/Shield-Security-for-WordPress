// Adapted from Markdesk BeaconContact (MIT, see Beacon.js).
import { h } from 'preact';
import { useLayoutEffect, useRef, useState } from 'preact/hooks';
import { Base64 } from 'js-base64';
import { Forms } from '../../util/Forms';
import { AjaxService } from '../services/AjaxService';
import { focusElement } from '../ui/ShieldA11y';
import { icon } from './BeaconIcon';

export function BeaconContact( { strings, ajax, contact, hidden, reading, onBack } ) {
	const [ status, setStatus ] = useState( 'idle' );
	const back = useRef();
	const notice = useRef();
	const pending = useRef( false );
	const sending = status === 'sending';
	const needsLogin = status === 'session';

	useLayoutEffect( () => {
		if ( !hidden ) {
			focusElement( notice.current || back.current );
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

	return h( 'div', { class: 'mdb-content mdb-contact', hidden },
		h( 'button', { type: 'button', class: 'mdb-back', ref: back, onClick: onBack },
			icon( 'back', 16 ), reading ? strings.back_article : strings.back_answers ),
		h( 'h2', null, strings.contact ),
		status === 'sent' ? h( 'div', { class: 'mdb-empty' },
			h( 'p', { ref: notice, tabIndex: -1, role: 'status' }, strings.sent ),
			h( 'button', { type: 'button', class: 'mdb-retry', onClick: () => setStatus( 'idle' ) }, strings.another )
		) : h( 'form', { autoComplete: 'off', onSubmit: submit, 'aria-busy': sending },
			h( 'p', null, strings.describe ),
			h( 'label', null, strings.email,
				h( 'input', { placeholder: 'you@example.com', name: 'email', type: 'email', required: true, maxLength: 254, readOnly: sending } ) ),
			h( 'label', null, strings.subject,
				h( 'input', { placeholder: strings.subject_hint, name: 'subject', type: 'text', required: true, readOnly: sending } ) ),
			h( 'label', null, strings.message,
				h( 'textarea', { placeholder: strings.message_hint, name: 'message', rows: 4, required: true, readOnly: sending } ) ),
			( needsLogin || status === 'error' ) && h( 'div', { class: 'mdb-form-error', ref: notice, tabIndex: -1, role: 'alert' },
				needsLogin ? strings.session_error : strings.send_error,
				h( 'a', { class: 'mdb-retry', href: contact, target: '_blank', rel: 'noopener noreferrer' }, strings.support + ' ↗' )
			),
			!needsLogin && h( 'button', { class: 'mdb-submit', type: 'submit', disabled: sending },
				icon( 'mail', 17 ), sending ? strings.sending : strings.send )
		)
	);
}
