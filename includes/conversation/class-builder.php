<?php
/**
 * Conversation Builder file.
 *
 * @package Activitypub
 */

namespace Activitypub\Conversation;

use Activitypub\Moderation;
use Activitypub\Proxy;

use function Activitypub\date_to_timestamp;
use function Activitypub\is_same_host;
use function Activitypub\object_to_id;

/**
 * Reconstructs the conversation a remote object belongs to.
 *
 * Takes an object id, runs the registered sources over it, and hands back the objects that make up
 * the conversation in the order they were created. It stores nothing: what the objects become,
 * comments on a local post or cached remote posts, is the caller's decision.
 *
 * The entry point is an id rather than an object so that a walk is serialisable, and can therefore
 * be scheduled and re-queued instead of running inside an inbox request.
 *
 * @since unreleased
 */
class Builder {

	/**
	 * How many objects one conversation may yield, and how many candidates it may fetch for that.
	 *
	 * A thread is published by someone else and can be arbitrarily large, so the ceiling belongs
	 * here rather than in the caller. Reaching it returns what was gathered: a partial
	 * conversation is still better than none, and the work is already paid for. Fetches are
	 * counted as well, because a candidate that is not kept costs a request all the same.
	 *
	 * @var int
	 */
	const MAX_OBJECTS = 100;

	/**
	 * The id of the object the conversation is reconstructed from.
	 *
	 * @var string
	 */
	private $object_id;

	/**
	 * Constructor.
	 *
	 * @param string $object_id The id of the object to start from.
	 */
	public function __construct( $object_id ) {
		$this->object_id = $object_id;
	}

	/**
	 * The sources available to a conversation.
	 *
	 * @return Source[] The sources, keyed by name.
	 */
	public static function get_sources() {
		/**
		 * Filters the sources a conversation is reconstructed from.
		 *
		 * Each entry implements {@see Source}. Adding a way of reaching a conversation is a new
		 * entry here rather than a change to the builder.
		 *
		 * @since unreleased
		 *
		 * @param Source[] $sources The sources, keyed by name.
		 */
		$sources = \apply_filters(
			'activitypub_conversation_sources',
			array(
				'context'     => new Context(),
				'replies'     => new Replies(),
				'in_reply_to' => new In_Reply_To(),
			)
		);

		// A filter can return anything, and only a source can be asked.
		return \array_filter(
			(array) $sources,
			static function ( $source ) {
				return $source instanceof Source;
			}
		);
	}

	/**
	 * Reconstruct the conversation.
	 *
	 * @param string[]|null $names Optional. Only run the sources with these names. Default all.
	 *
	 * @return array The ActivityPub objects of the conversation, oldest first.
	 */
	public function build( $names = null ) {
		$activity_object = Proxy::get( $this->object_id );

		if ( ! \is_array( $activity_object ) ) {
			return array();
		}

		$collected = array();
		$this->collect( $activity_object, $collected );

		$sources = self::get_sources();

		if ( \is_array( $names ) ) {
			$sources = \array_intersect_key( $sources, \array_flip( $names ) );
		}

		$fetches = 0;

		foreach ( $sources as $source ) {
			// `$collected` only grows, so once it is full no later source can add to it.
			if ( \count( $collected ) >= self::MAX_OBJECTS || $fetches >= self::MAX_OBJECTS ) {
				break;
			}

			if ( ! $source->supports( $activity_object ) ) {
				continue;
			}

			foreach ( $source->parse( $activity_object ) as $found ) {
				if ( \count( $collected ) >= self::MAX_OBJECTS || $fetches >= self::MAX_OBJECTS ) {
					break;
				}

				$id = object_to_id( $found );
				if ( ! $id || isset( $collected[ $id ] ) ) {
					continue;
				}

				// Collection membership is a claim; use the object served under its own id.
				++$fetches;
				$this->collect( Proxy::get( $id ), $collected );
			}
		}

		return $this->sort( $collected );
	}

	/**
	 * Keep an object, if it is one we may keep and have not already got.
	 *
	 * @param mixed $activity_object The object, as it was served under its own id.
	 * @param array $collected       The objects kept so far, keyed by id.
	 *
	 * @return void
	 */
	private function collect( $activity_object, &$collected ) {
		if ( ! \is_array( $activity_object ) ) {
			return;
		}

		$id = $activity_object['id'] ?? '';

		if ( ! \is_string( $id ) || ! $id || isset( $collected[ $id ] ) || ! $this->is_trustworthy( $activity_object ) ) {
			return;
		}

		$collected[ $id ] = $activity_object;
	}

	/**
	 * Whether an object may be taken at face value.
	 *
	 * Nothing here arrived over a signed request: every object was fetched because something else
	 * named it. Membership of a context is the context owner's claim, and FEP-11dd warns it cannot
	 * be relied upon, so each object has to stand on its own under the binding the rest of the
	 * plugin already applies: an id belongs to its author's host.
	 *
	 * None of them passed an inbox either, so the blocks an inbox applies are applied here, see
	 * {@see Moderation::object_is_blocked()}.
	 *
	 * @param array $activity_object The ActivityPub object.
	 *
	 * @return bool True when the object may be kept.
	 */
	private function is_trustworthy( $activity_object ) {
		// An object naming no author cannot be bound at all, which would make omitting the
		// property the way around this check.
		return is_same_host( $activity_object['id'], $activity_object['attributedTo'] ?? '' ) && ! Moderation::object_is_blocked( $activity_object );
	}

	/**
	 * Put the objects in the order they were created.
	 *
	 * `published` is the stated order, but it is the remote server's claim and a reply may carry a
	 * date older than what it replies to. A parent arriving after its child cannot be filed at all,
	 * since `Interactions::add_comment()` resolves `inReplyTo` against what already exists, so the
	 * date sort is followed by a pass that lifts every parent above its replies.
	 *
	 * @param array $objects The collected objects, keyed by id.
	 *
	 * @return array The objects, oldest first.
	 */
	private function sort( $objects ) {
		// Keys are the ids, and `place()` looks a parent up by one, so they have to survive.
		\uasort(
			$objects,
			function ( $a, $b ) {
				// Instants, not spellings: `09:00:00+02:00` is an hour before `08:00:00Z`.
				return (int) date_to_timestamp( $a['published'] ?? null ) <=> (int) date_to_timestamp( $b['published'] ?? null );
			}
		);

		$ordered = array();
		$placed  = array();

		foreach ( $objects as $id => $activity_object ) {
			$this->place( $id, $objects, $ordered, $placed );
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
	private function place( $id, $objects, &$ordered, &$placed ) {
		if ( ! isset( $objects[ $id ] ) || isset( $placed[ $id ] ) ) {
			return;
		}

		// Marked before the parent is placed, so a cycle cannot recurse forever.
		$placed[ $id ] = true;

		$parent_id = object_to_id( $objects[ $id ]['inReplyTo'] ?? '' );

		if ( $parent_id ) {
			$this->place( $parent_id, $objects, $ordered, $placed );
		}

		$ordered[] = $objects[ $id ];
	}
}
