/**
 * QQConnect Special:QQConnectAdmin client-side script.
 *
 * Registers and mounts the search form Vue app (QQConnectSearchForm.vue).
 * The module is declared in extension.json as a CodexModule with the
 * CdxField and CdxLookup Codex components, so ResourceLoader compiles the
 * .vue file and provides the ./codex.js and ./icons.json virtual files.
 */

/* global document, require */

( function () {
	const Vue = require( 'vue' );
	const App = require( './QQConnectSearchForm.vue' );

	const el = document.getElementById( 'qqconnect-admin-search-app' );
	if ( !el ) {
		return;
	}

	const data = el.dataset;

	Vue.createMwApp( App, {
		initialSearch: data.initialSearch || '',
		name: data.name || 'search',
		label: data.label || '',
		placeholder: data.placeholder || '',
		help: data.help || '',
		submitLabel: data.submitLabel || ''
	} ).mount( el );
}() );
