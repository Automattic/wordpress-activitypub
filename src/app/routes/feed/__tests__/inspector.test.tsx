/**
 * @jest-environment jsdom
 */

import '@testing-library/jest-dom';
import { render, screen, fireEvent } from '@testing-library/react';
import FeedInspector from '../inspector';
import { SettingsProvider } from '../../../contexts/settings-context';
import type { AppSettings, Comment, FeedPost } from '../../../types';

// Mock router hooks
const mockNavigate = jest.fn();
let mockSearchParams: { postIds?: string[] } = { postIds: [ '1' ] };

jest.mock( '@wordpress/route', () => ( {
	useSearch: () => mockSearchParams,
	useNavigate: () => mockNavigate,
} ) );

// Mock WordPress dependencies
jest.mock( '@wordpress/i18n', () => ( {
	__: ( text: string ) => text,
	sprintf: ( format: string, ...args: any[] ) => {
		let result = format;
		args.forEach( ( arg ) => {
			result = result.replace( /%s/, String( arg ) );
		} );
		return result;
	},
} ) );

/*
 * `@wordpress/html-entities` and `@wordpress/dom` are deliberately NOT mocked. These tests
 * pin that `rendered` fields reach `innerHTML` through the real `safeHTML()` and are never
 * decoded on the way; stubbing either one, as this file used to, makes them pass whether or
 * not the behaviour is correct.
 */

jest.mock( '@wordpress/components', () => ( {
	Button: ( { children, onClick, href, variant, size, label, ...props }: any ) => (
		<button onClick={ onClick } data-href={ href } data-variant={ variant } data-size={ size } { ...props }>
			{ label || children }
		</button>
	),
	Spinner: () => <div data-testid="spinner">Loading...</div>,
	Card: ( { children, className }: any ) => <div className={ className }>{ children }</div>,
	CardBody: ( { children }: any ) => <div className="card-body">{ children }</div>,
	CardHeader: ( { children }: any ) => <div className="card-header">{ children }</div>,
} ) );

jest.mock( '../../../components/page', () => ( {
	Page: ( { children, actions }: any ) => (
		<div data-testid="page">
			<div className="page-actions">{ actions }</div>
			{ children }
		</div>
	),
} ) );

const mockPost: FeedPost = {
	author: 0,
	comment_status: '',
	date_gmt: '',
	guid: { rendered: '' },
	modified: '',
	modified_gmt: '',
	ping_status: '',
	slug: '',
	status: '',
	type: '',
	id: 1,
	date: '2024-01-15T12:00:00',
	actor_info: {
		name: 'John Doe',
		icon: 'https://example.com/avatar.jpg',
		url: 'https://example.com/actor/johndoe',
		username: 'johndoe',
		webfinger: 'johndoe@example.com',
		identifier: 'https://example.com/actor/johndoe',
	},
	title: { rendered: 'Test Post Title' },
	content: { rendered: '<p>Test post content</p>' },
	excerpt: { rendered: '<p>Test excerpt</p>' },
	link: 'https://example.com/post/1',
};

const mockComments: Comment[] = [
	{
		id: 1,
		post: 1,
		author_name: 'Commenter One',
		content: { rendered: '<p>First comment</p>' },
		date: '2024-01-15T13:00:00',
		parent: 0,
		author: 0,
		author_url: '',
		author_avatar_urls: {},
		date_gmt: '',
		link: '',
		status: '',
		type: '',
	},
	{
		id: 2,
		post: 1,
		author_name: 'Commenter Two',
		content: { rendered: '<p>Second comment</p>' },
		date: '2024-01-15T14:00:00',
		parent: 0,
		author: 0,
		author_url: '',
		author_avatar_urls: {},
		date_gmt: '',
		link: '',
		status: '',
		type: '',
	},
];

const mockSettings: AppSettings = {
	namespace: 'activitypub/v1',
};

// Mock @wordpress/core-data
const mockUseEntityRecord = jest.fn();
const mockUseEntityRecords = jest.fn();

jest.mock( '@wordpress/core-data', () => ( {
	store: 'core',
	useEntityRecords: ( ...args: any[] ) => mockUseEntityRecords( ...args ),
} ) );

// Mock @wordpress/data: the inspector reads the post with `useSelect()`, and the callback runs so its arguments can be checked.
const mockGetEntityRecord = jest.fn();

jest.mock( '@wordpress/data', () => ( {
	useSelect: ( mapSelect: any ) =>
		mapSelect( () => ( {
			getEntityRecord: ( ...args: any[] ) => {
				mockGetEntityRecord( ...args );
				return mockUseEntityRecord().record;
			},
			isResolving: () => mockUseEntityRecord().isResolving,
		} ) ),
} ) );

// Mock the store to avoid loading @wordpress/preferences
jest.mock( '../../../store', () => ( {
	STORE_NAME: 'activitypub/app',
} ) );

// Mock use-tag-filter hook to avoid loading @wordpress/views
const mockUpdateTagFilter = jest.fn();
jest.mock( '../../../hooks/use-tag-filter', () => ( {
	useTagFilter: () => ( {
		selectedTagId: null,
		updateTagFilter: mockUpdateTagFilter,
	} ),
} ) );

describe( 'FeedInspector', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		// Reset mock search params to default
		mockSearchParams = { postIds: [ '1' ] };
	} );

	const renderInspector = ( postId: number = 1 ) => {
		// Set the selected post in mock search params
		mockSearchParams = { postIds: [ String( postId ) ] };
		return render(
			<SettingsProvider settings={ mockSettings }>
				<FeedInspector />
			</SettingsProvider>
		);
	};

	/*
	 * Nobody may edit a cached post, and core answers the edit context, which core-data asks in
	 * by default, only with what the user may edit. Without the view context nothing loads.
	 */
	it( 'should read the post, its comments and its tags in the view context', () => {
		mockUseEntityRecord.mockReturnValue( { record: null, isResolving: true } );
		mockUseEntityRecords.mockReturnValue( { records: [], isResolving: false } );

		renderInspector( 1 );

		expect( mockGetEntityRecord ).toHaveBeenCalledWith( 'postType', 'ap_post', 1, { context: 'view' } );
		expect( mockUseEntityRecords ).toHaveBeenCalledWith(
			'root',
			'comment',
			expect.objectContaining( { context: 'view', post: 1 } )
		);
		expect( mockUseEntityRecords ).toHaveBeenCalledWith(
			'taxonomy',
			'ap_tag',
			expect.objectContaining( { context: 'view' } )
		);
	} );

	describe( 'Loading States', () => {
		it( 'should show spinner while loading post', () => {
			mockUseEntityRecord.mockReturnValue( {
				record: null,
				isResolving: true,
			} );
			mockUseEntityRecords.mockReturnValue( {
				records: [],
				isResolving: false,
			} );

			renderInspector();

			expect( screen.getByTestId( 'spinner' ) ).toBeInTheDocument();
		} );

		it( 'should show error message when post not found', () => {
			mockUseEntityRecord.mockReturnValue( {
				record: null,
				isResolving: false,
			} );
			mockUseEntityRecords.mockReturnValue( {
				records: [],
				isResolving: false,
			} );

			renderInspector();

			expect( screen.getByText( 'Post not found' ) ).toBeInTheDocument();
		} );
	} );

	describe( 'Avatar Display', () => {
		beforeEach( () => {
			mockUseEntityRecords.mockReturnValue( {
				records: [],
				isResolving: false,
			} );
		} );

		it( 'should display avatar with actor icon when available', () => {
			mockUseEntityRecord.mockReturnValue( {
				record: mockPost,
				isResolving: false,
			} );

			renderInspector();

			const avatar = screen.getByAltText( 'John Doe' ) as HTMLImageElement;
			expect( avatar ).toBeInTheDocument();
			expect( avatar.src ).toBe( 'https://example.com/avatar.jpg' );
		} );

		it( 'should use default avatar when actor icon is missing', () => {
			const postWithoutIcon = {
				...mockPost,
				actor_info: {
					name: 'John Doe',
					icon: undefined,
				},
			};

			mockUseEntityRecord.mockReturnValue( {
				record: postWithoutIcon,
				isResolving: false,
			} );

			renderInspector();

			const avatar = screen.getByAltText( 'John Doe' ) as HTMLImageElement;
			expect( avatar ).toBeInTheDocument();
			// Avatar should be rendered even without icon (will use default or fallback)
			expect( avatar.src ).toBeTruthy();
		} );

		it( 'should use default avatar when actor_info is missing', () => {
			const postWithoutActorInfo = {
				...mockPost,
				actor_info: undefined,
			};

			mockUseEntityRecord.mockReturnValue( {
				record: postWithoutActorInfo,
				isResolving: false,
			} );

			renderInspector();

			const avatar = screen.getByRole( 'presentation' ) as HTMLImageElement;
			expect( avatar ).toBeInTheDocument();
			// Avatar should be rendered even without actor_info (will use default or fallback)
			expect( avatar.src ).toContain( 'data:image/svg+xml' );
		} );

		it( 'should fallback to default avatar on image load error', () => {
			mockUseEntityRecord.mockReturnValue( {
				record: mockPost,
				isResolving: false,
			} );

			renderInspector();

			const avatar = screen.getByAltText( 'John Doe' ) as HTMLImageElement;
			expect( avatar.src ).toBe( 'https://example.com/avatar.jpg' );

			// Simulate image load error
			fireEvent.error( avatar );

			expect( avatar.src ).toContain( 'data:image/svg+xml' );
		} );

		it( 'should have correct CSS class on avatar', () => {
			mockUseEntityRecord.mockReturnValue( {
				record: mockPost,
				isResolving: false,
			} );

			renderInspector();

			const avatar = screen.getByAltText( 'John Doe' );
			expect( avatar ).toHaveClass( 'activitypub-avatar' );
		} );
	} );

	describe( 'Post Content', () => {
		beforeEach( () => {
			mockUseEntityRecord.mockReturnValue( {
				record: mockPost,
				isResolving: false,
			} );
			mockUseEntityRecords.mockReturnValue( {
				records: [],
				isResolving: false,
			} );
		} );

		it( 'should display author name', () => {
			renderInspector();

			expect( screen.getByText( 'John Doe' ) ).toBeInTheDocument();
		} );

		it( 'should display unknown author when actor_info is missing', () => {
			mockUseEntityRecord.mockReturnValue( {
				record: { ...mockPost, actor_info: undefined },
				isResolving: false,
			} );

			renderInspector();

			expect( screen.getByText( 'Unknown author' ) ).toBeInTheDocument();
		} );

		it( 'should display post date', () => {
			renderInspector();

			// Check for formatted date - can be "1/15/2024" or "January 15, 2024" depending on locale
			expect( screen.getByText( /(1\/15\/2024|January 15, 2024)/i ) ).toBeInTheDocument();
		} );

		it( 'should display post title', () => {
			renderInspector();

			expect( screen.getByText( 'Test Post Title' ) ).toBeInTheDocument();
		} );

		it( 'should display post content', () => {
			renderInspector();

			expect( screen.getByText( 'Test post content' ) ).toBeInTheDocument();
		} );

		/*
		 * `title.rendered`, `content.rendered` and `comment.content.rendered` are all
		 * server-sanitised. A remote actor can still get an entity-encoded payload past
		 * kses as inert text, so the inspector must render these values
		 * without decoding them first.
		 */
		it( 'should not revive an entity-encoded iframe srcdoc payload in the content', () => {
			mockUseEntityRecord.mockReturnValue( {
				record: {
					...mockPost,
					content: {
						rendered:
							'<p>&lt;iframe srcdoc="&amp;lt;script&amp;gt;alert(1)&amp;lt;/script&amp;gt;"&gt;&lt;/iframe&gt;</p>',
					},
				},
				isResolving: false,
			} );

			const { container } = renderInspector();

			expect( container.querySelector( 'iframe' ) ).toBeNull();
		} );

		it( 'should not revive an entity-encoded payload in the title', () => {
			mockUseEntityRecord.mockReturnValue( {
				record: {
					...mockPost,
					title: {
						rendered:
							'&lt;iframe srcdoc="&amp;lt;script&amp;gt;alert(1)&amp;lt;/script&amp;gt;"&gt;&lt;/iframe&gt;',
					},
				},
				isResolving: false,
			} );

			const { container } = renderInspector();

			expect( container.querySelector( 'iframe' ) ).toBeNull();
		} );

		/*
		 * The renderer used to run `html.replace( /\\(.)/g, '$1' )` before rendering. That
		 * is a second unescaping pass feeding `dangerouslySetInnerHTML`, so it is gone;
		 * backslashes now render literally, as they are stored.
		 */
		it( 'should not unescape backslash sequences in the content', () => {
			mockUseEntityRecord.mockReturnValue( {
				record: { ...mockPost, content: { rendered: '<p>Hello \\! world</p>' } },
				isResolving: false,
			} );

			const { container } = renderInspector();

			expect( container.textContent ).toContain( 'Hello \\! world' );
		} );

		it( 'links the timestamp to the original post, opening in a new tab', () => {
			const { container } = renderInspector();

			const link = container.querySelector( 'a.activitypub-inspector-timestamp' );

			expect( link ).toBeInTheDocument();
			expect( link ).toHaveAttribute( 'href', mockPost.link );
			expect( link ).toHaveAttribute( 'target', '_blank' );
			expect( link?.getAttribute( 'rel' ) ).toContain( 'noopener' );
		} );
	} );

	describe( 'Comments Section', () => {
		beforeEach( () => {
			mockUseEntityRecord.mockReturnValue( {
				record: mockPost,
				isResolving: false,
			} );
		} );

		it( 'should display comments header with count', () => {
			mockUseEntityRecords.mockReturnValue( {
				records: mockComments,
				isResolving: false,
			} );

			renderInspector();

			expect( screen.getByText( /Comments/ ) ).toBeInTheDocument();
			expect( screen.getByText( /\(2\)/ ) ).toBeInTheDocument();
		} );

		it( 'should display all comments', () => {
			mockUseEntityRecords.mockReturnValue( {
				records: mockComments,
				isResolving: false,
			} );

			renderInspector();

			expect( screen.getByText( 'Commenter One' ) ).toBeInTheDocument();
			expect( screen.getByText( 'First comment' ) ).toBeInTheDocument();
			expect( screen.getByText( 'Commenter Two' ) ).toBeInTheDocument();
			expect( screen.getByText( 'Second comment' ) ).toBeInTheDocument();
		} );

		it( 'should not revive an entity-encoded payload in a comment', () => {
			mockUseEntityRecords.mockReturnValue( {
				records: [
					{
						...mockComments[ 0 ],
						content: {
							rendered:
								'<p>&lt;iframe srcdoc="&amp;lt;script&amp;gt;alert(1)&amp;lt;/script&amp;gt;"&gt;&lt;/iframe&gt;</p>',
						},
					},
				],
				isResolving: false,
			} );

			const { container } = renderInspector();

			expect( container.querySelector( 'iframe' ) ).toBeNull();
		} );

		it( 'should show no comments message when empty array returned', () => {
			// When comments is empty array, the comments section is still shown
			// but with "No comments yet." message inside
			mockUseEntityRecords.mockReturnValue( {
				records: [],
				isResolving: false,
			} );

			renderInspector();

			// Comments section should not be rendered at all when there are no comments
			// and not loading (based on line 104 of inspector.tsx)
			expect( screen.queryByText( 'Comments' ) ).not.toBeInTheDocument();
			expect( screen.queryByText( 'No comments yet.' ) ).not.toBeInTheDocument();
		} );

		it( 'should show spinner while loading comments', () => {
			mockUseEntityRecords.mockReturnValue( {
				records: null,
				isResolving: true,
			} );

			renderInspector();

			// Should have spinner in comments section
			const spinners = screen.getAllByTestId( 'spinner' );
			expect( spinners.length ).toBeGreaterThan( 0 );
		} );

		it( 'should not show comments section when no comments and not loading', () => {
			mockUseEntityRecords.mockReturnValue( {
				records: null,
				isResolving: false,
			} );

			renderInspector();

			expect( screen.queryByText( 'Comments' ) ).not.toBeInTheDocument();
		} );
	} );

	describe( 'Close Button', () => {
		beforeEach( () => {
			mockUseEntityRecord.mockReturnValue( {
				record: mockPost,
				isResolving: false,
			} );
			mockUseEntityRecords.mockReturnValue( {
				records: [],
				isResolving: false,
			} );
		} );

		it( 'should display close button', () => {
			renderInspector();

			expect( screen.getByText( 'Close' ) ).toBeInTheDocument();
		} );

		it( 'should navigate to remove postIds when close button is clicked', () => {
			renderInspector();

			const closeButton = screen.getByText( 'Close' );
			fireEvent.click( closeButton );

			expect( mockNavigate ).toHaveBeenCalledTimes( 1 );
			expect( mockNavigate ).toHaveBeenCalledWith( {
				search: expect.any( Function ),
				viewTransition: false,
			} );

			// Verify the search function removes postIds
			const navigateCall = mockNavigate.mock.calls[ 0 ][ 0 ];
			const searchFn = navigateCall.search;
			const result = searchFn( { postIds: [ '1' ], otherParam: 'value' } );
			expect( result ).toEqual( { otherParam: 'value' } );
			expect( result.postIds ).toBeUndefined();
		} );
	} );
} );
