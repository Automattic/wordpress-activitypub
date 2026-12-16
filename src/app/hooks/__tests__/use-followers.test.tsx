/**
 * @jest-environment jsdom
 */

const mockUseEntityRecords = jest.fn();

jest.mock( '@wordpress/core-data', () => ( {
	useEntityRecords: ( ...args: unknown[] ) => mockUseEntityRecords( ...args ),
} ) );

import { renderHook } from '@testing-library/react';
import { useFollowers } from '../use-followers';

describe( 'useFollowers', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		mockUseEntityRecords.mockReturnValue( {
			records: [],
			hasResolved: true,
			isResolving: false,
			totalItems: 0,
			totalPages: 0,
		} );
	} );

	/*
	 * Nobody may edit a cached actor, and core answers the edit context, which core-data asks in
	 * by default, only with what the user may edit. Without the view context the list is empty.
	 */
	it( 'should read the followers of the user in the view context', () => {
		renderHook( () => useFollowers( { userId: 5 } ) );

		expect( mockUseEntityRecords ).toHaveBeenCalledWith(
			'postType',
			'ap_actor',
			expect.objectContaining( { context: 'view', follower_of: 5 } )
		);
	} );

	it( 'should not fetch without a user', () => {
		const { result } = renderHook( () => useFollowers() );

		expect( mockUseEntityRecords ).toHaveBeenCalledWith( 'postType', 'ap_actor', undefined );
		expect( result.current.followers ).toEqual( [] );
	} );
} );
