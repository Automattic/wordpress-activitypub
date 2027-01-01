<?php
/**
 * Conversation file.
 *
 * @package Activitypub
 */

namespace Activitypub;

/**
 * Reads the conversation an object on another server belongs to.
 *
 * An object points at the rest of its conversation in three ways: `inReplyTo` names what it
 * replies to, `replies` lists what replies to it, and `context` can list all of it (FEP-7888,
 * FEP-2931). Starting from one object, everything those name is fetched and asked the same,
 * until nothing new turns up or a cap is reached.
 *
 * It stores nothing: what the objects become is the caller's decision.
 *
 * @since unreleased
 *
 * @see https://fediverse.codeberg.page/fep/fep/7888/
 * @see https://fediverse.codeberg.page/fep/fep/2931/
 * @see https://docs.joinmastodon.org/spec/activitypub/#replies
 */
class Conversation {

	/**
	 * How many objects one conversation may fetch.
	 *
	 * A thread is published by someone else and can be arbitrarily large. An object that is not
	 * kept costs a request all the same, so the fetches are counted, not the result.
	 *
	 * @var int
	 */
	const MAX_OBJECTS = 100;

	/**
	 * How many collections one conversation may read.
	 *
	 * Every object can name collections of its own, and each of them can have many pages.
	 *
	 * @var int
	 */
	const MAX_COLLECTIONS = 20;

	/**
	 * How many documents of one collection a conversation may read.
	 *
	 * The collection and its pages count, embedded ones too. Together with the other two caps
	 * this bounds the requests of a whole walk: a server decides how many pages a collection has,
	 * and how little each of them lists.
	 *
	 * @var int
	 */
	const MAX_PAGES = 5;

	/**
	 * The properties that name a collection of objects in the same conversation.
	 *
	 * @var string[]
	 */
	const COLLECTIONS = array( 'context', 'replies' );

	/**
	 * Get the conversation an object belongs to.
	 *
	 * Reaching a cap returns what was gathered: a partial conversation is better than none.
	 *
	 * @param string $id The id of the object to start from.
	 *
	 * @return array The ActivityPub objects of the conversation, oldest first and parents before their replies.
	 */
	public static function get( $id ) {
		$objects     = array();
		$seen        = array();
		$queue       = array();
		$fetches     = 0;
		$collections = 0;

		self::enqueue( array( $id ), $queue, $seen );

		while ( $queue && $fetches < self::MAX_OBJECTS ) {
			// Being listed is a claim of whoever lists it; the object is what its own id serves.
			++$fetches;
			$activity_object = Proxy::get( \array_shift( $queue ) );

			if ( ! self::is_trustworthy( $activity_object ) || isset( $objects[ $activity_object['id'] ] ) ) {
				continue;
			}

			$objects[ $activity_object['id'] ] = $activity_object;

			$references = array( $activity_object['inReplyTo'] ?? null );

			foreach ( self::COLLECTIONS as $property ) {
				$collection = $activity_object[ $property ] ?? null;

				// Once more is waiting than can still be fetched, nothing a collection lists is reached.
				if ( ! $collection || $collections >= self::MAX_COLLECTIONS || \count( $queue ) >= self::MAX_OBJECTS - $fetches ) {
					continue;
				}

				// Every object of a conversation names the same context, which is read once.
				$collection_id = object_to_id( $collection );
				if ( $collection_id ) {
					if ( isset( $seen[ $collection_id ] ) ) {
						continue;
					}
					$seen[ $collection_id ] = true;
				}

				++$collections;
				$references = \array_merge( $references, Collection::read( $collection, self::MAX_OBJECTS, self::MAX_PAGES ) );
			}

			self::enqueue( $references, $queue, $seen );
		}

		return self::sort( $objects );
	}

	/**
	 * Add what was named to the objects that are still to fetch.
	 *
	 * Only the id is kept, and only once. That is also what ends a cycle: objects replying to
	 * each other, or a reply listing an ancestor. The walk ends at the site's own content, which
	 * is not requested: it is already here.
	 *
	 * @param array $references The references: URIs, Links or objects.
	 * @param array $queue      The ids that are still to fetch.
	 * @param array $seen       The ids that were added before, keyed by id.
	 *
	 * @return void
	 */
	private static function enqueue( $references, &$queue, &$seen ) {
		foreach ( $references as $reference ) {
			$id = object_to_id( $reference );

			if ( $id && ! isset( $seen[ $id ] ) && ! is_local_url( $id ) ) {
				$seen[ $id ] = true;
				$queue[]     = $id;
			}
		}
	}

	/**
	 * Whether a fetched object may be kept, and followed.
	 *
	 * Nothing here arrived over a signed request: every object was fetched because something else
	 * named it. So each one has to stand on its own under the binding the rest of the plugin
	 * applies: an id belongs to its author's host. An object naming no author cannot be bound at
	 * all, which would make omitting the property the way around the check.
	 *
	 * None of them passed an inbox either, so the blocks an inbox applies are applied here, see
	 * {@see Moderation::object_is_blocked()}.
	 *
	 * @param mixed $activity_object The object, as it was served under its own id.
	 *
	 * @return bool True when the object may be kept.
	 */
	private static function is_trustworthy( $activity_object ) {
		return \is_array( $activity_object )
			&& '' !== string_or_empty( $activity_object['id'] ?? null )
			&& is_same_host( $activity_object['id'], $activity_object['attributedTo'] ?? '' )
			&& ! Moderation::object_is_blocked( $activity_object );
	}

	/**
	 * Put the objects in the order they were created.
	 *
	 * `published` is the stated order, but it is the remote server's claim and a reply may carry a
	 * date older than what it replies to. A reply cannot be filed before its parent, since
	 * `Interactions::add_comment()` resolves `inReplyTo` against what already exists, so the date
	 * sort is followed by a pass that puts every parent before its replies.
	 *
	 * @param array $objects The objects, keyed by id.
	 *
	 * @return array The objects, oldest first.
	 */
	private static function sort( $objects ) {
		// Keys are the ids, and `place()` looks a parent up by one, so they have to survive.
		\uasort(
			$objects,
			static function ( $a, $b ) {
				// Instants, not spellings: `09:00:00+02:00` is an hour before `08:00:00Z`.
				return (int) date_to_timestamp( $a['published'] ?? null ) <=> (int) date_to_timestamp( $b['published'] ?? null );
			}
		);

		$ordered = array();
		$placed  = array();

		foreach ( \array_keys( $objects ) as $id ) {
			self::place( $id, $objects, $ordered, $placed );
		}

		return $ordered;
	}

	/**
	 * Add one object to the ordered list, after whatever it replies to.
	 *
	 * @param string $id      The id of the object to place.
	 * @param array  $objects Every object in the conversation, keyed by id.
	 * @param array  $ordered The objects placed so far.
	 * @param array  $placed  Ids already placed, keyed by id.
	 *
	 * @return void
	 */
	private static function place( $id, $objects, &$ordered, &$placed ) {
		if ( ! isset( $objects[ $id ] ) || isset( $placed[ $id ] ) ) {
			return;
		}

		// Marked before the parent is placed, so a cycle cannot recurse forever.
		$placed[ $id ] = true;

		$parent_id = object_to_id( $objects[ $id ]['inReplyTo'] ?? null );

		if ( $parent_id ) {
			self::place( $parent_id, $objects, $ordered, $placed );
		}

		$ordered[] = $objects[ $id ];
	}
}
