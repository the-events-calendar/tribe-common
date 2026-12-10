/**
 * External dependencies
 */
import { noop, get, inRange } from 'lodash';
import 'whatwg-fetch';

/**
 * Internal dependencies
 */
import { rest } from '@moderntribe/common/utils/globals';
import { types } from '@moderntribe/common/store/middlewares/request';

/**
 * Query parameters the REST API reads to change how it serves a request: the method, the response
 * wrapper, the nonce it checks, and the route itself on plain permalinks. Other names that start
 * with `_`, such as `_embed`, `_fields` and `_locale`, only shape the response and stay allowed.
 *
 * @since 6.14.3
 *
 * @type {Set<string>}
 */
const RESERVED_PARAMETERS = new Set( [ '_method', '_envelope', '_jsonp', '_wpnonce', 'rest_route' ] );

/**
 * Checks whether a path has a `.` or `..` segment, plain or percent-encoded.
 *
 * @since 6.14.3
 *
 * @param {string} pathname The part of the request path before the query string.
 * @return {boolean} Whether the path has a dot segment.
 */
const hasDotSegment = ( pathname ) =>
	pathname.split( /[/\\]/ ).some( ( segment ) => /^(?:\.|%2e){1,2}$/i.test( segment ) );

/**
 * Checks whether a query string sets one of the reserved parameters.
 *
 * Each name is read as PHP reads it: percent-decoded, leading spaces dropped, `.` and spaces
 * turned into `_`, and anything from `[` on ignored when a `]` follows it. Without a `]`, PHP
 * keeps the whole name and turns the `[` into `_` as well. A name that cannot be decoded counts as
 * reserved. So does any name with a NUL byte: PHP cuts the name there, and no request the editor
 * sends needs one, so refusing them all is simpler than reading the name up to the NUL.
 *
 * @since 6.14.3
 *
 * @param {string} query The part of the request path after the first `?`.
 * @return {boolean} Whether the query string has a reserved parameter.
 */
const hasReservedParameter = ( query ) =>
	query.split( '&' ).some( ( pair ) => {
		let name;

		try {
			name = decodeURIComponent( pair.split( '=' )[ 0 ].replace( /\+/g, ' ' ) );
		} catch ( error ) {
			return true;
		}

		if ( name.includes( '\0' ) ) {
			return true;
		}

		name = name.replace( /^ +/, '' );

		const bracket = name.indexOf( '[' );

		if ( bracket !== -1 && name.indexOf( ']', bracket ) !== -1 ) {
			name = name.slice( 0, bracket );
		}

		name = name.replace( /[. []/g, '_' );

		return RESERVED_PARAMETERS.has( name );
	} );

/**
 * Checks whether a request path has a fragment, a dot segment, a reserved query parameter, or a `&`
 * before its query string.
 *
 * Tabs, line breaks and trailing spaces or control characters are removed first, as the URL
 * parser removes them before it reads the path. With plain permalinks the REST base ends in
 * `?rest_route=/`, so the path is itself part of the query string and a `&` in it starts a
 * new parameter.
 *
 * @since 6.14.3
 *
 * @param {string} path The path relative to the REST namespace.
 * @return {boolean} Whether the path is refused.
 */
const isRefusedPath = ( path ) => {
	const normalized = String( path )
		.replace( /[\t\n\r]/g, '' )
		.replace( /[\u0000-\u0020]+$/, '' );

	if ( normalized.includes( '#' ) ) {
		return true;
	}

	const [ pathname, ...query ] = normalized.split( '?' );

	return pathname.includes( '&' ) || hasDotSegment( pathname ) || hasReservedParameter( query.join( '?' ) );
};

export default () => ( next ) => async ( action ) => {
	if ( action.type !== types.WP_REQUEST ) {
		return next( action );
	}

	const { meta = {} } = action;

	const { path = '', params = {} } = meta;

	next( action );

	const { url = '', nonce = {} } = rest();
	const wpRESTNonce = nonce.wp_rest || '';
	const namespaces = rest.namespaces || {};
	const core = namespaces.core || 'wp/v2';
	const BASE = `${ url }${ core }`;

	const actions = {
		start: noop,
		success: noop,
		error: noop,
		none: noop,
		...get( meta, 'actions', {} ),
	};

	if ( path === '' ) {
		actions.none( path );
		return;
	}

	if ( isRefusedPath( path ) ) {
		actions.error( new Error( `Refused a request path that is not allowed: ${ path }` ) );
		return;
	}

	const endpoint = `${ BASE }/${ path }`;

	actions.start( endpoint, params );

	const headers = {
		Accept: 'application/json',
		'Content-Type': 'application/json',
		...get( params, 'headers', {} ),
		'X-WP-Nonce': wpRESTNonce,
	};

	try {
		const response = await fetch( endpoint, {
			...params,
			credentials: 'include',
			headers,
		} );

		const { status } = response;
		// inRange includes 200 but excludes 300 from the range so it's from 200 up to 299
		if ( ! inRange( status, 200, 300 ) ) {
			throw response;
		}
		const body = await response.json();
		actions.success( { body, headers: response.headers } );
		return [ response, body ];
	} catch ( error ) {
		actions.error( error );
		return error;
	}
};
