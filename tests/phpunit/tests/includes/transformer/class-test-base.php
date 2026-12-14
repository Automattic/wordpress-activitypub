<?php
/**
 * Test file for Base Transformer.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Transformer;

use Activitypub\Activity\Base_Object;
use Activitypub\Activity\Generic_Object;
use Activitypub\Collection\Actors;
use Activitypub\Tests\Remote_Request_Stub;
use Activitypub\Transformer\Base;
use Activitypub\Transformer\Post;
/**
 * Test class for Base Transformer.
 *
 * @coversDefaultClass \Activitypub\Transformer\Base
 */
class Test_Base extends \WP_UnitTestCase {
	use Remote_Request_Stub;

	/**
	 * Test that false values are properly set in object properties.
	 *
	 * @covers ::transform_object_properties
	 */
	public function test_transform_object_properties_with_false_value() {
		// Create a mock transformer that extends Base and has a method returning false.
		$mock_transformer = new class('test') extends Base {
			/**
			 * Get a property that returns false.
			 *
			 * @return bool Always returns false.
			 */
			public function get_sensitive() {
				return false;
			}

			/**
			 * Public wrapper to test the protected transform_object_properties method.
			 *
			 * @param Base_Object $activity_object The ActivityPub Object.
			 *
			 * @return Base_Object|\WP_Error The transformed ActivityPub Object or WP_Error on failure.
			 */
			public function test_transform_properties( $activity_object ) {
				return $this->transform_object_properties( $activity_object );
			}
		};

		// Create a test object that has 'sensitive' in its var keys.
		$test_object = new class() extends Base_Object {
			/**
			 * Whether the content is sensitive.
			 *
			 * @var bool|null
			 */
			protected $sensitive;

			/**
			 * Override get_object_var_keys to include 'sensitive'.
			 *
			 * @return array The keys of the object vars.
			 */
			public function get_object_var_keys() {
				return array( 'sensitive' );
			}
		};

		// Transform the object.
		$transformed_object = $mock_transformer->test_transform_properties( $test_object );

		// Assert that the sensitive property could be set to false.
		$this->assertFalse( $transformed_object->get_sensitive(), 'The sensitive property should be set to false.' );
	}

	/**
	 * Objects are rendered the way a logged-out visitor sees them.
	 *
	 * Plugins can decide per viewer what `the_content` shows. The object is federated and
	 * served to everyone, so it must not carry what only the logged-in user may see.
	 *
	 * @covers ::transform_object_properties
	 */
	public function test_transform_object_properties_renders_as_visitor() {
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		$post_id = self::factory()->post->create(
			array(
				'post_author'  => $user_id,
				'post_content' => 'Hello',
			)
		);

		$per_viewer = static function ( $content ) {
			return $content . ( \is_user_logged_in() ? ' members only' : ' teaser' );
		};
		\add_filter( 'the_content', $per_viewer );
		\wp_set_current_user( $user_id );

		$object = ( new Post( \get_post( $post_id ) ) )->to_object();

		\remove_filter( 'the_content', $per_viewer );

		$this->assertStringContainsString( 'teaser', $object->get_content() );
		$this->assertStringNotContainsString( 'members only', $object->get_content() );
		$this->assertSame( $user_id, \get_current_user_id(), 'The current user is restored afterwards.' );
	}

	/**
	 * Switching to the visitor and back keeps the kses filters the caller had set up.
	 *
	 * @covers ::transform_object_properties
	 */
	public function test_transform_object_properties_keeps_kses_state() {
		$had_kses = false !== \has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		$user_id  = self::factory()->user->create( array( 'role' => 'author' ) );
		$post_id  = self::factory()->post->create( array( 'post_author' => $user_id ) );

		\wp_set_current_user( $user_id );
		\kses_remove_filters();

		( new Post( \get_post( $post_id ) ) )->to_object();

		$has_kses = false !== \has_filter( 'content_save_pre', 'wp_filter_post_kses' );

		$had_kses ? \kses_init_filters() : \kses_remove_filters();

		$this->assertFalse( $has_kses, 'Filters removed by the caller stay removed.' );
	}

	/**
	 * Test that the audience is set correctly.
	 *
	 * @dataProvider data_provider_set_audience
	 *
	 * @covers ::set_audience
	 *
	 * @param string $content_visibility The content visibility.
	 * @param array  $object_attributes  The object attributes.
	 * @param array  $expected_audience  The expected audience.
	 */
	public function test_set_audience( $content_visibility, $object_attributes, $expected_audience ) {
		$post_id = self::factory()->post->create(
			array(
				'post_title'   => 'Test Post',
				'post_content' => 'Test content that is longer than the note length limit',
			)
		);
		$post    = \get_post( $post_id );

		$function = function ( $response, $url_or_object ) {
			if ( ! str_contains( $url_or_object, 'reply' ) ) {
				return null;
			}

			return array(
				'attributedTo' => $url_or_object,
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $function, 10, 2 );

		$getter_methods = array_map(
			function ( $k ) {
				return 'get_' . $k;
			},
			array_keys( $object_attributes )
		);

		$transformer = $this->getMockBuilder( Post::class )
			->setConstructorArgs( array( $post ) )
			->onlyMethods( $getter_methods )
			->getMock();

		$transformer->set_content_visibility( $content_visibility );

		foreach ( $object_attributes as $key => $value ) {
			$transformer->method( 'get_' . $key )->willReturn( $value );
		}

		$reflection = new \ReflectionObject( $transformer );
		$method     = $reflection->getMethod( 'set_audience' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		$transformed_object = $method->invoke( $transformer, new Generic_Object() );

		$this->assertEquals( $expected_audience['to'], $transformed_object->get_to() );
		$this->assertEquals( $expected_audience['cc'], $transformed_object->get_cc() );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $function );
	}

	/**
	 * Data provider for test_set_audience.
	 *
	 * @return array[]
	 */
	public function data_provider_set_audience() {
		return array(
			array(
				ACTIVITYPUB_CONTENT_VISIBILITY_PUBLIC,
				array(
					'in_reply_to' => 'https://example.com/in-reply-to',
					'mentions'    => array(
						'https://example.com/mentions' => 'https://example.com/mentions',
					),
				),
				array(
					'to' => array(
						'https://www.w3.org/ns/activitystreams#Public',
					),
					'cc' => array(
						'https://example.com/mentions',
						'https://example.com/in-reply-to',
					),
				),
			),
			array(
				ACTIVITYPUB_CONTENT_VISIBILITY_PUBLIC,
				array(
					'in_reply_to' => 'https://example.com/in-reply-to',
					'mentions'    => array(
						'https://example.com/mentions' => 'https://example.com/mentions',
					),
				),
				array(
					'to' => array(
						'https://www.w3.org/ns/activitystreams#Public',
					),
					'cc' => array(
						'https://example.com/mentions',
						'https://example.com/in-reply-to',
					),
				),
			),
			array(
				ACTIVITYPUB_CONTENT_VISIBILITY_QUIET_PUBLIC,
				array(
					'in_reply_to' => 'https://example.com/in-reply-to',
					'mentions'    => array(
						'https://example.com/mentions' => 'https://example.com/mentions',
					),
				),
				array(
					'cc' => array(
						'https://www.w3.org/ns/activitystreams#Public',
					),
					'to' => array(
						'https://example.com/mentions',
						'https://example.com/in-reply-to',
					),
				),
			),
			array(
				ACTIVITYPUB_CONTENT_VISIBILITY_PRIVATE,
				array(
					'in_reply_to' => 'https://example.com/in-reply-to',
					'mentions'    => array(
						'https://example.com/mentions' => 'https://example.com/mentions',
					),
				),
				array(
					'to' => array(
						'https://example.com/mentions',
						'https://example.com/in-reply-to',
					),
					'cc' => null,
				),
			),
		);
	}

	/**
	 * A reply or quote target that leads back to the site is not fetched from it, and other targets still resolve.
	 *
	 * @covers ::set_audience
	 */
	public function test_set_audience_does_not_fetch_the_site_through_a_reference() {
		$back   = 'https://example.com/notes/back';
		$remote = 'https://example.net/notes/1';

		$this->stub_remote_requests();
		$this->responses[ $remote ] = array(
			'id'           => $remote,
			'type'         => 'Note',
			'attributedTo' => 'https://example.net/users/alice',
		);
		$redirect                   = $this->redirect( $back, \home_url( '/' ) );

		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		$post_id = self::factory()->post->create(
			array(
				'post_author'  => $user_id,
				'post_content' => \sprintf( '<!-- wp:activitypub/reply {"url":"%1$s"} /--><!-- wp:activitypub/quote {"url":"%2$s"} /-->', $back, $remote ),
			)
		);

		( new Post( \get_post( $post_id ) ) )->to_object();
		$cc = ( new Post( \get_post( $post_id ) ) )->to_object()->get_cc();

		\remove_filter( 'pre_http_request', $redirect, 11 );
		$this->unstub_remote_requests();

		// Following the redirect to the site would count as a third request.
		$this->assertSame( 2, $this->requests, 'Each target is requested once, and the site never.' );
		$this->assertContains( 'https://example.net/users/alice', $cc, 'A target on another host still resolves.' );
	}

	/**
	 * The author of a reply target on the own site is addressed without building the target.
	 *
	 * @covers ::set_audience
	 */
	public function test_set_audience_reads_the_author_of_a_local_reference() {
		$author_id = self::factory()->user->create( array( 'role' => 'author' ) );
		$target_id = self::factory()->post->create( array( 'post_author' => $author_id ) );
		$draft_id  = self::factory()->post->create(
			array(
				'post_author' => $author_id,
				'post_status' => 'draft',
			)
		);
		$reply     = static function ( $url ) {
			return self::factory()->post->create(
				array(
					'post_author'  => self::factory()->user->create( array( 'role' => 'author' ) ),
					'post_content' => \sprintf( '<!-- wp:activitypub/reply {"url":"%s"} /-->', $url ),
				)
			);
		};

		$built = array();
		$watch = static function ( $value, $name, $item ) use ( &$built ) {
			$built[] = $item instanceof \WP_Post ? $item->ID : null;

			return $value;
		};
		\add_filter( 'activitypub_transform_set', $watch, 10, 3 );
		$this->stub_remote_requests();

		$cc         = ( new Post( \get_post( $reply( \get_permalink( $target_id ) ) ) ) )->to_object()->get_cc();
		$to_a_draft = ( new Post( \get_post( $reply( \home_url( '/?p=' . $draft_id ) ) ) ) )->to_object()->get_cc();

		$this->unstub_remote_requests();
		\remove_filter( 'activitypub_transform_set', $watch, 10 );

		$author = Actors::get_by_id( $author_id )->get_id();

		$this->assertContains( $author, $cc );
		$this->assertNotContains( $author, $to_a_draft, 'A target that is not public names no author.' );
		$this->assertNotContains( $target_id, $built, 'The target is not transformed.' );
		$this->assertSame( 0, $this->requests );
	}
}
