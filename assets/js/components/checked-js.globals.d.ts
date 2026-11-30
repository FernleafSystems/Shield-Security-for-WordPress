declare const ajaxurl: string;

type AccessibleDialogConfig = {
	title?: string;
	message?: string;
	label?: string;
	value?: string;
	confirmLabel?: string;
	cancelLabel?: string;
	danger?: boolean;
	launcher?: HTMLElement|null;
	showTitle?: boolean;
	iconClass?: string;
	validate?: ( value: string ) => true|string|boolean;
};

type AccessibleDialogProcessingHandle = {
	close() :void;
};

type AccessibleDialogService = {
	content( config: AccessibleDialogConfig & { content: HTMLElement; footer?: HTMLElement } ) :{
		closed: Promise<void>;
		close(): void;
		setBusy( busy: boolean ): void;
		setTitle( title: string ): void;
	}|null;
	confirm( config?: AccessibleDialogConfig ) :Promise<boolean>;
	isOpen() :boolean;
	message( config?: AccessibleDialogConfig ) :Promise<void>;
	prompt( config?: AccessibleDialogConfig ) :Promise<string|null>;
	processing( config?: AccessibleDialogConfig ) :AccessibleDialogProcessingHandle;
	resolveConfirmLabel( launcher?: HTMLElement|null ) :string;
	resolveLauncher( event?: Event|null, node?: any ) :HTMLElement|null;
};

declare const shieldServices: {
	notification() :{
		showMessage( message: string, success?: boolean ) :void;
	};
	dialog() :AccessibleDialogService;
	container_ShieldPage?() :HTMLElement|false;
};

declare const shieldStrings: {
	string( key: string ) :string;
};

declare const shieldAppMain: {
	components?: Record<string, any>;
}|undefined;

declare const shieldEventsHandler_Main: {
	add_Click( selector: string, callback: ( targetEl: Element, evt: Event ) => void, suppress?: boolean ) :void;
	add_Change( selector: string, callback: ( targetEl: Element, evt: Event ) => void, suppress?: boolean ) :void;
	add_Submit( selector: string, callback: ( targetEl: Element, evt: Event ) => void, suppress?: boolean ) :void;
	addHandler( eventName: string, selector: string, callback: ( targetEl: Element, evt: Event ) => void, suppress?: boolean ) :void;
};

declare module "*.scss";

type ShieldSilentCaptchaBaseData = {
	config: {
		mode: 'cookie' | 'cookie_free';
		refresh_seconds: { ordinary: number; form: number; login: number };
		storage_key: string;
		is_login: boolean;
	};
	ajax: {
		silentcaptcha: Record<string, any> & {
			ajaxurl: string;
		};
	};
};

type ShieldSilentCaptchaGlobal = {
	comps?: {
		silentcaptcha?: ShieldSilentCaptchaBaseData;
	};
};

interface Window {
	shieldAppMain?: {
		components?: Record<string, any>;
	};
	shield_vars_main?: {
		comps?: Record<string, any>;
	};
	shield_vars_silentcaptcha?: ShieldSilentCaptchaGlobal;
}

interface JQuery<TElement = HTMLElement> {
	select2( ...args: any[] ) :JQuery<TElement>;
}

interface JQueryStatic {
	fn: {
		select2?: ( ...args: any[] ) => any;
		[key: string]: any;
	};
}
