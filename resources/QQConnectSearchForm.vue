<template>
	<cdx-field class="qqconnect-admin-search-field">
		<template #label>
			{{ label }}
		</template>
		<div class="qqconnect-admin-search-input-row">
			<cdx-lookup
				v-model:selected="selected"
				v-model:input-value="inputValue"
				class="qqconnect-admin-search-lookup"
				:name="name"
				:menu-items="menuItems"
				:placeholder="placeholder"
				:start-icon="cdxIconSearch"
				:clearable="true"
				@input="onInput"
			/>
			<button
				type="submit"
				class="cdx-button cdx-button--action-progressive cdx-button--weight-primary qqconnect-admin-search-submit"
			>
				{{ submitLabel }}
			</button>
		</div>
		<template #help-text>
			{{ help }}
		</template>
	</cdx-field>
</template>

<script>
const { defineComponent, ref } = require( 'vue' );
const { CdxField, CdxLookup } = require( './codex.js' );
const { cdxIconSearch } = require( './icons.json' );

/**
 * Search form for Special:QQConnectAdmin.
 *
 * Uses Codex's CdxLookup (the same component core uses for the username
 * lookup in Special:Block's Codex form) so the dropdown looks and behaves
 * like MediaWiki's other user lookup fields. Suggestions come from
 * action=query&list=allusers, like core's mediawiki.userSuggest; the field
 * itself accepts free text, so nickname and UnionID searches still work.
 */
module.exports = exports = defineComponent( {
	name: 'QQConnectSearchForm',
	components: {
		CdxField,
		CdxLookup
	},
	props: {
		initialSearch: { type: String, default: '' },
		name: { type: String, default: 'search' },
		label: { type: String, default: '' },
		placeholder: { type: String, default: '' },
		help: { type: String, default: '' },
		submitLabel: { type: String, default: '' }
	},
	setup( props ) {
		const api = new mw.Api();
		const selected = ref( props.initialSearch || '' );
		const inputValue = ref( props.initialSearch || '' );
		const menuItems = ref( [] );
		let pending = false;

		function fetchResults( searchTerm ) {
			return api.get( {
				action: 'query',
				format: 'json',
				formatversion: 2,
				list: 'allusers',
				aulimit: '10',
				auprefix: searchTerm
			} ).then( ( response ) => response.query );
		}

		function onInput( value ) {
			if ( pending ) {
				pending = false;
				api.abort();
			}

			inputValue.value = value;

			if ( !value ) {
				menuItems.value = [];
				return Promise.resolve();
			}

			pending = true;
			return fetchResults( value )
				.then( ( data ) => {
					pending = false;

					// Ignore responses for a search term the user has moved on from.
					if ( inputValue.value !== value ) {
						return;
					}

					if ( !data.allusers || data.allusers.length === 0 ) {
						menuItems.value = [];
						return;
					}

					menuItems.value = data.allusers.map( ( result ) => ( {
						label: result.name,
						value: result.name
					} ) );
				} )
				.catch( () => {
					pending = false;
					menuItems.value = [];
				} );
		}

		return {
			selected,
			inputValue,
			menuItems,
			onInput,
			cdxIconSearch
		};
	}
} );
</script>
