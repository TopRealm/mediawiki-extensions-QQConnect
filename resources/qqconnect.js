/**
 * QQConnect extension client-side helpers.
 *
 * This is a ResourceLoader ES module (registered via packageFiles). It is
 * deliberately dependency-free: plain DOM APIs only, no jQuery and no
 * mediawiki.ui / OOUI widgets.
 *
 * The admin-page user lookup lives in its own module, ext.QQConnect.search
 * (a CodexModule Vue app using CdxLookup), loaded only on
 * Special:QQConnectAdmin, so this module stays jQuery-free.
 *
 * - Adds a "Copy" affordance next to the QQ UnionID on Special:QQConnect.
 */

const COPY_ATTRIBUTE = 'data-qqconnect-copy';
const RESET_DELAY_MS = 2000;

/**
 * Replace the label of a copy button for a moment to confirm the action.
 *
 * @param {HTMLElement} button
 * @param {string} label
 */
function flashLabel( button, label ) {
	const original = button.dataset.qqconnectOriginalLabel ||
		button.textContent;
	button.dataset.qqconnectOriginalLabel = original;
	button.textContent = label;

	window.setTimeout( () => {
		button.textContent = original;
	}, RESET_DELAY_MS );
}

/**
 * Copy a string to the clipboard, preferring the async clipboard API and
 * falling back to a temporary textarea for older browsers / insecure origins.
 *
 * @param {string} value
 * @return {Promise<void>}
 */
function copyToClipboard( value ) {
	if ( navigator.clipboard && navigator.clipboard.writeText ) {
		return navigator.clipboard.writeText( value );
	}

	const textarea = document.createElement( 'textarea' );
	textarea.value = value;
	textarea.setAttribute( 'readonly', '' );
	textarea.style.position = 'fixed';
	textarea.style.opacity = '0';
	document.body.appendChild( textarea );
	textarea.select();

	try {
		const succeeded = document.execCommand( 'copy' );
		document.body.removeChild( textarea );
		return succeeded ? Promise.resolve() : Promise.reject( new Error( 'copy failed' ) );
	} catch ( error ) {
		document.body.removeChild( textarea );
		return Promise.reject( error );
	}
}

/**
 * Wire up all copy buttons inside the given root element.
 *
 * @param {ParentNode} root
 */
function initCopyButtons( root ) {
	root.querySelectorAll( `[${ COPY_ATTRIBUTE }]` ).forEach( ( button ) => {
		button.addEventListener( 'click', () => {
			copyToClipboard( button.getAttribute( COPY_ATTRIBUTE ) ).then(
				() => flashLabel( button, mw.msg( 'qqconnect-manage-copy-done' ) ),
				() => flashLabel( button, mw.msg( 'qqconnect-manage-copy-failed' ) )
			);
		} );
	} );
}

function init() {
	initCopyButtons( document );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', init );
} else {
	init();
}
