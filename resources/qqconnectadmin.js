/**
 * QQConnect Special:QQConnectAdmin client-side script.
 *
 * Registered as ext.QQConnect.admin.scripts and loaded ONLY on the admin
 * management page, because it depends on jquery.suggestions and mediawiki.api.
 * Keeping it in its own module means Special:QQConnect (which only needs the
 * native clipboard helper) never pulls jQuery in.
 *
 * Adds username autocomplete to the binding search box.
 *
 * This intentionally mirrors core's mediawiki.userSuggest (jquery.suggestions
 * + action=query&list=allusers) rather than re-using the module directly:
 * a Codex HTMLForm copies the field's cssclass onto the wrapper <div> as well
 * as the <input>, so core's `$( '.mw-autocomplete-user' ).suggestions()` would
 * also attach a second, broken instance to the wrapper. jquery.suggestions is
 * a maintained core module and is NOT deprecated in MediaWiki 1.47 (only
 * jquery.ui, mediawiki.ui.* and moment are).
 */

/* global $, jQuery, mw */

$( function () {
	const input = document.querySelector( '.qqconnect-admin-search input.qqconnect-admin-search-input' );
	if ( !input ) {
		return;
	}

	const $input = $( input );
	let api = null;

	$input.suggestions( {
		fetch: function ( userInput, response, maxRows ) {
			const node = this[ 0 ];
			api = api || new mw.Api();

			jQuery.data( node, 'request', api.get( {
				formatversion: 2,
				action: 'query',
				list: 'allusers',
				auprefix: userInput,
				aulimit: maxRows
			} ).done( ( data ) => {
				const users = data.query.allusers.map( ( userObj ) => userObj.name );
				response( users );
			} ) );
		},
		cancel: function () {
			const node = this[ 0 ];
			const request = jQuery.data( node, 'request' );

			if ( request ) {
				request.abort();
				jQuery.removeData( node, 'request' );
			}
		}
	} );
} );
