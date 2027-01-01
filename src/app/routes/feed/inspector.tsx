/**
 * Feed Post Inspector
 *
 * Detail view for a single feed post in the side panel
 */

/**
 * External dependencies
 */
import type { ReactNode } from 'react';
import type { UseNavigateResult } from '@wordpress/route';

/**
 * WordPress dependencies
 */
import { Button, Spinner, Card, CardBody, CardHeader } from '@wordpress/components';
import { useEntityRecords, store as coreStore } from '@wordpress/core-data';
import { useSelect } from '@wordpress/data';
import type { Term } from '@wordpress/core-data';
import { sprintf, __ } from '@wordpress/i18n';
import { decodeEntities } from '@wordpress/html-entities';
import { safeHTML } from '@wordpress/dom';
import { close } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import Avatar from '../../components/avatar';
import { getRelativeTime, safeUrl } from '../../utils';
import { useTagFilter } from '../../hooks/use-tag-filter';
import { useSearch, useNavigate } from '@wordpress/route';
import type { ActorInfo, Comment, FeedPost } from '../../types';

interface RenderHTMLProps {
	html: string;
}

/*
 * Helper to render server-rendered HTML fields (`title.rendered`, `content.rendered`,
 * `comment.content.rendered`).
 *
 * These values are already sanitised on the server and must be rendered as-is. Do not
 * add an entity-decoding or unescaping pass here: decoding turns text that
 * kses deliberately stored as inert (for example an entity-encoded
 * `&lt;iframe srcdoc="..."&gt;`) back into live markup, and `safeHTML()` only removes
 * `<script>` elements and `on*` attributes, so it does not catch the result.
 * `safeHTML()` is kept purely as defence in depth.
 */
const RenderHTML = ( { html }: RenderHTMLProps ): ReactNode => (
	<div dangerouslySetInnerHTML={ { __html: safeHTML( html ) } } />
);

interface SearchParams {
	postIds?: string[];
}

export default function FeedInspector(): ReactNode {
	const search: SearchParams = useSearch( { strict: false } ) as SearchParams;
	const navigate: UseNavigateResult< string > = useNavigate();
	const id: number | undefined = search.postIds?.[ 0 ] ? Number( search.postIds[ 0 ] ) : undefined;

	// Close inspector by removing postIds from search params
	const onClose: () => void = (): void => {
		void navigate( {
			search: ( ( prev: Record< string, unknown > ): Record< string, unknown > => {
				const { postIds: _, ...rest } = prev as SearchParams;
				return rest;
			} ) as never,
			viewTransition: false,
		} );
	};

	/*
	 * `useEntityRecord()` always asks in the edit context, which core only answers for a post the
	 * user may edit. The view context returns the same fields to everybody who may read the post.
	 */
	const { record: post, isResolving: isLoading } = useSelect(
		( select ): { record: FeedPost | undefined; isResolving: boolean } => {
			const args: [ string, string, number, { context: string } ] = [
				'postType',
				'ap_post',
				id ?? 0,
				{ context: 'view' },
			];

			return {
				record: select( coreStore ).getEntityRecord< FeedPost >( ...args ),
				isResolving: select( coreStore ).isResolving( 'getEntityRecord', args ),
			};
		},
		[ id ]
	);
	const { records: comments, isResolving: isLoadingComments } = useEntityRecords< Comment >( 'root', 'comment', {
		context: 'view',
		post: id ?? 0,
		order: 'asc',
		orderby: 'date',
	} );

	// Fetch tag terms if the post has tags - must be called before early return
	const tagIds: number[] = post?.ap_tag || [];
	const { records: terms } = useEntityRecords< Term >( 'taxonomy', 'ap_tag', {
		context: 'view',
		include: tagIds,
	} );

	// Use the shared tag filter hook - must be called before early return
	const { selectedTagId, updateTagFilter } = useTagFilter();

	// Early return if no id (shouldn't happen due to route config, but handle gracefully)
	if ( ! id ) {
		return null;
	}

	const handleTagClick: ( tagId: number ) => void = ( tagId: number ): void => {
		// Apply filter and close inspector
		updateTagFilter( tagId, { onComplete: onClose } );
	};

	if ( isLoading ) {
		return (
			<div className="activitypub-inspector-loading">
				<Spinner />
			</div>
		);
	}

	if ( ! post ) {
		return <div className="activitypub-inspector-loading">{ __( 'Post not found', 'activitypub' ) }</div>;
	}

	const actor: ActorInfo = post.actor_info;
	const author: string = decodeEntities( actor?.name || __( 'Unknown author', 'activitypub' ) );
	const webfinger: string = actor?.webfinger || '';
	const profileUrl: string = safeUrl( actor?.url || '', '' );
	const postLink: string = post.link || '';
	const relativeTime: string = post.date ? getRelativeTime( post.date ) : '';

	return (
		<div className="activitypub-inspector">
			<Card className="activitypub-inspector-card">
				<CardHeader>
					<div className="activitypub-inspector-header">
						<Avatar item={ post } />
						<div className="activitypub-inspector-author">
							<a
								href={ profileUrl }
								target="_blank"
								rel="noopener noreferrer"
								className="activitypub-inspector-author-name"
							>
								{ author }
							</a>
							<div className="activitypub-inspector-meta">
								{ webfinger && <span className="activitypub-inspector-webfinger">{ webfinger }</span> }
								{ relativeTime && postLink && (
									<>
										<span className="activitypub-inspector-separator">·</span>
										<a
											href={ postLink }
											target="_blank"
											rel="noopener noreferrer"
											className="activitypub-inspector-timestamp"
										>
											{ relativeTime }
										</a>
									</>
								) }
							</div>
						</div>
						<Button
							icon={ close }
							label={ __( 'Close', 'activitypub' ) }
							onClick={ onClose }
							className="activitypub-inspector-close"
						/>
					</div>
				</CardHeader>
				<CardBody>
					{ post.title?.rendered && (
						<h2>
							{ /*
							 * `post_title` is a plain-text field: remote titles are stored via
							 * `Sanitize::text()`, so there is no markup to render. Render it as
							 * a React child, escaped as text, rather than through innerHTML.
							 * `titleField` renders the same value the same way.
							 */ }
							{ decodeEntities( post.title.rendered ) }
						</h2>
					) }
					{ ( post.content?.rendered || post.excerpt?.rendered ) && (
						<RenderHTML html={ post.content?.rendered || post.excerpt?.rendered || '' } />
					) }
					{ terms && terms.length > 0 && (
						<div className="activitypub-inspector-tags">
							{ terms.map( ( term: Term ): ReactNode => (
								<Button
									key={ term.id }
									size="small"
									variant="secondary"
									onClick={ (): void => handleTagClick( term.id ) }
									aria-pressed={ selectedTagId === term.id }
									aria-label={
										/* translators: %s: tag name */
										sprintf( __( 'Filter by tag: %s', 'activitypub' ), term.name )
									}
								>
									#{ term.name }
								</Button>
							) ) }
						</div>
					) }
				</CardBody>
			</Card>

			{ ( isLoadingComments || ( comments && comments.length > 0 ) ) && (
				<Card className="activitypub-inspector-card activitypub-inspector-comments-card">
					<CardHeader>
						{ __( 'Comments', 'activitypub' ) }
						{ comments && comments.length > 0 && ` (${ comments.length })` }
					</CardHeader>
					<CardBody>
						{ isLoadingComments && <Spinner /> }
						{ ! isLoadingComments && comments && comments.length > 0 && (
							<div>
								{ comments.map( ( comment: Comment ): ReactNode => {
									// Use date_gmt for reliable UTC parsing
									const commentDate: string = comment.date_gmt
										? getRelativeTime( comment.date_gmt )
										: '';
									return (
										<div key={ comment.id } className="activitypub-inspector-comment">
											<div className="activitypub-inspector-comment-meta">
												<strong>{ decodeEntities( comment.author_name ) }</strong>
												{ commentDate && (
													<span className="activitypub-inspector-comment-date">
														{ commentDate }
													</span>
												) }
											</div>
											<RenderHTML html={ comment.content.rendered } />
										</div>
									);
								} ) }
							</div>
						) }
						{ ! isLoadingComments && ( ! comments || comments.length === 0 ) && (
							<p>{ __( 'No comments yet.', 'activitypub' ) }</p>
						) }
					</CardBody>
				</Card>
			) }
		</div>
	);
}
