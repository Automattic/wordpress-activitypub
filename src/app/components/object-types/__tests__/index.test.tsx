/**
 * @jest-environment jsdom
 */

import '@testing-library/jest-dom';
import { render } from '@testing-library/react';
import { ObjectTypes } from '../index';

jest.mock( '@wordpress/i18n', () => ( {
	__: ( text: string ) => text,
	sprintf: ( text: string ) => text,
} ) );

jest.mock( '@wordpress/components', () => ( {
	Icon: () => null,
	MenuGroup: ( { children }: any ) => <div>{ children }</div>,
	MenuItem: ( { children }: any ) => <button>{ children }</button>,
} ) );

jest.mock( '@wordpress/icons', () => ( {} ) );

const mockUseEntityRecords = jest.fn();

jest.mock( '@wordpress/core-data', () => ( {
	useEntityRecords: ( ...args: any[] ) => mockUseEntityRecords( ...args ),
} ) );

// The active actor is user 5.
jest.mock( '@wordpress/data', () => ( {
	useSelect: ( mapSelect: any ) => mapSelect( () => ( { getActiveActorId: () => 5 } ) ),
} ) );

// Mock the store to avoid loading @wordpress/preferences
jest.mock( '../../../store', () => ( {
	STORE_NAME: 'activitypub/app',
} ) );

// Mock use-object-type-filter hook to avoid loading @wordpress/views
jest.mock( '../../../hooks/use-object-type-filter', () => ( {
	useObjectTypeFilter: () => ( { selectedObjectTypeId: null, updateObjectTypeFilter: jest.fn() } ),
} ) );

describe( 'ObjectTypes', () => {
	/*
	 * Nobody may edit the terms, and core answers the edit context, which core-data asks in by
	 * default, only to who may. Without the view context the list would stay empty.
	 */
	it( 'reads the object types of the active actor in the view context', () => {
		// The filter only shows with more than one type.
		mockUseEntityRecords.mockReturnValue( {
			records: [
				{ id: 7, name: 'Note' },
				{ id: 8, name: 'Article' },
			],
			isResolving: false,
		} );

		const { container } = render( <ObjectTypes /> );

		expect( mockUseEntityRecords ).toHaveBeenCalledWith(
			'taxonomy',
			'ap_object_type',
			expect.objectContaining( { context: 'view', user_id: 5 } )
		);
		expect( container.textContent ).toContain( 'Notes & Updates' );
	} );
} );
