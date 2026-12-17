import { BaseAutoExecComponent } from "../BaseAutoExecComponent";
import { ObjectOps } from "../../util/ObjectOps";
import { OptionsFormSubmit } from "./OptionsFormSubmit";
import { OptionDirtyState } from "./OptionDirtyState";
import { ConfigureSaveBar } from "./ConfigureSaveBar";
import { ConfigurePanelControls } from "./ConfigurePanelControls";
import { AjaxService } from "../services/AjaxService";
import { Collapse, Tooltip } from 'bootstrap';

export class OptionsHandler extends BaseAutoExecComponent {

	run() {
		new OptionsFormSubmit( this._base_data );
		new ConfigureSaveBar( this._base_data );
		new ConfigurePanelControls();
		shieldEventsHandler_Main.add_Keydown( '[data-import-export-profile-search]', ( input, event ) => {
			if ( event.key === 'Enter' ) {
				event.preventDefault();
			}
		} );
		document.addEventListener( 'input', ( event ) => {
			if ( event.target instanceof HTMLInputElement && event.target.matches( '[data-import-export-profile-search], [data-excluded-only]' ) ) {
				this.filterProfileOptions( event.target.form );
			}
		} );
		this.initializeDirtyTracking();

		shieldEventsHandler_Main.add_Click(
			'[data-import-export-profile-sync-toggle], [data-import-export-profile-group-sync-toggle]',
			( button ) => this.toggleProfileSync( button )
		);

		shieldEventsHandler_Main.add_Change(
			'form.options_form_for .form-switch .form-check-input',
			( targetEl ) => {
				const stateLabel = targetEl.closest( '.form-switch' )?.querySelector( '.shield-option-switch-state' );
				if ( stateLabel ) {
					stateLabel.textContent = targetEl.checked ? 'Enabled' : 'Disabled';
					stateLabel.classList.toggle( 'on', targetEl.checked );
				}
			},
			false
		);
	}

	initializeDirtyTracking() {
		const refresh = ( evt ) => OptionDirtyState.refresh( evt.target );
		document.addEventListener( 'input', refresh );
		document.addEventListener( 'change', refresh );
	}

	async toggleProfileSync( button ) {
		const form = button.form;
		const group = button.closest( '[data-import-export-profile-group]' );
		const row = button.closest( '[data-import-export-profile-option]' );
		const local = form.dataset.context === 'local_exclusions';
		const actionKey = row ? form.dataset.transferAction : form.dataset.transferGroupAction;
		const status = button.dataset.status;
		const keys = row ? button.dataset.key : button.dataset.keys;
		if ( button.disabled || !group || !keys || !status || !( actionKey in this._base_data.ajax )
			|| !OptionsFormSubmit.beginProfileMutation( form ) ) {
			return;
		}

		button.classList.add( 'is-syncing' );
		try {
			const params = row && !local ? { key: keys, status } : { keys, status };
			const response = await ( new AjaxService() ).bg( ObjectOps.Merge( this._base_data.ajax[ actionKey ], params ) );
			shieldServices.notification().showMessage( response?.data?.message || form.dataset.requestFailed, !!response?.success );
			if ( !response?.success ) {
				return;
			}
			const rows = row ? [ row ] : group.querySelectorAll( '[data-import-export-profile-option]' );
			rows.forEach( item => this.updateProfileOptionRow( item, status === 'include' ) );
			this.refreshProfileGroupState( group, local );
			if ( local ) {
				const count = form.querySelectorAll( '[data-import-export-profile-option][data-sync-included="0"]' ).length;
				document.querySelectorAll( '[data-excluded-count]' ).forEach( label => label.textContent = String( count ) );
				this.filterProfileOptions( form );
			}
		}
		finally {
			button.classList.remove( 'is-syncing' );
			OptionsFormSubmit.endProfileMutation( form );
		}
	}

	updateProfileOptionRow( row, isIncluded ) {
		row.dataset.syncIncluded = isIncluded ? '1' : '0';
		const button = row.querySelector( '[data-import-export-profile-sync-toggle]' );
		if ( button.hasAttribute( 'aria-pressed' ) ) {
			button.setAttribute( 'aria-pressed', String( !isIncluded ) );
			button.dataset.status = isIncluded ? 'exclude' : 'include';
			this.setTooltipTitle( button, isIncluded ? button.dataset.overwrittenLabel : button.dataset.preservedLabel );
		}
		else {
			row.classList.toggle( 'is-sync-excluded', !isIncluded );
			this.updateProfileSyncButton( button, isIncluded );
		}
	}

	refreshProfileGroupState( group, local ) {
		const rows = group.querySelectorAll( '[data-import-export-profile-option]' );
		const includedCount = group.querySelectorAll( '[data-import-export-profile-option][data-sync-included="1"]' ).length;
		group.querySelector( '[data-import-export-profile-group-count]' ).textContent =
			String( local ? rows.length - includedCount : includedCount );

		const button = group.querySelector( '[data-import-export-profile-group-sync-toggle]' );
		if ( local ) {
			button.dataset.status = includedCount === 0 ? 'include' : 'exclude';
			button.textContent = includedCount === 0 ? button.dataset.includeLabel : button.dataset.excludeLabel;
		}
		else {
			this.updateProfileSyncButton( button, includedCount === rows.length );
		}
	}

	updateProfileSyncButton( button, isIncluded ) {
		button.dataset.status = isIncluded ? 'exclude' : 'include';
		button.classList.toggle( 'is-included', isIncluded );
		button.classList.toggle( 'is-excluded', !isIncluded );

		const label = isIncluded ? button.dataset.excludeLabel : button.dataset.includeLabel;
		button.setAttribute( 'aria-label', label );
		this.setTooltipTitle( button, label );
	}

	setTooltipTitle( button, title ) {
		button.dataset.bsTitle = title;
		const tip = Tooltip.getInstance( button );
		if ( tip ) {
			tip.dispose();
			new Tooltip( button );
		}
	}

	filterProfileOptions( form ) {
		const input = form.querySelector( '[data-import-export-profile-search]' );
		const excludedOnly = form.querySelector( '[data-excluded-only]' )?.checked;
		const query = input.value.trim().toLowerCase();
		let visibleGroups = 0;
		form.querySelectorAll( '[data-import-export-profile-group]' ).forEach( ( group ) => {
			let groupHasMatch = false;
			group.querySelectorAll( '[data-import-export-profile-section]' ).forEach( ( section ) => {
				let sectionHasMatch = false;
				section.querySelectorAll( '[data-import-export-profile-option]' ).forEach( ( row ) => {
					const searchText = row.dataset.searchText;
					const rowMatches = ( !excludedOnly || row.dataset.syncIncluded === '0' ) && searchText.includes( query );
					row.hidden = !rowMatches;
					sectionHasMatch = sectionHasMatch || rowMatches;
				} );
				section.hidden = !sectionHasMatch;
				groupHasMatch = groupHasMatch || sectionHasMatch;
			} );
			group.hidden = !groupHasMatch;
			// A group action applies to every row, including any a filter has hidden.
			group.querySelector( '[data-import-export-profile-group-sync-toggle]' ).hidden = !!excludedOnly || query.length > 0;
			if ( groupHasMatch ) {
				visibleGroups++;
				if ( excludedOnly || query.length > 0 ) {
					Collapse.getOrCreateInstance( group.querySelector( '.accordion-collapse' ), { toggle: false } ).show();
				}
			}
		} );

		const emptyState = form.querySelector( '[data-import-export-profile-empty]' );
		if ( emptyState instanceof HTMLElement ) {
			emptyState.hidden = visibleGroups > 0;
		}
	}
}
