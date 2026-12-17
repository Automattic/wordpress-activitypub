/**
 * @jest-environment jsdom
 */

import '@testing-library/jest-dom';
import { render } from '@testing-library/react';
import { PopularTags } from '../index';

jest.mock( '@wordpress/i18n', () => ( {
	__: ( text: string ) => text,
	sprintf: ( text: string ) => text,
} ) );

jest.mock( '@wordpress/components', () => ( {
	MenuGroup: ( { children }: any ) => <div>{ children }</div>,
	MenuItem: ( { children }: any ) => <button>{ children }</button>,
} ) );

const mockUseEntityRecords = jest.fn();

jest.mock( '@wordpress/core-data', () => ( {
	useEntityRecords: ( ...args: any[] ) => mockUseEntityRecords( ...args ),
} ) );

// Mock use-tag-filter hook to avoid loading @wordpress/views
jest.mock( '../../../hooks/use-tag-filter', () => ( {
	useTagFilter: () => ( { selectedTagId: null, updateTagFilter: jest.fn() } ),
} ) );

describe( 'PopularTags', () => {
	/*
	 * Nobody may edit the terms, and core answers the edit context, which core-data asks in by
	 * default, only to who may. Without the view context the list would stay empty.
	 */
	it( 'reads the tags in the view context', () => {
		mockUseEntityRecords.mockReturnValue( { records: [ { id: 3, name: 'fediverse' } ], isResolving: false } );

		const { container } = render( <PopularTags /> );

		expect( mockUseEntityRecords ).toHaveBeenCalledWith(
			'taxonomy',
			'ap_tag',
			expect.objectContaining( { context: 'view' } )
		);
		expect( container.textContent ).toContain( '#fediverse' );
	} );
} );
