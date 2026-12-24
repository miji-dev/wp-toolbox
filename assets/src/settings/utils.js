/**
 * Pure helpers of the settings page (no WordPress dependencies, unit tested).
 *
 * Values are always shaped { moduleId: { fieldKey: value } }, locked keys { moduleId: [ fieldKey ] }.
 */

/** @typedef {boolean|number|string|string[]} SettingValue */

const isObject = ( value ) =>
	value !== null && typeof value === 'object' && ! Array.isArray( value );

/**
 * Whether a field matches a search: every word must appear in the texts of the field, its options or its module.
 *
 * @param {Object} module
 * @param {Object} field
 * @param {string} query
 * @return {boolean} match
 */
export function matchesSearch( module, field, query ) {
	const terms = query.toLowerCase().split( /\s+/ ).filter( Boolean );
	const text = [
		module.title,
		field.label,
		field.what,
		field.how,
		field.why,
		field.sideEffects,
		...( field.options ?? [] ).flatMap( ( o ) => [
			o.label,
			o.description,
		] ),
	]
		.filter( Boolean )
		.join( ' ' )
		.toLowerCase();
	return terms.every( ( term ) => text.includes( term ) );
}

/**
 * Value equality; lists are compared regardless of order (multi-select values).
 *
 * @param {SettingValue} a
 * @param {SettingValue} b
 * @return {boolean} equal
 */
export function sameValue( a, b ) {
	if ( Array.isArray( a ) && Array.isArray( b ) ) {
		return (
			a.length === b.length &&
			JSON.stringify( [ ...a ].sort() ) ===
				JSON.stringify( [ ...b ].sort() )
		);
	}
	return a === b;
}

/**
 * @param {Object} draft
 * @param {Object} saved
 * @return {string[]} ids of modules whose draft differs from the saved values
 */
export function changedModules( draft, saved ) {
	return Object.keys( draft ).filter( ( module ) =>
		Object.keys( draft[ module ] ).some(
			( key ) =>
				! sameValue( draft[ module ][ key ], saved[ module ]?.[ key ] )
		)
	);
}

/**
 * What to send on save: only the changes, so values changed meanwhile in another tab or with WP-CLI survive.
 *
 * @param {Object} draft
 * @param {Object} saved
 * @return {Object} changed values
 */
export function changedValues( draft, saved ) {
	return Object.fromEntries(
		changedModules( draft, saved ).map( ( module ) => [
			module,
			Object.fromEntries(
				Object.entries( draft[ module ] ).filter(
					( [ key, value ] ) =>
						! sameValue( value, saved[ module ]?.[ key ] )
				)
			),
		] )
	);
}

const hasEffect = ( field, values ) =>
	! field.onlyWhen || values[ field.onlyWhen.key ] === field.onlyWhen.value;

/**
 * Checks text with a pattern (email addresses). The server checks everything again.
 *
 * @param {Object}       field
 * @param {SettingValue} value
 * @param {Object}       values current values of the module
 * @return {boolean} valid; empty is not when the field depends on another one that is set to use it
 */
export function isValid( field, value, values ) {
	if ( ! field.pattern ) {
		return true;
	}
	if ( value === '' ) {
		return ! field.onlyWhen || ! hasEffect( field, values );
	}
	return (
		typeof value === 'string' && new RegExp( field.pattern ).test( value )
	);
}

/**
 * Whether to show a field: not while it has no effect, unless its value has to be corrected.
 *
 * @param {Object} field
 * @param {Object} values current values of the module
 * @return {boolean} visible
 */
export function isVisible( field, values ) {
	return (
		hasEffect( field, values ) ||
		! isValid( field, values[ field.key ], values )
	);
}

/**
 * @param {Object}   draft
 * @param {Object[]} modules the modules to check
 * @param {Object}   locked
 * @return {Object[]} fields with a value that has to be corrected before saving
 */
export function invalidFields( draft, modules, locked = {} ) {
	return modules.flatMap( ( module ) =>
		module.fields.filter(
			( field ) =>
				! locked[ module.id ]?.includes( field.key ) &&
				! isValid(
					field,
					draft[ module.id ][ field.key ],
					draft[ module.id ]
				)
		)
	);
}

/**
 * Merges values (from an import or a preset) into the draft. Unknown and locked settings are skipped;
 * the values themselves are validated by the server on save.
 *
 * @param {Object}   draft
 * @param {unknown}  incoming
 * @param {Object[]} modules
 * @param {Object}   locked
 * @param {boolean}  sameSite false: from another site, whose image IDs mean other files here
 * @return {{values: Object, applied: number, ignored: string[]}} result
 */
export function mergeValues(
	draft,
	incoming,
	modules,
	locked,
	sameSite = true
) {
	const values = JSON.parse( JSON.stringify( draft ) );
	const ignored = [];
	let applied = 0;

	for ( const [ moduleId, moduleValues ] of Object.entries( incoming ) ) {
		const module = modules.find( ( m ) => m.id === moduleId );
		if ( ! module || ! isObject( moduleValues ) ) {
			ignored.push( moduleId );
			continue;
		}
		for ( const [ key, value ] of Object.entries( moduleValues ) ) {
			const field = module.fields.find( ( f ) => f.key === key );
			const foreignImage =
				! sameSite && field?.type === 'attachment' && value !== 0;
			if (
				! field ||
				foreignImage ||
				locked[ moduleId ]?.includes( key )
			) {
				ignored.push( `${ moduleId }.${ key }` );
				continue;
			}
			values[ moduleId ][ key ] = value;
			applied++;
		}
	}

	return { values, applied, ignored };
}

/**
 * Reads an import file: an export of this page ({ plugin, settings }) or a plain settings object.
 *
 * @param {string} text file contents
 * @return {{settings: Object, site: string|null}} settings and the address of the site they come from, if known
 * @throws {Error} if the file isn't a settings object
 */
export function parseImport( text ) {
	const data = JSON.parse( text );
	const settings =
		isObject( data ) && 'settings' in data ? data.settings : data;
	if ( ! isObject( settings ) ) {
		throw new Error( 'not a settings object' );
	}
	return {
		settings,
		site: typeof data.site === 'string' ? data.site : null,
	};
}

/**
 * Contents of an export file. Locked values are left out: they belong to wp-config.php.
 *
 * @param {Object} values
 * @param {Object} locked
 * @param {string} version plugin version
 * @param {string} site    address of this site
 * @return {Object} payload
 */
export function exportPayload( values, locked, version, site ) {
	const settings = {};
	for ( const [ module, moduleValues ] of Object.entries( values ) ) {
		settings[ module ] = Object.fromEntries(
			Object.entries( moduleValues ).filter(
				( [ key ] ) => ! locked[ module ]?.includes( key )
			)
		);
	}
	return { plugin: 'wp-toolbox', version, site, settings };
}

/**
 * Colour pickers may return #abc, uppercase or with alpha; settings store #rrggbb.
 *
 * @param {unknown} color
 * @return {string} #rrggbb or ''
 */
export function normalizeHex( color ) {
	if ( typeof color !== 'string' ) {
		return '';
	}
	let hex = color.trim().toLowerCase();
	if ( /^#[0-9a-f]{3}$/.test( hex ) ) {
		hex = '#' + [ ...hex.slice( 1 ) ].map( ( c ) => c + c ).join( '' );
	}
	hex = hex.slice( 0, 7 );
	return /^#[0-9a-f]{6}$/.test( hex ) ? hex : '';
}

/**
 * Saved lists can contain values that are no longer offered (a removed post type or role). The server
 * rejects those on save, so they are dropped from the start.
 *
 * @param {Object}   values
 * @param {Object[]} modules
 * @return {Object} copy of values
 */
export function withoutStaleOptions( values, modules ) {
	const result = JSON.parse( JSON.stringify( values ) );
	for ( const module of modules ) {
		for ( const field of module.fields ) {
			const value = result[ module.id ]?.[ field.key ];
			if ( field.type === 'multi' && Array.isArray( value ) ) {
				const known = field.options.map( ( o ) => o.value );
				result[ module.id ][ field.key ] = value.filter( ( v ) =>
					known.includes( v )
				);
			}
		}
	}
	return result;
}

/**
 * @param {Object}   module
 * @param {Object}   current current values of the module
 * @param {string[]} locked  locked keys of the module
 * @return {Object} default values, locked ones unchanged
 */
export function defaultsOf( module, current, locked = [] ) {
	return Object.fromEntries(
		module.fields.map( ( f ) => [
			f.key,
			locked.includes( f.key ) ? current[ f.key ] : f.default,
		] )
	);
}
