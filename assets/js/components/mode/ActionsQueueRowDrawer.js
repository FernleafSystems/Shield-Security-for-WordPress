import { BaseAutoExecComponent } from "../BaseAutoExecComponent";
import { OffCanvasService } from "../ui/OffCanvasService";
import { focusElement } from "../ui/ShieldA11y";

/**
 * An Actions Queue row whose name opens the item in a drawer, or a group heading's icon that opens the drawer its
 * items share. The drawer says which item it shows, and a button in it stands for that item's own row button of the
 * same kind: pressing it presses the row's, so the queue handles it exactly as it does from the row, and the drawer
 * closes.
 */
export class ActionsQueueRowDrawer extends BaseAutoExecComponent {

	canRun() {
		return shieldServices.container_ShieldPage();
	}

	run() {
		/** @type {string} */
		this.openedFrom = '';

		shieldEventsHandler_Main.add_Click( '[data-actions-queue-row-drawer]', ( targetEl ) => {
			const request = this.drawerRequestOf( targetEl );
			if ( request !== null ) {
				// The row the drawers were opened from, as its request, so it can be found again once they close.
				if ( targetEl.closest( '#AptoOffcanvas' ) === null ) {
					this.openedFrom = targetEl.dataset.actionsQueueRowDrawer;
				}
				OffCanvasService.RenderCanvas( request, { launcher: targetEl } ).finally();
			}
		} );

		// A save in the drawer can redraw the queue, so the row it was opened from may be a new one by the time it
		// closes: keyboard focus goes back to that row all the same.
		document.getElementById( 'AptoOffcanvas' )?.addEventListener( 'hidden.bs.offcanvas', () => {
			const openedFrom = this.openedFrom || '';
			this.openedFrom = '';
			window.setTimeout( () => {
				if ( openedFrom !== '' && ( document.activeElement === null || document.activeElement === document.body ) ) {
					focusElement( [ ...document.querySelectorAll( '[data-actions-queue-row-drawer]' ) ]
					.find( ( el ) => el.dataset.actionsQueueRowDrawer === openedFrom && el.closest( '#AptoOffcanvas' ) === null ) );
				}
			} );
		} );

		shieldEventsHandler_Main.add_Click( '#AptoOffcanvas [data-actions-queue-drawer-press]', ( targetEl ) => {
			// The item is the one the drawer is showing, whichever row was pressed to open it, and its row is found
			// afresh, as the queue may have redrawn its rows since.
			const shown = targetEl.closest( '[data-actions-queue-drawer-for]' )?.dataset.actionsQueueDrawerFor || '';
			const opener = [ ...document.querySelectorAll( '[data-actions-queue-row-drawer]' ) ]
			.find( ( el ) => shown !== '' && this.drawerRequestOf( el )?.identifier === shown );
			const rowButton = opener?.closest( '.actions-queue-row' )?.querySelector(
				`[data-actions-queue-maintenance-kind="${targetEl.dataset.actionsQueueDrawerPress || ''}"][data-actions-queue-maintenance-action]`
			);
			OffCanvasService.CloseCanvas();
			if ( rowButton instanceof HTMLElement ) {
				rowButton.click();
			}
		} );
	}

	/**
	 * The request a row's name makes for its drawer; null when it isn't one.
	 */
	drawerRequestOf( el ) {
		try {
			const request = JSON.parse( el instanceof HTMLElement ? el.dataset.actionsQueueRowDrawer || '' : '' );
			return request !== null && typeof request === 'object' ? request : null;
		}
		catch ( e ) {
			return null;
		}
	}
}
