import { useState, useEffect, useRef, useCallback } from '@wordpress/element';
import { Popover, Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { useOptions } from '../shared/use-options';

/**
 * Map reaction type keys to action button labels.
 */
const ACTION_LABELS = {
	like: __( 'Like', 'activitypub' ),
	likes: __( 'Like', 'activitypub' ),
	repost: __( 'Repost', 'activitypub' ),
	reposts: __( 'Repost', 'activitypub' ),
	quote: __( 'Quote', 'activitypub' ),
	quotes: __( 'Quote', 'activitypub' ),
};

/**
 * A component that renders a row of user avatars for a given set of reactions.
 *
 * @param {Object} props              Component props.
 * @param {Array}  props.reactions    Array of reaction objects.
 * @param {string} props.displayStyle The display style ('facepile' or 'compact').
 * @return {JSX.Element}           The rendered component.
 */
const FacepileRow = ( { reactions, displayStyle } ) => {
	const { defaultAvatarUrl } = useOptions();

	if ( displayStyle === 'compact' ) {
		return null;
	}

	return (
		<ul className="reaction-avatars">
			{ reactions.map( ( reaction, index ) => {
				const classes = [ 'reaction-avatar' ].filter( Boolean ).join( ' ' );
				const avatar = reaction.avatar || defaultAvatarUrl;

				return (
					<li key={ index }>
						<a href={ reaction.url } target="_blank" rel="noopener noreferrer">
							<img
								src={ avatar }
								alt={ reaction.name }
								className={ classes }
								width="32"
								height="32"
								onError={ ( e ) => {
									if ( e.target.getAttribute( 'src' ) !== defaultAvatarUrl ) {
										e.target.src = defaultAvatarUrl;
									}
								} }
							/>
						</a>
					</li>
				);
			} ) }
		</ul>
	);
};

/**
 * A component that renders a dropdown list of reactions.
 *
 * @param {Object} props              Component props.
 * @param {Array}  props.reactions    Array of reaction objects.
 * @param {string} props.displayStyle The display style ('facepile' or 'compact').
 * @return {JSX.Element} The rendered component.
 */
const ReactionList = ( { reactions, displayStyle } ) => {
	const { defaultAvatarUrl } = useOptions();

	return (
		<ul className="reactions-list">
			{ reactions.map( ( reaction, index ) => {
				const avatar = reaction.avatar || defaultAvatarUrl;
				return (
					<li key={ index } className="reaction-item">
						<a href={ reaction.url } className="reaction-item" target="_blank" rel="noopener noreferrer">
							{ displayStyle === 'facepile' && (
								<img
									src={ avatar }
									alt={ reaction.name }
									width="32"
									height="32"
									onError={ ( e ) => {
										if ( e.target.getAttribute( 'src' ) !== defaultAvatarUrl ) {
											e.target.src = defaultAvatarUrl;
										}
									} }
								/>
							) }
							<span className="reaction-name">{ reaction.name }</span>
						</a>
					</li>
				);
			} ) }
		</ul>
	);
};

/**
 * A component that renders a reaction group with facepile and dropdown.
 *
 * @param {Object}  props              Component props.
 * @param {Array}   props.items        Array of reaction objects.
 * @param {string}  props.label        Label for the reaction group.
 * @param {string}  props.displayStyle The display style ('facepile' or 'compact').
 * @param {boolean} props.showActions  Whether to show the action button.
 * @param {string}  props.actionLabel  Label for the action button.
 * @param {string}  props.singular     Singular label of the reaction type, shown in place of a missing action button.
 * @return {JSX.Element}              The rendered component.
 */
const ReactionGroup = ( { items, label, displayStyle, showActions, actionLabel, singular } ) => {
	const [ isOpen, setIsOpen ] = useState( false );
	const [ buttonRef, setButtonRef ] = useState( null );
	const containerRef = useRef( null );

	const visibleItems = items.slice( 0, 20 );

	return (
		<div className="reaction-group" ref={ containerRef }>
			{ showActions && actionLabel && (
				<button className="reaction-action-button wp-element-button" type="button" disabled>
					{ actionLabel }
				</button>
			) }
			{ showActions && ! actionLabel && singular && (
				<span className="reaction-action-placeholder" aria-hidden="true">
					{ singular }
				</span>
			) }
			<div className="reaction-summary">
				<FacepileRow reactions={ visibleItems } displayStyle={ displayStyle } />
				<Button
					ref={ setButtonRef }
					className="reaction-label is-link"
					onClick={ () => setIsOpen( ! isOpen ) }
					aria-expanded={ isOpen }
				>
					{ label }
				</Button>
			</div>
			{ isOpen && buttonRef && (
				<Popover anchor={ buttonRef } onClose={ () => setIsOpen( false ) } className="activitypub-popover">
					<ReactionList reactions={ items } displayStyle={ displayStyle } />
				</Popover>
			) }
		</div>
	);
};

/**
 * The Reactions component.
 *
 * @param {Object}  props                   Component props.
 * @param {?number} props.postId            The Post ID.
 * @param {?Object} props.reactions         Optional reactions data.
 * @param {?Object} props.fallbackReactions Optional fallback reactions data to use if no real reactions are found.
 * @param {string}  props.displayStyle      The display style ('facepile' or 'summary').
 * @param {boolean} props.showActions       Whether to show action buttons.
 * @return {?JSX.Element}                  The rendered component.
 */
export function Reactions( {
	postId = null,
	reactions: providedReactions = null,
	fallbackReactions = null,
	displayStyle = 'facepile',
	showActions = false,
} ) {
	const { namespace } = useOptions();
	const [ reactions, setReactions ] = useState( providedReactions );
	const [ loading, setLoading ] = useState( ! providedReactions );

	const onError = useCallback( () => {
		// On error, use fallback reactions if provided
		if ( fallbackReactions ) {
			setReactions( fallbackReactions );
		}
		setLoading( false );
	}, [ fallbackReactions ] );

	useEffect( () => {
		if ( providedReactions ) {
			setReactions( providedReactions );
			setLoading( false );
			return;
		}

		// if no postId is provided, or it's not a number (Site Editor), return early.
		if ( ! postId || typeof postId !== 'number' ) {
			onError();
			return;
		}

		setLoading( true );
		apiFetch( {
			path: `/${ namespace }/posts/${ postId }/reactions`,
		} )
			.then( ( response ) => {
				// Check if the response has any actual reactions
				const hasReactions = Object.values( response ).some( ( group ) => group.items?.length > 0 );

				// If there are no real reactions and fallback is provided, use the fallback.
				if ( ! hasReactions && fallbackReactions ) {
					setReactions( fallbackReactions );
				} else {
					setReactions( response );
				}
				setLoading( false );
			} )
			.catch( onError );
	}, [ postId, providedReactions, fallbackReactions, namespace, onError ] );

	if ( loading ) {
		return null;
	}

	// Return null if there are no reactions
	if ( ! reactions || ! Object.values( reactions ).some( ( group ) => group.items?.length > 0 ) ) {
		return null;
	}

	return (
		<div className="activitypub-reactions">
			{ Object.entries( reactions ).map( ( [ key, group ] ) => {
				if ( ! group.items?.length ) {
					return null;
				}

				return (
					<ReactionGroup
						key={ key }
						items={ group.items }
						label={ group.label }
						displayStyle={ displayStyle }
						showActions={ showActions }
						actionLabel={ ACTION_LABELS[ key ] }
						singular={ group.singular }
					/>
				);
			} ) }
		</div>
	);
}

// Export for testing
export { FacepileRow };
