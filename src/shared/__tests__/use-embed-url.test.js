/**
 * @jest-environment jsdom
 */

import { select } from '@wordpress/data';
import { parse } from '@wordpress/blocks';
import { isOnAnotherHost, isSavedUrl } from '../use-embed-url';

// The hook itself needs the editor; the helpers only need the saved content and its blocks.
jest.mock( '@wordpress/block-editor', () => ( {} ) );
jest.mock( '@wordpress/compose', () => ( {} ) );
jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ), { virtual: true } );
jest.mock( '@wordpress/data', () => ( { select: jest.fn(), useDispatch: jest.fn() } ) );
jest.mock( '@wordpress/blocks', () => ( { createBlock: jest.fn(), parse: jest.fn() } ) );

describe( 'isOnAnotherHost', () => {
	const link = 'https://a.example/@user@b.example/1';

	test.each( [
		[ 'an id on another server', 'https://b.example/users/user/statuses/1', link ],
		[ 'an id on a subdomain', 'https://social.a.example/users/user/statuses/1', link ],
		[ 'an id on another port', 'https://a.example:8443/users/user/statuses/1', link ],
	] )( 'is true for %s', ( _label, id, url ) => {
		expect( isOnAnotherHost( id, url ) ).toBe( true );
	} );

	test.each( [
		[ 'an id on the same host', 'https://a.example/users/user/statuses/1', link ],
		[ 'an id without the www of the link', 'https://site.example/?p=123', 'https://www.site.example/hello-world/' ],
		[ 'an id with the www the link lacks', 'https://www.site.example/?p=123', 'https://site.example/hello-world/' ],
		[ 'a host in another case', 'https://A.EXAMPLE/users/user/statuses/1', link ],
		[ 'an id with a username', 'https://b.example@c.example/x', link ],
		[ 'an id with a username and password', 'https://user:pass@b.example/x', link ],
		[ 'an id that is not http(s)', 'ftp://b.example/x', link ],
		[ 'a javascript id', 'javascript:alert(1)', link ],
		[ 'an id that is no URL', 'not a url', link ],
		[ 'an empty id', '', link ],
		[ 'no id', undefined, link ],
		[ 'a null id', null, link ],
		[ 'a link that is no URL', 'https://b.example/users/user/statuses/1', 'not a url' ],
	] )( 'is false for %s', ( _label, id, url ) => {
		expect( isOnAnotherHost( id, url ) ).toBe( false );
	} );
} );

describe( 'isSavedUrl', () => {
	const url = 'https://a.example/@user@b.example/1';
	const block = ( name, attributes = {}, innerBlocks = [] ) => ( { name, attributes, innerBlocks } );
	const withSaved = ( content, blocks = [] ) => {
		select.mockReturnValue( { getCurrentPostAttribute: () => content } );
		parse.mockReturnValue( blocks );
	};

	afterEach( () => {
		jest.resetAllMocks();
	} );

	test.each( [
		[ 'a saved reply block', [ block( 'activitypub/reply', { url } ) ] ],
		[ 'a saved quote block', [ block( 'activitypub/quote', { url } ) ] ],
		[
			'a saved reply block inside another block',
			[ block( 'core/group', {}, [ block( 'activitypub/reply', { url } ) ] ) ],
		],
	] )( 'is true for %s', ( _label, blocks ) => {
		withSaved( '<!-- saved -->', blocks );

		expect( isSavedUrl( url ) ).toBe( true );
	} );

	test.each( [
		[ 'a saved embed of the link', [ block( 'core/embed', { url } ) ] ],
		[ 'a saved reply block with another link', [ block( 'activitypub/reply', { url: 'https://b.example/2' } ) ] ],
		[ 'a post without blocks', [] ],
	] )( 'is false for %s', ( _label, blocks ) => {
		withSaved( '<!-- saved -->', blocks );

		expect( isSavedUrl( url ) ).toBe( false );
	} );

	test( 'is false when the saved content is empty', () => {
		withSaved( '' );

		expect( isSavedUrl( url ) ).toBe( false );
	} );

	test( 'does not parse content that is not a string', () => {
		withSaved( undefined, [ block( 'activitypub/reply', { url } ) ] );

		expect( isSavedUrl( url ) ).toBe( false );
		expect( parse ).not.toHaveBeenCalled();
	} );

	test( 'is false in an editor without the post store', () => {
		select.mockReturnValue( undefined );

		expect( isSavedUrl( url ) ).toBe( false );
	} );
} );
