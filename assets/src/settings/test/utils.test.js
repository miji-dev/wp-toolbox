import { describe, expect, it } from 'vitest';
import {
	matchesSearch,
	sameValue,
	changedModules,
	mergeValues,
	parseImport,
	exportPayload,
	normalizeHex,
	withoutStaleOptions,
	defaultsOf,
	changedValues,
	isValid,
	isVisible,
	invalidFields,
} from '../utils';

const modules = [
	{
		id: 'comments',
		title: 'Comments',
		fields: [
			{
				key: 'disable',
				type: 'bool',
				label: 'Disable comments',
				what: 'Turns off comments everywhere.',
				why: 'Spam.',
				sideEffects: null,
				default: false,
			},
		],
	},
	{
		id: 'media',
		title: 'Media',
		fields: [
			{
				key: 'quality',
				type: 'int',
				label: 'Image quality',
				what: 'JPEG quality.',
				why: null,
				sideEffects: 'Only new uploads.',
				default: 82,
			},
			{
				key: 'roles',
				type: 'multi',
				label: 'SVG roles',
				what: 'Who may upload.',
				why: null,
				sideEffects: null,
				default: [],
				options: [
					{ value: 'a', label: 'A' },
					{ value: 'b', label: 'B' },
				],
			},
		],
	},
];
const [ comments, media ] = modules;

describe( 'matchesSearch', () => {
	it( 'matches every term, in any text of the field or its module', () => {
		expect( matchesSearch( comments, comments.fields[ 0 ], 'spam' ) ).toBe(
			true
		);
		expect( matchesSearch( media, media.fields[ 0 ], 'MEDIA new' ) ).toBe(
			true
		);
		expect( matchesSearch( media, media.fields[ 0 ], 'jpeg spam' ) ).toBe(
			false
		);
	} );

	it( 'finds the options of a list and their explanations', () => {
		const field = {
			...media.fields[ 1 ],
			options: [
				{ value: 'a', label: 'Events and News', description: 'Feed' },
				{ value: 'b', label: 'Other' },
			],
		};
		expect( matchesSearch( media, field, 'events' ) ).toBe( true );
		expect( matchesSearch( media, field, 'feed' ) ).toBe( true );
		expect( matchesSearch( media, field, 'undefined' ) ).toBe( false );
	} );

	it( 'does not find words that only arise where two texts meet', () => {
		// label "Image quality" is followed by "JPEG quality."
		expect( matchesSearch( media, media.fields[ 0 ], 'qualityjpeg' ) ).toBe(
			false
		);
		expect( matchesSearch( comments, comments.fields[ 0 ], 'null' ) ).toBe(
			false
		);
		expect(
			matchesSearch( comments, comments.fields[ 0 ], 'undefined' )
		).toBe( false );
	} );

	it( 'finds nothing extra for a field without options', () => {
		expect(
			matchesSearch( comments, comments.fields[ 0 ], 'stryker' )
		).toBe( false );
	} );

	it( 'treats an empty query as a match', () => {
		expect( matchesSearch( comments, comments.fields[ 0 ], '   ' ) ).toBe(
			true
		);
	} );
} );

describe( 'sameValue', () => {
	it( 'ignores the order of lists', () => {
		expect( sameValue( [ 'a', 'b' ], [ 'b', 'a' ] ) ).toBe( true );
		expect( sameValue( [ 'a' ], [ 'a', 'b' ] ) ).toBe( false );
		expect( sameValue( 82, 82 ) ).toBe( true );
		expect( sameValue( 82, '82' ) ).toBe( false );
	} );

	it( 'tells lists of the same length and lists from other values apart', () => {
		expect( sameValue( [ 'a', 'b' ], [ 'a', 'c' ] ) ).toBe( false );
		expect( sameValue( [ 'a' ], 'a' ) ).toBe( false );
		expect( sameValue( 'a', [ 'a' ] ) ).toBe( false );
		expect( sameValue( [], '' ) ).toBe( false );
	} );
} );

describe( 'changedModules', () => {
	it( 'lists modules with at least one different value', () => {
		const saved = {
			comments: { disable: false },
			media: { quality: 82, roles: [ 'a', 'b' ] },
		};
		const draft = {
			comments: { disable: true },
			media: { quality: 82, roles: [ 'b', 'a' ] },
		};

		expect( changedModules( draft, saved ) ).toEqual( [ 'comments' ] );
	} );
} );

describe( 'changedValues', () => {
	it( 'contains only what changed, so other tabs and WP-CLI are not overwritten', () => {
		const saved = {
			comments: { disable: false },
			media: { quality: 82, roles: [ 'a', 'b' ] },
		};
		const draft = {
			comments: { disable: false },
			media: { quality: 70, roles: [ 'b', 'a' ] },
		};

		expect( changedValues( draft, saved ) ).toEqual( {
			media: { quality: 70 },
		} );
		expect( changedValues( saved, saved ) ).toEqual( {} );
	} );

	it( 'contains everything of a module without saved values', () => {
		const draft = { comments: { disable: true } };
		expect( changedModules( draft, {} ) ).toEqual( [ 'comments' ] );
		expect( changedValues( draft, {} ) ).toEqual( draft );
	} );
} );

describe( 'fields that depend on another one', () => {
	const mail = {
		id: 'environment',
		fields: [
			{ key: 'mail', type: 'choice', label: 'Emails' },
			{
				key: 'to',
				type: 'text',
				label: 'Redirect to',
				pattern: '^([a-z]+@[a-z.]+)?$',
				onlyWhen: { key: 'mail', value: 'redirect' },
			},
		],
	};
	const [ choice, to ] = mail.fields;
	const invalid = ( values ) =>
		invalidFields( { environment: values }, [ mail ] ).map(
			( f ) => f.key
		);

	it( 'are shown only while they have an effect', () => {
		expect( isVisible( choice, { mail: 'send', to: '' } ) ).toBe( true );
		expect( isVisible( to, { mail: 'send', to: '' } ) ).toBe( false );
		expect( isVisible( to, { mail: 'send', to: 'a@b.c' } ) ).toBe( false );
		expect( isVisible( to, { mail: 'redirect', to: '' } ) ).toBe( true );
	} );

	it( 'stay visible with an invalid value, which could not be saved', () => {
		expect( isVisible( to, { mail: 'send', to: 'nope' } ) ).toBe( true );
	} );

	it( 'need a value as soon as they have an effect', () => {
		expect( invalid( { mail: 'redirect', to: '' } ) ).toEqual( [ 'to' ] );
		expect( invalid( { mail: 'redirect', to: 'nope' } ) ).toEqual( [
			'to',
		] );
		expect( invalid( { mail: 'redirect', to: 'a@b.c' } ) ).toEqual( [] );
		expect( invalid( { mail: 'send', to: '' } ) ).toEqual( [] );
		expect( invalid( { mail: 'send', to: 'nope' } ) ).toEqual( [ 'to' ] );
	} );

	it( 'does not complain about values set in wp-config.php', () => {
		expect(
			invalidFields(
				{ environment: { mail: 'redirect', to: '' } },
				[ mail ],
				{ environment: [ 'to' ] }
			)
		).toEqual( [] );
	} );

	it( 'leaves fields without a pattern to the server', () => {
		expect( isValid( choice, 5, {} ) ).toBe( true );
		expect( isValid( to, 5, { mail: 'redirect' } ) ).toBe( false );
		const digits = { key: 'digits', pattern: '^[0-9]+$' };
		expect( isValid( digits, '5', {} ) ).toBe( true );
		expect( isValid( digits, 5, {} ) ).toBe( false );
	} );
} );

describe( 'mergeValues', () => {
	const draft = {
		comments: { disable: false },
		media: { quality: 82, roles: [] },
	};

	it( 'applies known values and reports the rest', () => {
		const result = mergeValues(
			draft,
			{
				comments: { disable: true, nope: 1 },
				other: { x: 1 },
				media: 'x',
			},
			modules,
			{}
		);

		expect( result.values.comments.disable ).toBe( true );
		expect( result.applied ).toBe( 1 );
		expect( result.ignored ).toEqual( [
			'comments.nope',
			'other',
			'media',
		] );
		expect( draft.comments.disable ).toBe( false );
	} );

	it( 'never changes locked values', () => {
		const result = mergeValues(
			draft,
			{ media: { quality: 50 } },
			modules,
			{ media: [ 'quality' ] }
		);

		expect( result.values.media.quality ).toBe( 82 );
		expect( result.ignored ).toEqual( [ 'media.quality' ] );
	} );
} );

describe( 'mergeValues with broken input', () => {
	it( 'skips a module whose values are null', () => {
		const result = mergeValues(
			{ comments: { disable: false } },
			{ comments: null },
			modules,
			{}
		);
		expect( result.values ).toEqual( { comments: { disable: false } } );
		expect( result.ignored ).toEqual( [ 'comments' ] );
	} );
} );

describe( 'importing images', () => {
	const login = [
		{ id: 'login', fields: [ { key: 'image', type: 'attachment' } ] },
	];
	const merge = ( image, sameSite ) =>
		mergeValues(
			{ login: { image: 3 } },
			{ login: { image } },
			login,
			{},
			sameSite
		);

	it( 'keeps the image from an export of the same site', () => {
		expect( merge( 7, true ).values.login.image ).toBe( 7 );
	} );

	it( 'skips the image of another site: the number means another file here', () => {
		const result = merge( 7, false );
		expect( result.values.login.image ).toBe( 3 );
		expect( result.ignored ).toEqual( [ 'login.image' ] );
		expect( merge( 0, false ).values.login.image ).toBe( 0 );
	} );

	it( 'treats values as from the same site unless told otherwise', () => {
		expect( merge( 7, undefined ).values.login.image ).toBe( 7 );
	} );

	it( 'takes everything but images from another site, and survives unknown keys', () => {
		const result = mergeValues(
			{ media: { quality: 82 } },
			{ media: { quality: 50, nope: 1 } },
			modules,
			{},
			false
		);
		expect( result.values.media ).toEqual( { quality: 50 } );
		expect( result.ignored ).toEqual( [ 'media.nope' ] );
	} );
} );

describe( 'parseImport', () => {
	it( 'accepts an export file and a plain settings object', () => {
		expect(
			parseImport(
				'{"plugin":"wp-toolbox","settings":{"comments":{"disable":true}}}'
			)
		).toEqual( { settings: { comments: { disable: true } }, site: null } );
		expect( parseImport( '{"comments":{"disable":true}}' ) ).toEqual( {
			settings: { comments: { disable: true } },
			site: null,
		} );
	} );

	it( 'rejects anything else', () => {
		expect( () => parseImport( 'nope' ) ).toThrow();
		expect( () => parseImport( '[1,2]' ) ).toThrow(
			'not a settings object'
		);
		expect( () => parseImport( 'null' ) ).toThrow(
			'not a settings object'
		);
		expect( () =>
			parseImport( '{"plugin":"wp-toolbox","settings":[]}' )
		).toThrow();
	} );
} );

describe( 'exportPayload', () => {
	it( 'contains everything but locked values, which belong to wp-config.php', () => {
		const payload = exportPayload(
			{ comments: { disable: true }, media: { quality: 70, roles: [] } },
			{ comments: [ 'disable' ] },
			'4.0.0',
			'https://example.org'
		);

		expect( payload ).toEqual( {
			plugin: 'wp-toolbox',
			version: '4.0.0',
			site: 'https://example.org',
			settings: { comments: {}, media: { quality: 70, roles: [] } },
		} );
		expect( parseImport( JSON.stringify( payload ) ) ).toEqual( {
			settings: payload.settings,
			site: 'https://example.org',
		} );
	} );
} );

describe( 'normalizeHex', () => {
	it( 'returns #rrggbb in lowercase, or empty for anything else', () => {
		expect( normalizeHex( '#1A2B3C' ) ).toBe( '#1a2b3c' );
		expect( normalizeHex( '#abc' ) ).toBe( '#aabbcc' );
		expect( normalizeHex( '#1a2b3cff' ) ).toBe( '#1a2b3c' );
		expect( normalizeHex( 'red' ) ).toBe( '' );
		expect( normalizeHex( undefined ) ).toBe( '' );
		expect( normalizeHex( ' #abc ' ) ).toBe( '#aabbcc' );
		expect( normalizeHex( 'x#abc' ) ).toBe( '' );
		expect( normalizeHex( 'x#1a2b3c' ) ).toBe( '' );
		expect( normalizeHex( '#abcd' ) ).toBe( '' );
		expect( normalizeHex( '#1a2b3' ) ).toBe( '' );
	} );
} );

describe( 'withoutStaleOptions', () => {
	it( 'drops list values that are no longer options (e.g. a removed post type)', () => {
		const values = {
			comments: { disable: true },
			media: { quality: 82, roles: [ 'a', 'gone' ] },
		};

		expect( withoutStaleOptions( values, modules ).media.roles ).toEqual( [
			'a',
		] );
		expect( values.media.roles ).toEqual( [ 'a', 'gone' ] );
	} );
} );

describe( 'withoutStaleOptions with unusual values', () => {
	it( 'leaves lists of other fields and modules without values alone', () => {
		const text = [
			{ id: 'x', fields: [ { key: 'list', type: 'text' } ] },
			media,
		];
		expect( withoutStaleOptions( { x: { list: [ 'a' ] } }, text ) ).toEqual(
			{ x: { list: [ 'a' ] } }
		);
		expect( withoutStaleOptions( { media: {} }, modules ) ).toEqual( {
			media: {},
		} );
	} );
} );

describe( 'defaultsOf', () => {
	it( 'returns the defaults of a module, keeping locked values', () => {
		expect(
			defaultsOf( media, { quality: 50, roles: [ 'a' ] }, [ 'quality' ] )
		).toEqual( { quality: 50, roles: [] } );
		expect( defaultsOf( media, { quality: 50, roles: [ 'a' ] } ) ).toEqual(
			{ quality: 82, roles: [] }
		);
	} );
} );
