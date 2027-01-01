/**
 * @jest-environment jsdom
 */

import { tagField } from '../index';

jest.mock( '@wordpress/i18n', () => ( {
	__: ( text: string ) => text,
} ) );

const mockGetEntityRecords = jest.fn();

jest.mock( '@wordpress/data', () => ( {
	resolveSelect: () => ( { getEntityRecords: ( ...args: unknown[] ) => mockGetEntityRecords( ...args ) } ),
} ) );

jest.mock( '@wordpress/core-data', () => ( {
	store: 'core',
} ) );

describe( 'tagField', () => {
	/*
	 * Nobody may edit the terms, and core answers the edit context, which core-data asks in by
	 * default, only to who may. Without the view context the filter would have no tags.
	 */
	it( 'reads the tags in the view context', async () => {
		mockGetEntityRecords.mockResolvedValue( [ { id: 3, name: 'fediverse' } ] );

		const elements = await tagField.getElements?.();

		expect( mockGetEntityRecords ).toHaveBeenCalledWith(
			'taxonomy',
			'ap_tag',
			expect.objectContaining( { context: 'view' } )
		);
		expect( elements ).toEqual( [ { value: 3, label: '#fediverse' } ] );
	} );
} );
