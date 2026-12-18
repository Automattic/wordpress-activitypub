<?php
/**
 * Conversation Replies source file.
 *
 * @package Activitypub
 */

namespace Activitypub\Conversation;

use Activitypub\Proxy;

use function Activitypub\is_reference;
use function Activitypub\object_to_id;

/**
 * Reaches a conversation by walking `replies` downward.
 *
 * A `replies` collection lists only the direct replies of one object, so seeing a whole thread
 * means descending into the collection of each reply in turn. That makes this the broadest source
 * in practice, since it is what Mastodon publishes, and the most expensive one: the work grows with
 * the thread rather than with the request.
 *
 * It also only ever sees downward. Anything above the object we started from is out of reach here,
 * which is what {@see In_Reply_To} is for.
 *
 * @since unreleased
 *
 * @see https://docs.joinmastodon.org/spec/activitypub/#replies
 */
class Replies implements Source {

	/**
	 * How many levels of replies to descend.
	 *
	 * A thread is a tree of arbitrary depth published by someone else, so the walk needs a floor
	 * of its own rather than trusting the shape it is handed.
	 *
	 * @var int
	 */
	const MAX_DEPTH = 5;

	/**
	 * How many reply collections one walk may read.
	 *
	 * Depth alone does not bound the work: a single level can name any number of replies, each
	 * with a collection of its own, so without this the remote server decides how many requests
	 * we make.
	 *
	 * @var int
	 */
	const MAX_COLLECTIONS = 20;

	/**
	 * How many replies one walk may read.
	 *
	 * A collection decides how many replies it lists, and a reply that is only named has to be
	 * fetched. Without this the collections are counted, but not the requests for what they list.
	 *
	 * @var int
	 */
	const MAX_REPLIES = 100;

	/**
	 * Whether the object names a replies collection.
	 *
	 * @param array $activity_object The ActivityPub object.
	 *
	 * @return bool True when there are replies to walk.
	 */
	public function supports( $activity_object ) {
		$reference = $activity_object['replies'] ?? null;
		return ! empty( $reference ) && ( \is_string( $reference ) || \is_array( $reference ) );
	}

	/**
	 * Collect the replies below the given object.
	 *
	 * @param array $activity_object The ActivityPub object.
	 *
	 * @return array The ActivityPub objects found below it.
	 */
	public function parse( $activity_object ) {
		$seen   = array();
		$budget = self::MAX_REPLIES;

		return $this->descend( $activity_object, 0, $seen, $budget );
	}

	/**
	 * Read one object's replies, then those of each reply.
	 *
	 * @param array $activity_object The object whose replies to read.
	 * @param int   $depth           How many levels below the starting object this is.
	 * @param array $seen            Visited collections, keyed by URI when available.
	 * @param int   $budget          How many replies the walk may still read.
	 *
	 * @return array The ActivityPub objects found.
	 */
	private function descend( $activity_object, $depth, &$seen, &$budget ) {
		if ( $depth >= self::MAX_DEPTH || \count( $seen ) >= self::MAX_COLLECTIONS || ! $this->supports( $activity_object ) ) {
			return array();
		}

		$collection = $activity_object['replies'];
		$uri        = object_to_id( $collection );

		// A reply naming an ancestor's collection would otherwise walk the thread in circles.
		if ( \is_string( $uri ) && $uri ) {
			if ( isset( $seen[ $uri ] ) ) {
				return array();
			}
			$seen[ $uri ] = true;
		} else {
			// Anonymous embedded collections still consume the collection budget.
			$seen[] = true;
		}

		$found = array();

		foreach ( Collection_Reader::read( $collection ) as $reply ) {
			if ( $budget <= 0 ) {
				break;
			}
			--$budget;

			// A reference names an object, it does not carry the replies of that object.
			if ( is_reference( $reply ) ) {
				$uri = object_to_id( $reply );
				if ( ! \is_string( $uri ) || ! $uri ) {
					continue;
				}
				$reply = Proxy::get( $uri );
			}

			if ( ! \is_array( $reply ) ) {
				continue;
			}

			$found[] = $reply;

			// Appended rather than merged: `array_merge` copies the left side on every item.
			foreach ( $this->descend( $reply, $depth + 1, $seen, $budget ) as $descendant ) {
				$found[] = $descendant;
			}
		}

		return $found;
	}
}
