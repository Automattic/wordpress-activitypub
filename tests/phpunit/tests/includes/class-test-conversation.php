<?php
/**
 * Test file for Conversation.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests;

use Activitypub\Conversation;
use Activitypub\Moderation;

/**
 * Test class for Conversation.
 *
 * @coversDefaultClass \Activitypub\Conversation
 */
class Test_Conversation extends \WP_UnitTestCase {

	use Remote_Object_Stub;

	/**
	 * Serve an object from remote.example and return it.
	 *
	 * @param int   $number The number of the note.
	 * @param array $extra  Optional. Further properties.
	 *
	 * @return array The object.
	 */
	private function note( $number, $extra = array() ) {
		$activity_object = $extra + array(
			'id'           => 'https://remote.example/notes/' . $number,
			'type'         => 'Note',
			'attributedTo' => 'https://remote.example/users/alice',
		);

		$this->documents[ $activity_object['id'] ] = $activity_object;

		return $activity_object;
	}

	/**
	 * The ids of a conversation, in the order it was returned.
	 *
	 * @param string $id The id to start from.
	 *
	 * @return string[] The ids.
	 */
	private function ids( $id ) {
		return \array_column( Conversation::get( $id ), 'id' );
	}

	/**
	 * An object that cannot be fetched has no conversation.
	 *
	 * @covers ::get
	 */
	public function test_returns_nothing_for_an_unreachable_object() {
		$this->assertSame( array(), Conversation::get( 'https://remote.example/notes/404' ) );
		$this->assertSame( array(), Conversation::get( 42 ) );
	}

	/**
	 * An object without anything around it is its own conversation.
	 *
	 * @covers ::get
	 */
	public function test_returns_the_object_itself() {
		$note = $this->note( 1 );

		$this->assertSame( array( $note ), Conversation::get( $note['id'] ) );
	}

	/**
	 * The ancestors are reached through inReplyTo, up to the root.
	 *
	 * @covers ::get
	 */
	public function test_climbs_to_the_root() {
		$root   = $this->note( 1, array( 'published' => '2026-01-01T00:00:00Z' ) );
		$parent = $this->note(
			2,
			array(
				'published' => '2026-01-02T00:00:00Z',
				'inReplyTo' => $root['id'],
			)
		);
		$reply  = $this->note(
			3,
			array(
				'published' => '2026-01-03T00:00:00Z',
				// A parent that is only named is fetched like a URI.
				'inReplyTo' => array(
					'id'   => $parent['id'],
					'type' => 'Note',
				),
			)
		);

		$this->assertSame( array( $root['id'], $parent['id'], $reply['id'] ), $this->ids( $reply['id'] ) );
	}

	/**
	 * The replies are reached through the replies collections, level by level.
	 *
	 * @covers ::get
	 */
	public function test_descends_into_replies_of_replies() {
		$grandchild = $this->note( 3 );
		$child      = $this->note(
			2,
			array(
				'replies' => array(
					'type'  => 'Collection',
					'first' => array(
						'type'  => 'CollectionPage',
						'items' => array( $grandchild['id'] ),
					),
				),
			)
		);
		$root       = $this->note( 1, array( 'replies' => 'https://remote.example/notes/1/replies' ) );

		$this->documents['https://remote.example/notes/1/replies'] = array(
			'id'    => 'https://remote.example/notes/1/replies',
			'type'  => 'Collection',
			'items' => array(
				array(
					'type' => 'Link',
					'href' => $child['id'],
				),
			),
		);

		$this->assertSame( array( $root['id'], $child['id'], $grandchild['id'] ), $this->ids( $root['id'] ) );
	}

	/**
	 * A context collection lists the whole conversation, and is read once.
	 *
	 * @covers ::get
	 */
	public function test_reads_the_context_collection_once() {
		$context = 'https://remote.example/contexts/1';
		$first   = $this->note(
			1,
			array(
				'context'   => $context,
				'published' => '2026-01-01T00:00:00Z',
			)
		);
		$second  = $this->note(
			2,
			array(
				'context'   => $context,
				'published' => '2026-01-02T00:00:00Z',
			)
		);
		$third   = $this->note(
			3,
			array(
				'context'   => $context,
				'published' => '2026-01-03T00:00:00Z',
			)
		);

		$this->documents[ $context ] = array(
			'id'           => $context,
			'type'         => 'OrderedCollection',
			'orderedItems' => array( $first['id'], $second['id'], $third ),
		);

		$this->assertSame( array( $first['id'], $second['id'], $third['id'] ), $this->ids( $second['id'] ) );
		$this->assertSame( array( $second['id'], $context, $first['id'], $third['id'] ), $this->requested );
	}

	/**
	 * A context that does not resolve to a collection lists nothing.
	 *
	 * @covers ::get
	 */
	public function test_ignores_a_context_that_is_not_a_collection() {
		$other = $this->note( 2 );
		$note  = $this->note( 1, array( 'context' => $other['id'] ) );

		$this->assertSame( array( $note['id'] ), $this->ids( $note['id'] ) );
	}

	/**
	 * Objects that name each other do not keep the walk going.
	 *
	 * @covers ::get
	 */
	public function test_stops_on_cycles() {
		$this->note(
			1,
			array(
				'inReplyTo' => 'https://remote.example/notes/2',
				'replies'   => 'https://remote.example/replies',
			)
		);
		$this->note(
			2,
			array(
				'inReplyTo' => 'https://remote.example/notes/1',
				'replies'   => 'https://remote.example/replies',
			)
		);
		$this->documents['https://remote.example/replies'] = array(
			'id'    => 'https://remote.example/replies',
			'type'  => 'Collection',
			'items' => array( 'https://remote.example/notes/1', 'https://remote.example/notes/2' ),
		);

		$this->assertCount( 2, Conversation::get( 'https://remote.example/notes/1' ) );
		$this->assertSame(
			array( 'https://remote.example/notes/1', 'https://remote.example/replies', 'https://remote.example/notes/2' ),
			$this->requested
		);
	}

	/**
	 * An object that is not kept costs a request all the same, so the fetches are counted.
	 *
	 * @covers ::get
	 */
	public function test_does_not_fetch_more_objects_than_the_cap() {
		$items = array();
		for ( $i = 0; $i < Conversation::MAX_OBJECTS + 50; $i++ ) {
			$id      = 'https://remote.example/foreign/' . $i;
			$items[] = $id;

			// None of them is kept: the author is on another host than the object.
			$this->documents[ $id ] = array(
				'id'           => $id,
				'attributedTo' => 'https://other.example/users/eve',
			);
		}

		$note = $this->note(
			1,
			array(
				'replies' => array(
					'type'  => 'Collection',
					'items' => $items,
				),
			)
		);

		$this->assertSame( array( $note['id'] ), $this->ids( $note['id'] ) );
		$this->assertCount( Conversation::MAX_OBJECTS, $this->requested );
	}

	/**
	 * Every object can name a collection of its own, so the collections are counted too.
	 *
	 * @covers ::get
	 */
	public function test_does_not_read_more_collections_than_the_cap() {
		$count = Conversation::MAX_COLLECTIONS + 5;

		for ( $i = 1; $i <= $count; $i++ ) {
			$this->note( $i, array( 'replies' => "https://remote.example/notes/$i/replies" ) );

			$this->documents[ "https://remote.example/notes/$i/replies" ] = array(
				'id'    => "https://remote.example/notes/$i/replies",
				'type'  => 'Collection',
				'items' => array( 'https://remote.example/notes/' . ( $i + 1 ) ),
			);
		}

		// Each collection leads to one more object, until no further collection is read.
		$this->assertCount( Conversation::MAX_COLLECTIONS + 1, Conversation::get( 'https://remote.example/notes/1' ) );
	}

	/**
	 * A collection is only read for its first pages, however many it has.
	 *
	 * @covers ::get
	 */
	public function test_does_not_read_more_pages_than_the_cap() {
		$pages = Conversation::MAX_PAGES + 3;

		for ( $i = 1; $i <= $pages; $i++ ) {
			$this->note( $i + 1 );

			$this->documents[ "https://remote.example/replies?page=$i" ] = array(
				'id'    => "https://remote.example/replies?page=$i",
				'type'  => 'CollectionPage',
				'items' => array( 'https://remote.example/notes/' . ( $i + 1 ) ),
				'next'  => 'https://remote.example/replies?page=' . ( $i + 1 ),
			);
		}

		$note = $this->note( 1, array( 'replies' => 'https://remote.example/replies?page=1' ) );

		// The object itself, and one reply from each page that was read.
		$this->assertCount( 1 + Conversation::MAX_PAGES, Conversation::get( $note['id'] ) );
	}

	/**
	 * A collection cannot put its own content in place of an object from another host.
	 *
	 * @covers ::get
	 */
	public function test_keeps_the_object_served_under_its_own_id() {
		$victim = array(
			'id'           => 'https://victim.example/notes/2',
			'type'         => 'Note',
			'attributedTo' => 'https://victim.example/users/bob',
			'content'      => 'Canonical content.',
		);

		$this->documents[ $victim['id'] ] = $victim;

		$note = $this->note(
			1,
			array(
				'replies' => array(
					'type'  => 'Collection',
					'items' => array( \array_merge( $victim, array( 'content' => 'Forged content.' ) ) ),
				),
			)
		);

		$objects = \array_column( Conversation::get( $note['id'] ), null, 'id' );

		$this->assertSame( 'Canonical content.', $objects[ $victim['id'] ]['content'] );
	}

	/**
	 * An object whose author is on another host, or that names none, is not kept and not followed.
	 *
	 * @covers ::get
	 */
	public function test_drops_objects_that_are_not_bound_to_their_author() {
		$beyond = $this->note( 4 );

		$this->documents['https://remote.example/notes/2'] = array(
			'id'           => 'https://remote.example/notes/2',
			'attributedTo' => 'https://other.example/users/eve',
			'inReplyTo'    => $beyond['id'],
		);
		$this->documents['https://remote.example/notes/3'] = array(
			'id' => 'https://remote.example/notes/3',
		);

		$note = $this->note(
			1,
			array(
				'replies' => array(
					'type'  => 'Collection',
					'items' => array( 'https://remote.example/notes/2', 'https://remote.example/notes/3' ),
				),
			)
		);

		$this->assertSame( array( $note['id'] ), $this->ids( $note['id'] ) );
		$this->assertNotContains( $beyond['id'], $this->requested );
	}

	/**
	 * An object from a domain the site blocks is not kept.
	 *
	 * @covers ::get
	 */
	public function test_drops_an_object_the_site_blocks() {
		Moderation::add_site_block( Moderation::TYPE_DOMAIN, 'blocked.example' );

		$this->documents['https://blocked.example/notes/2'] = array(
			'id'           => 'https://blocked.example/notes/2',
			'attributedTo' => 'https://blocked.example/users/eve',
		);

		$kept = $this->note( 3 );
		$note = $this->note(
			1,
			array(
				'replies' => array(
					'type'  => 'Collection',
					'items' => array( 'https://blocked.example/notes/2', $kept['id'] ),
				),
			)
		);

		$this->assertSame( array( $note['id'], $kept['id'] ), $this->ids( $note['id'] ) );
	}

	/**
	 * A reply to a local post is not kept when the author of that post blocks its actor.
	 *
	 * @covers ::get
	 */
	public function test_drops_a_reply_the_owner_of_the_post_blocks() {
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		$post_id = self::factory()->post->create( array( 'post_author' => $user_id ) );

		// Blocking an actor stores its profile, so serve one.
		$this->documents['https://remote.example/users/eve'] = array(
			'id'                => 'https://remote.example/users/eve',
			'type'              => 'Person',
			'preferredUsername' => 'eve',
			'inbox'             => 'https://remote.example/users/eve/inbox',
		);
		$this->assertTrue( (bool) Moderation::add_user_block( $user_id, Moderation::TYPE_ACTOR, 'https://remote.example/users/eve' ) );

		$blocked = $this->note(
			2,
			array(
				'attributedTo' => 'https://remote.example/users/eve',
				'inReplyTo'    => \get_permalink( $post_id ),
			)
		);
		$note    = $this->note(
			1,
			array(
				'replies' => array(
					'type'  => 'Collection',
					'items' => array( $blocked['id'] ),
				),
			)
		);

		$this->assertSame( array( $note['id'] ), $this->ids( $note['id'] ) );
	}

	/**
	 * The site's own post is not requested and not part of the result.
	 *
	 * @covers ::get
	 */
	public function test_stops_at_the_own_site() {
		$local = \get_permalink( self::factory()->post->create() );
		$reply = $this->note(
			1,
			array(
				'inReplyTo' => $local,
				// A reply takes over the context of the post it replies to.
				'context'   => \home_url( '/?rest_route=/activitypub/1.0/posts/1/context' ),
			)
		);

		$this->assertSame( array( $reply['id'] ), $this->ids( $reply['id'] ) );
		$this->assertSame( array( $reply['id'] ), $this->requested );
		$this->assertSame( array(), Conversation::get( $local ) );
	}

	/**
	 * The order is by instant, not by how a date is spelled.
	 *
	 * @covers ::get
	 */
	public function test_orders_by_instant_rather_than_by_spelling() {
		$earlier = $this->note( 2, array( 'published' => '2026-01-01T09:00:00+02:00' ) );
		$later   = $this->note(
			1,
			array(
				'published' => '2026-01-01T08:00:00Z',
				'replies'   => array(
					'type'  => 'Collection',
					'items' => array( $earlier['id'] ),
				),
			)
		);

		$this->assertSame( array( $earlier['id'], $later['id'] ), $this->ids( $later['id'] ) );
	}

	/**
	 * A reply dated before its parent still comes after it, also when the parent is a media object.
	 *
	 * @covers ::get
	 */
	public function test_places_a_parent_before_its_reply() {
		$parent = array(
			'id'           => 'https://remote.example/videos/1',
			'type'         => 'Video',
			'url'          => 'https://remote.example/files/1.mp4',
			'attributedTo' => 'https://remote.example/users/alice',
			'published'    => '2026-03-01T00:00:00Z',
		);

		$this->documents[ $parent['id'] ] = $parent;

		$reply = $this->note(
			2,
			array(
				'published' => '2026-01-01T00:00:00Z',
				'inReplyTo' => $parent,
			)
		);

		$this->assertSame( array( $parent['id'], $reply['id'] ), $this->ids( $reply['id'] ) );
	}

	/**
	 * A date that is no string does not break the order.
	 *
	 * @covers ::get
	 */
	public function test_ignores_malformed_publication_dates() {
		$dated = $this->note( 2, array( 'published' => '2026-02-01T00:00:00Z' ) );
		$note  = $this->note(
			1,
			array(
				'published' => array( '2026-01-01T00:00:00Z' ),
				'replies'   => array(
					'type'  => 'Collection',
					'items' => array( $dated['id'] ),
				),
			)
		);

		$this->assertSame( array( $note['id'], $dated['id'] ), $this->ids( $note['id'] ) );
	}
}
