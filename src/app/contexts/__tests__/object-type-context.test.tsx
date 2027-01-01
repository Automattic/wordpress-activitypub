/**
 * @jest-environment jsdom
 */

import '@testing-library/jest-dom';
import { render } from '@testing-library/react';
import type { ReactNode } from 'react';
import { ObjectTypeProvider, useObjectType } from '../object-type-context';

const mockGetEntityRecords = jest.fn();
const mockIsResolving = jest.fn();

jest.mock( '@wordpress/data', () => ( {
	useSelect: ( mapSelect: any ) =>
		mapSelect( () => ( {
			getEntityRecords: ( ...args: any[] ) => mockGetEntityRecords( ...args ),
			isResolving: ( ...args: any[] ) => mockIsResolving( ...args ),
		} ) ),
} ) );

jest.mock( '@wordpress/core-data', () => ( {
	store: 'core',
} ) );

const Name = ( { id }: { id: number } ): ReactNode => <span>{ useObjectType().getObjectTypeName( id ) }</span>;

describe( 'ObjectTypeProvider', () => {
	/*
	 * Nobody may edit the terms, and core answers the edit context, which core-data asks in by
	 * default, only to who may. Without the view context no post would show its type.
	 */
	it( 'reads the object types in the view context', () => {
		mockGetEntityRecords.mockReturnValue( [ { id: 7, name: 'Note' } ] );
		mockIsResolving.mockReturnValue( false );

		const { container } = render(
			<ObjectTypeProvider>
				<Name id={ 7 } />
			</ObjectTypeProvider>
		);

		const query = { context: 'view', per_page: -1 };
		expect( mockGetEntityRecords ).toHaveBeenCalledWith( 'taxonomy', 'ap_object_type', query );
		// The resolution is looked up by the same arguments, or the loading state never ends.
		expect( mockIsResolving ).toHaveBeenCalledWith( 'getEntityRecords', [ 'taxonomy', 'ap_object_type', query ] );
		expect( container.textContent ).toBe( 'Note' );
	} );
} );
