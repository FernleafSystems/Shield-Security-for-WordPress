import { BaseAutoExecComponent } from "../BaseAutoExecComponent";
import { AjaxService } from "../services/AjaxService";

export class IpSourceAutoDetect extends BaseAutoExecComponent {

	canRun() {
		return this._base_data.flags.is_check_required
			&& typeof fetch !== typeof undefined;
	}

	async run() {
		const { url, ajax, flags, strings } = this._base_data;
		let message;
		try {
			const worker = await fetch( url );
			const ip = worker.ok ? ( await worker.json() )?.ip : null;
			if ( this.isAddress( ip ) ) {
				// Use the background transport directly. The usual bg() policy can open a session dialog.
				const response = await ( new AjaxService() ).req( { ...ajax, ip }, true );
				if ( response.success && response.data?.ip_source ) {
					message = response.data.message;
				}
			}
		}
		catch {
			// The next eligible admin visit will retry.
		}
		if ( !flags.quiet ) {
			shieldServices.notification().showMessage( message || strings.failed, !!message );
		}
	}

	isAddress( ip ) {
		if ( typeof ip !== 'string' ) {
			return false;
		}
		if ( ip.includes( ':' ) && /^[0-9a-f:.]+$/i.test( ip ) ) {
			// Let the browser parse IPv6 literals, including compressed and mixed forms.
			return new URL( 'http://[' + ip + ']' ).hostname.length > 0;
		}
		const parts = ip.split( '.' );
		return parts.length === 4 && parts.every( part => /^(0|[1-9]\d{0,2})$/.test( part ) && Number( part ) <= 255 );
	}
}
