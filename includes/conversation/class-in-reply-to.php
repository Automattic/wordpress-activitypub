<?php
/**
 * Conversation In_Reply_To source file.
 *
 * @package Activitypub
 */

namespace Activitypub\Conversation;

use Activitypub\Proxy;

use function Activitypub\is_activity_object;
use function Activitypub\is_reference;
use function Activitypub\object_to_id;

/**
 * Reaches a conversation by climbing `inReplyTo` toward its root.
 *
 * The other sources only ever look level with or below the object they are given. This is the one
 * that looks up, which is where the replies made before the conversation reached us live, and it is
 * the cheapest of the three: one request per ancestor, no branching.
 *
 * Every object carries `inReplyTo`, so this works against servers that publish neither a context
 * nor a replies collection.
 *
 * @since unreleased
 */
class In_Reply_To implements Source {

	/**
	 * How many ancestors to climb.
	 *
	 * The chain is published by someone else and nothing bounds its length, so the climb carries
	 * its own floor.
	 *
	 * @var int
	 */
	const MAX_DEPTH = 10;

	/**
	 * Whether the object replies to something.
	 *
	 * @param array $activity_object The ActivityPub object.
	 *
	 * @return bool True when there is an ancestor to climb to.
	 */
	public function supports( $activity_object ) {
		$reference = $activity_object['inReplyTo'] ?? null;
		return ! empty( $reference ) && ( \is_string( $reference ) || \is_array( $reference ) );
	}

	/**
	 * Collect the ancestors of the given object, nearest first.
	 *
	 * @param array $activity_object The ActivityPub object.
	 *
	 * @return array The ActivityPub objects above it.
	 */
	public function parse( $activity_object ) {
		$found = array();
		$seen  = array();
		$depth = 0;

		while ( $this->supports( $activity_object ) && $depth < self::MAX_DEPTH ) {
			$parent = $activity_object['inReplyTo'];
			$uri    = object_to_id( $parent );

			// Objects claiming to reply to each other would otherwise climb forever.
			if ( \is_string( $uri ) && $uri ) {
				if ( isset( $seen[ $uri ] ) ) {
					break;
				}
				$seen[ $uri ] = true;
			}

			/*
			 * Embedded objects can guide the climb; the builder validates collected objects
			 * separately. A parent that is only named does not carry its own `inReplyTo`.
			 */
			if ( is_reference( $parent ) || ! is_activity_object( $parent ) ) {
				if ( ! \is_string( $uri ) || ! $uri ) {
					break;
				}
				$parent = Proxy::get( $uri );
			}

			if ( \is_wp_error( $parent ) || ! \is_array( $parent ) ) {
				break;
			}

			$found[]         = $parent;
			$activity_object = $parent;
			++$depth;
		}

		return $found;
	}
}
