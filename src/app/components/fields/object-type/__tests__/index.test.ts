/**
 * @jest-environment jsdom
 */

import { objectTypeField } from '../index';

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

// The component pulls in the store and the filter hook, which this field does not need.
jest.mock( '../../../object-types', () => ( {
	objectTypeConfig: { Note: { label: 'Notes & Updates' } },
} ) );

describe( 'objectTypeField', () => {
	/*
	 * Nobody may edit the terms, and core answers the edit context, which core-data asks in by
	 * default, only to who may. Without the view context the filter would have no types.
	 */
	it( 'reads the object types in the view context', async () => {
		mockGetEntityRecords.mockResolvedValue( [ { id: 7, name: 'Note' } ] );

		const elements = await objectTypeField.getElements?.();

		expect( mockGetEntityRecords ).toHaveBeenCalledWith(
			'taxonomy',
			'ap_object_type',
			expect.objectContaining( { context: 'view' } )
		);
		expect( elements ).toEqual( [ { value: 7, label: 'Notes & Updates' } ] );
	} );
} );
