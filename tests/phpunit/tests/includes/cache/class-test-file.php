<?php
/**
 * File Cache Test Class
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Cache;

use Activitypub\Cache\Avatar;
use Activitypub\Cache\Comment_Media;
use Activitypub\Cache\Emoji;
use Activitypub\Cache\File;
use Activitypub\Cache\Media;
use Activitypub\Tests\Cache_Directory_Stream;
use Activitypub\Tests\Image_Download_Stub;
use Activitypub\Tests\Remote_Request_Stub;
use WP_UnitTestCase;

/**
 * Test class for the abstract File cache.
 *
 * Uses Avatar as a concrete implementation to test shared functionality
 * since the File class is abstract.
 */
class Test_File extends WP_UnitTestCase {
	use Image_Download_Stub;
	use Remote_Request_Stub;

	/**
	 * Start every test like a new request: with the full download time and nothing queued.
	 */
	public function set_up() {
		parent::set_up();

		$this->set_download_time( 0.0 );
		$this->start_request();
	}

	/**
	 * Leave the full download time and an empty queue to the tests that follow.
	 */
	public function tear_down() {
		$this->set_download_time( 0.0 );
		$this->start_request();
		\wp_unschedule_hook( File::QUEUE_HOOK );

		parent::tear_down();
	}

	/**
	 * Forget what this request queued, as a new request would.
	 */
	private function start_request() {
		$property = new \ReflectionProperty( File::class, 'queued' );
		$property->setAccessible( true );
		$property->setValue( null, 0 );
	}

	/**
	 * Set the time the downloads of this request have taken.
	 *
	 * @param float $seconds The seconds.
	 */
	private function set_download_time( $seconds ) {
		$property = new \ReflectionProperty( File::class, 'download_time' );
		$property->setAccessible( true );
		$property->setValue( null, $seconds );
	}

	/**
	 * The downloads of a request share one time limit, for every cache type a URL is rendered with.
	 * A download gets only the time that is left. Files past the limit keep their remote URL without
	 * being remembered as failed, so a later request downloads them. So does a file whose download
	 * ran out of the time that was left.
	 *
	 * @covers \Activitypub\Cache\File::get_or_cache
	 * @covers \Activitypub\Cache\File::download_and_validate
	 */
	public function test_downloads_share_a_time_limit() {
		$entities = array(
			Avatar::class        => 'https://remote.example/users/alice',
			Media::class         => self::factory()->post->create(),
			Comment_Media::class => self::factory()->comment->create(),
			Emoji::class         => null,
		);

		$timeouts = array();
		$delay    = 0;
		$slow     = static function ( $pre, $args ) use ( &$timeouts, &$delay ) {
			$timeouts[] = $args['timeout'];
			\usleep( $delay );

			return new \WP_Error( 'http_request_failed', 'The remote host timed out.' );
		};

		\add_filter( 'activitypub_cache_is_safe_url', '__return_true' );
		\add_filter( 'pre_http_request', $slow, 10, 2 );

		foreach ( $entities as $cache => $entity_id ) {
			$timeouts = array();
			$urls     = array();
			for ( $i = 0; $i < 20; $i++ ) {
				$urls[] = \sprintf( 'https://slow.example/%s/%d.png', $cache::get_type(), $i );
			}

			// Enough time is left for one download, which takes it.
			$delay = 100000;
			$this->set_download_time( File::DOWNLOAD_TIME_LIMIT - File::MIN_DOWNLOAD_TIME - 0.05 );
			foreach ( $urls as $url ) {
				$this->assertSame( $url, \apply_filters( 'activitypub_remote_media_url', $url, $cache::get_context(), $entity_id, array() ), $cache );
			}

			$this->assertCount( 1, $timeouts, $cache );
			$this->assertEqualsWithDelta( File::MIN_DOWNLOAD_TIME + 0.05, $timeouts[0], 0.001, $cache );

			// The download that ran out of the time left is not remembered as failed either.
			$delay = 0;
			$this->set_download_time( 0.0 );
			$timeouts = array();
			foreach ( $urls as $url ) {
				\apply_filters( 'activitypub_remote_media_url', $url, $cache::get_context(), $entity_id, array() );
			}
			$this->assertCount( 20, $timeouts, $cache );
		}

		\remove_filter( 'pre_http_request', $slow );
		\remove_filter( 'activitypub_cache_is_safe_url', '__return_true' );
	}

	/**
	 * A request with time left caches its files, and the first download gets the whole limit.
	 *
	 * @covers \Activitypub\Cache\File::get_or_cache
	 */
	public function test_downloads_within_the_time_limit_are_cached() {
		$post_id = self::factory()->post->create();
		$url     = 'https://example.com/within-limit.jpg';
		$timeout = null;
		$respond = static function ( $pre, $args ) use ( &$timeout ) {
			$timeout = $args['timeout'];
			\copy( AP_TESTS_DIR . '/data/assets/test.jpg', $args['filename'] );

			return array(
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'headers'  => array(),
				'body'     => '',
			);
		};

		// Post IDs repeat between runs, so a copy left by an earlier run must not answer for the download.
		Media::invalidate_entity( $post_id );
		\add_filter( 'activitypub_cache_is_safe_url', '__return_true' );
		\add_filter( 'pre_http_request', $respond, 10, 2 );
		$cached = Media::get_or_cache( $url, $post_id );
		\remove_filter( 'pre_http_request', $respond );
		\remove_filter( 'activitypub_cache_is_safe_url', '__return_true' );
		$stored = Media::get( $url, $post_id );
		Media::invalidate_entity( $post_id );

		$this->assertIsString( $cached );
		$this->assertSame( $cached, $stored );
		$this->assertGreaterThan( File::DOWNLOAD_TIME_LIMIT - File::MIN_DOWNLOAD_TIME, $timeout );
		$this->assertLessThanOrEqual( File::DOWNLOAD_TIME_LIMIT, $timeout );
	}

	/**
	 * A redirect gets only the time that is left of its download, not the full timeout again.
	 *
	 * @covers \Activitypub\Cache\File::download_and_validate
	 */
	public function test_redirects_share_the_time_of_their_download() {
		$timeouts  = array();
		$transport = static function ( $pre, $args, $url ) use ( &$timeouts ) {
			// Follow two redirects the way Requests does: it fires its hook, then requests again with the options.
			$location = $url;
			$headers  = array();
			$data     = array();
			$options  = array( 'timeout' => $args['timeout'] );
			for ( $i = 0; $i < 2; $i++ ) {
				\usleep( 100000 );
				\do_action_ref_array( 'requests-requests.before_redirect', array( &$location, &$headers, &$data, &$options, null ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- The core hook for Requests.
				$timeouts[] = $options['timeout'];
			}

			return new \WP_Error( 'http_request_failed', 'Stopped by the test.' );
		};

		\add_filter( 'activitypub_cache_is_safe_url', '__return_true' );
		\add_filter( 'pre_http_request', $transport, 10, 3 );
		Avatar::cache( 'https://redirect.example/avatar.jpg', 'https://remote.example/users/alice' );
		\remove_filter( 'pre_http_request', $transport );
		\remove_filter( 'activitypub_cache_is_safe_url', '__return_true' );

		$this->assertCount( 2, $timeouts );
		$this->assertLessThanOrEqual( File::DOWNLOAD_TIME_LIMIT - 0.1, $timeouts[0] );
		$this->assertLessThanOrEqual( $timeouts[0] - 0.1, $timeouts[1] );
		$this->assertFalse( \has_action( 'requests-requests.before_redirect' ) );
	}

	/**
	 * A stale copy is still served when the time of the request is used up.
	 *
	 * @covers \Activitypub\Cache\File::get_or_cache
	 */
	public function test_stale_copy_is_kept_past_the_time_limit() {
		$post_id  = self::factory()->post->create();
		$url      = 'https://example.com/stale.jpg';
		$download = static function () {
			return self::image_download();
		};

		\add_filter( 'activitypub_pre_download_url', $download );
		$cached = Avatar::get_or_cache( $url, $post_id );
		\remove_filter( 'activitypub_pre_download_url', $download );

		$file = Avatar::get_storage_paths( $post_id )['basedir'] . '/' . \basename( $cached );
		\touch( $file, \time() - HOUR_IN_SECONDS ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
		\clearstatcache();

		$this->set_download_time( File::DOWNLOAD_TIME_LIMIT );
		$this->stub_remote_requests();
		$result = Avatar::get_or_cache( $url, $post_id, array( 'updated' => \gmdate( 'c', \time() - MINUTE_IN_SECONDS ) ) );
		$this->unstub_remote_requests();

		Avatar::invalidate_entity( $post_id );

		$this->assertSame( $cached, $result );
		$this->assertSame( 0, $this->requests );
	}

	/**
	 * A file cached directly is not downloaded once the time of the request is used up.
	 *
	 * @covers \Activitypub\Cache\File::download_and_validate
	 */
	public function test_direct_cache_respects_the_time_limit() {
		$this->set_download_time( File::DOWNLOAD_TIME_LIMIT );
		\add_filter( 'activitypub_cache_is_safe_url', '__return_true' );
		$this->stub_remote_requests();

		$cached = Avatar::cache( 'https://example.com/late.jpg', 'https://remote.example/users/alice' );

		$this->unstub_remote_requests();
		\remove_filter( 'activitypub_cache_is_safe_url', '__return_true' );

		$this->assertFalse( $cached );
		$this->assertSame( 0, $this->requests );
	}

	/**
	 * A cron run gives each download the background time, and its downloads share their own limit.
	 *
	 * @covers \Activitypub\Cache\File::download_and_validate
	 */
	public function test_cron_downloads_get_the_background_time() {
		$timeouts = array();
		$record   = static function ( $pre, $args ) use ( &$timeouts ) {
			$timeouts[] = $args['timeout'];

			return new \WP_Error( 'http_request_failed', 'Stopped by the test.' );
		};

		\add_filter( 'activitypub_cache_is_safe_url', '__return_true' );
		\add_filter( 'wp_doing_cron', '__return_true' );
		\add_filter( 'pre_http_request', $record, 10, 2 );

		// The time of a page view is used up, a cron run still has its own.
		$this->set_download_time( File::DOWNLOAD_TIME_LIMIT );
		Avatar::cache( 'https://example.com/cron.jpg', 'https://remote.example/users/alice' );

		// Close to the end of its own limit, a download only gets what is left.
		$this->set_download_time( File::BACKGROUND_TIME_LIMIT - File::MIN_DOWNLOAD_TIME - 0.5 );
		Avatar::cache( 'https://example.com/cron-late.jpg', 'https://remote.example/users/alice' );

		\remove_filter( 'pre_http_request', $record );
		\remove_filter( 'wp_doing_cron', '__return_true' );
		\remove_filter( 'activitypub_cache_is_safe_url', '__return_true' );

		$this->assertCount( 2, $timeouts );
		$this->assertEqualsWithDelta( File::BACKGROUND_DOWNLOAD_TIME, $timeouts[0], 0.001 );
		$this->assertEqualsWithDelta( File::MIN_DOWNLOAD_TIME + 0.5, $timeouts[1], 0.001 );
	}

	/**
	 * A page view queues the files it ran out of time for: those past its time limit, and those whose
	 * download timed out. A timed-out file is still remembered, so the next page views do not wait for
	 * it. A file that failed for another reason is only remembered, more time would not change it.
	 *
	 * @covers \Activitypub\Cache\File::get_or_cache
	 */
	public function test_a_page_view_queues_what_it_ran_out_of_time_for() {
		$timed_out = 'https://example.com/timed-out.jpg';
		$not_found = 'https://example.com/not-found.jpg';
		$skipped   = 'https://example.com/skipped.jpg';
		$actor     = 'https://remote.example/users/alice';
		$options   = array( 'max_dimension' => Avatar::MAX_DIMENSION );
		$requests  = array();
		$transport = function ( $pre, $args, $url ) use ( &$requests, $timed_out ) {
			$requests[] = $url;

			// A request that times out uses up the time of the page view.
			if ( $timed_out === $url ) {
				$this->set_download_time( File::DOWNLOAD_TIME_LIMIT );
			}

			return new \WP_Error( 'http_request_failed', 'Stopped by the test.' );
		};

		\add_filter( 'activitypub_cache_is_safe_url', '__return_true' );
		\add_filter( 'pre_http_request', $transport, 10, 3 );

		$this->assertFalse( Avatar::get_or_cache( $not_found, $actor, $options ) );
		$this->assertFalse( Avatar::get_or_cache( $timed_out, $actor, $options ) );
		$this->assertFalse( Avatar::get_or_cache( $skipped, $actor, $options ) );

		// The next page view.
		$this->set_download_time( 0.0 );
		$this->assertFalse( Avatar::get_or_cache( $timed_out, $actor, $options ) );
		$this->assertFalse( Avatar::get_or_cache( $not_found, $actor, $options ) );

		\remove_filter( 'pre_http_request', $transport );
		\remove_filter( 'activitypub_cache_is_safe_url', '__return_true' );

		$this->assertSame( array( $not_found, $timed_out ), $requests, 'Failed files are not tried again by the next page view.' );
		$this->assertNotFalse( \wp_next_scheduled( File::QUEUE_HOOK, array( Avatar::class, $timed_out, $actor, $options ) ) );
		$this->assertNotFalse( \wp_next_scheduled( File::QUEUE_HOOK, array( Avatar::class, $skipped, $actor, $options ) ) );
		$this->assertFalse( \wp_next_scheduled( File::QUEUE_HOOK, array( Avatar::class, $not_found, $actor, $options ) ) );
	}

	/**
	 * A queued file is downloaded in the background with more time, also after a page view gave up on it.
	 *
	 * @covers \Activitypub\Cache\File::download_queued
	 */
	public function test_a_queued_file_is_downloaded_with_the_background_time() {
		$post_id = self::factory()->post->create();
		$url     = 'https://example.com/queued.jpg';
		$timeout = null;
		$respond = static function ( $pre, $args ) use ( &$timeout ) {
			$timeout = $args['timeout'];
			\copy( AP_TESTS_DIR . '/data/assets/test.jpg', $args['filename'] );

			return array(
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'headers'  => array(),
				'body'     => '',
			);
		};

		// Post IDs repeat between runs, so a copy left by an earlier run must not answer for the download.
		Media::invalidate_entity( $post_id );
		\set_transient( 'activitypub_failed_download_' . Media::get_type() . '_' . \md5( $url ), 1, HOUR_IN_SECONDS );
		\add_filter( 'activitypub_cache_is_safe_url', '__return_true' );
		\add_filter( 'wp_doing_cron', '__return_true' );
		\add_filter( 'pre_http_request', $respond, 10, 2 );

		File::download_queued( Media::class, $url, $post_id, array() );

		\remove_filter( 'pre_http_request', $respond );
		\remove_filter( 'wp_doing_cron', '__return_true' );
		\remove_filter( 'activitypub_cache_is_safe_url', '__return_true' );
		$stored = Media::get( $url, $post_id );
		Media::invalidate_entity( $post_id );

		$this->assertIsString( $stored );
		$this->assertEqualsWithDelta( File::BACKGROUND_DOWNLOAD_TIME, $timeout, 0.001 );
	}

	/**
	 * A cron run without the full background time left drops a queued file instead of queueing it again,
	 * so a queued download is never cut short. The file keeps its failure mark, so page views do not
	 * wait for it, and the next page view that tries it queues it.
	 *
	 * @covers \Activitypub\Cache\File::download_queued
	 */
	public function test_a_queued_file_without_time_left_is_dropped() {
		$url        = 'https://example.com/later.jpg';
		$post_id    = self::factory()->post->create();
		$failed_key = 'activitypub_failed_download_' . Media::get_type() . '_' . \md5( $url );
		\set_transient( $failed_key, 1, HOUR_IN_SECONDS );

		\add_filter( 'activitypub_cache_is_safe_url', '__return_true' );
		\add_filter( 'wp_doing_cron', '__return_true' );
		$this->stub_remote_requests();
		// Enough time for a short download, not for a full one.
		$this->set_download_time( File::BACKGROUND_TIME_LIMIT - File::BACKGROUND_DOWNLOAD_TIME + 1 );

		File::download_queued( Media::class, $url, $post_id, array() );

		$this->unstub_remote_requests();
		\remove_filter( 'wp_doing_cron', '__return_true' );
		\remove_filter( 'activitypub_cache_is_safe_url', '__return_true' );

		$this->assertSame( 0, $this->requests );
		$this->assertFalse( \wp_next_scheduled( File::QUEUE_HOOK, array( Media::class, $url, $post_id, array() ) ), 'A cron run queues nothing.' );
		$this->assertNotFalse( \get_transient( $failed_key ), 'Page views still skip the file.' );
	}

	/**
	 * A request queues only a few files, so a page with many does not write the cron option for each.
	 * A later request queues the next ones.
	 *
	 * @covers \Activitypub\Cache\File::get_or_cache
	 */
	public function test_a_request_queues_only_a_few_files() {
		$post_id = self::factory()->post->create();
		$urls    = array();
		for ( $i = 0; $i < File::MAX_QUEUED + 3; $i++ ) {
			$urls[] = \sprintf( 'https://example.com/many/%d.jpg', $i );
		}

		$queued = static function () use ( &$urls, $post_id ) {
			return \count(
				\array_filter(
					$urls,
					static function ( $url ) use ( $post_id ) {
						return false !== \wp_next_scheduled( File::QUEUE_HOOK, array( Media::class, $url, $post_id, array() ) );
					}
				)
			);
		};

		$this->set_download_time( File::DOWNLOAD_TIME_LIMIT );
		foreach ( $urls as $url ) {
			Media::get_or_cache( $url, $post_id );
		}
		$first = $queued();

		$this->start_request();
		foreach ( $urls as $url ) {
			Media::get_or_cache( $url, $post_id );
		}

		$this->assertSame( File::MAX_QUEUED, $first );
		$this->assertSame( \count( $urls ), $queued() );
	}

	/**
	 * A queued file whose post, comment or actor was deleted since is not downloaded.
	 *
	 * @covers \Activitypub\Cache\File::download_queued
	 * @covers \Activitypub\Cache\Media::entity_exists
	 * @covers \Activitypub\Cache\Comment_Media::entity_exists
	 * @covers \Activitypub\Cache\Avatar::entity_exists
	 */
	public function test_a_queued_file_of_a_deleted_entity_is_not_downloaded() {
		$post_id    = self::factory()->post->create();
		$comment_id = self::factory()->comment->create();
		\wp_delete_post( $post_id, true );
		\wp_delete_comment( $comment_id, true );

		\add_filter( 'activitypub_cache_is_safe_url', '__return_true' );
		\add_filter( 'wp_doing_cron', '__return_true' );
		$this->stub_remote_requests();

		File::download_queued( Media::class, 'https://example.com/gone.jpg', $post_id, array() );
		File::download_queued( Comment_Media::class, 'https://example.com/gone.jpg', $comment_id, array() );
		File::download_queued( Avatar::class, 'https://example.com/gone.jpg', 'https://remote.example/users/gone', array() );

		$this->unstub_remote_requests();
		\remove_filter( 'wp_doing_cron', '__return_true' );
		\remove_filter( 'activitypub_cache_is_safe_url', '__return_true' );

		$this->assertSame( 0, $this->requests );
	}

	/**
	 * Only a file cache downloads a queued file.
	 *
	 * @covers \Activitypub\Cache\File::download_queued
	 */
	public function test_download_queued_only_runs_file_caches() {
		\add_filter( 'activitypub_cache_is_safe_url', '__return_true' );
		$this->stub_remote_requests();

		File::download_queued( \WP_Post::class, 'https://example.com/not-a-cache.jpg', 1, array() );
		File::download_queued( array( 'not', 'a', 'class' ), 'https://example.com/not-a-cache.jpg', 1, array() );

		$this->unstub_remote_requests();
		\remove_filter( 'activitypub_cache_is_safe_url', '__return_true' );

		$this->assertSame( 0, $this->requests );
	}

	/**
	 * A failed download is not tried again for a while, so page views do not wait for it again.
	 * Caching a file directly still downloads it.
	 *
	 * @covers \Activitypub\Cache\File::get_or_cache
	 */
	public function test_failed_download_is_remembered() {
		$url = 'https://slow.example.com/photo.jpg';

		\add_filter( 'activitypub_cache_is_safe_url', '__return_true' );
		$this->stub_remote_requests();
		$this->responses[ $url ] = new \WP_Error( 'http_request_failed', 'The remote host timed out.' );

		Avatar::get_or_cache( $url, 1 );
		$remembered = Avatar::get_or_cache( $url, 1 );
		$requests   = $this->requests;
		Avatar::cache( $url, 1 );

		$this->unstub_remote_requests();
		\remove_filter( 'activitypub_cache_is_safe_url', '__return_true' );

		$this->assertFalse( $remembered );
		$this->assertSame( 1, $requests );
		$this->assertSame( 2, $this->requests );
	}

	/**
	 * The stored file is the image editor's output, not the download.
	 *
	 * @covers \Activitypub\Cache\File::cache
	 * @covers \Activitypub\Cache\File::optimize_image
	 */
	public function test_cache_stores_only_what_the_editor_wrote() {
		$post_id  = self::factory()->post->create();
		$url      = 'https://example.com/photo.jpg';
		$download = static function () {
			$download = self::image_download();
			\file_put_contents( $download['file'], 'extra-bytes-after-the-image', FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

			return $download;
		};

		\add_filter( 'activitypub_pre_download_url', $download );
		$cached = Avatar::cache( $url, $post_id );
		\remove_filter( 'activitypub_pre_download_url', $download );

		$this->assertNotFalse( $cached );
		$file = Avatar::get_storage_paths( $post_id )['basedir'] . '/' . \basename( $cached );
		$this->assertStringNotContainsString( 'extra-bytes-after-the-image', (string) \file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( \md5( $url ) . '.jpg', \basename( $file ) );

		Avatar::invalidate_entity( $post_id );
	}

	/**
	 * An image that declares more pixels than the limit is not cached, so nothing decodes it.
	 *
	 * @covers \Activitypub\Cache\File::cache
	 * @covers \Activitypub\Cache\File::optimize_image
	 */
	public function test_cache_skips_an_image_above_the_pixel_limit() {
		$download = static function () {
			$file = \get_temp_dir() . \wp_unique_filename( \get_temp_dir(), 'bomb.gif' );
			\file_put_contents( $file, 'GIF89a' . \pack( 'vv', 30000, 30000 ) . "\x00\x00\x00;" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

			return array(
				'file'      => $file,
				'mime_type' => 'image/gif',
			);
		};
		$post_id  = self::factory()->post->create();

		// WordPress picks an image editor before it decodes, so nothing may ask for one.
		$asked_for_editor = false;
		$editors          = static function ( $editors ) use ( &$asked_for_editor ) {
			$asked_for_editor = true;

			return $editors;
		};

		\add_filter( 'activitypub_pre_download_url', $download );
		\add_filter( 'wp_image_editors', $editors );
		$cached = Avatar::cache( 'https://example.com/bomb.gif', $post_id );
		\remove_filter( 'activitypub_pre_download_url', $download );
		\remove_filter( 'wp_image_editors', $editors );

		$this->assertFalse( $cached );
		$this->assertFalse( $asked_for_editor );

		Avatar::invalidate_entity( $post_id );
	}

	/**
	 * A file made in a private temporary directory is readable like an upload once it is cached.
	 *
	 * The image editor gives its output the permissions of the directory it writes to, so a
	 * temporary directory that only its owner can read would leave the cached file unreadable
	 * for the web server.
	 *
	 * @covers \Activitypub\Cache\File::cache
	 * @covers \Activitypub\Cache\File::move_to_cache
	 */
	public function test_cache_gives_the_file_the_permissions_of_its_directory() {
		$private = \get_temp_dir() . \wp_unique_filename( \get_temp_dir(), 'activitypub-private' );
		\mkdir( $private, 0700 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
		\chmod( $private, 0700 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod

		$download = static function () use ( $private ) {
			$file = $private . '/test.jpg';
			\copy( AP_TESTS_DIR . '/data/assets/test.jpg', $file );
			\chmod( $file, 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod

			return array(
				'file'      => $file,
				'mime_type' => 'image/jpeg',
			);
		};
		$post_id  = self::factory()->post->create();

		\add_filter( 'activitypub_pre_download_url', $download );
		$cached = Avatar::cache( 'https://example.com/photo.jpg', $post_id );
		\remove_filter( 'activitypub_pre_download_url', $download );

		$basedir = Avatar::get_storage_paths( $post_id )['basedir'];
		$file    = $basedir . '/' . \basename( (string) $cached );
		\clearstatcache();

		$this->assertNotFalse( $cached );
		$this->assertSame( \fileperms( $basedir ) & 0666, \fileperms( $file ) & 0777 );

		Avatar::invalidate_entity( $post_id );
		Avatar::delete_directory( $private );
	}

	/**
	 * A JPEG is cached as a JPEG and every other image as a PNG, named after the URL.
	 *
	 * @dataProvider data_cache_output_formats
	 *
	 * @covers \Activitypub\Cache\File::cache
	 * @covers \Activitypub\Cache\File::optimize_image
	 *
	 * @param string $format   The GD function suffix that writes the source image.
	 * @param string $expected The extension of the cached file.
	 */
	public function test_cache_writes_jpeg_or_png( $format, $expected ) {
		if ( ! \function_exists( 'image' . $format ) ) {
			$this->markTestSkipped( "GD cannot write {$format}." );
		}

		$download = static function () use ( $format ) {
			$file  = \get_temp_dir() . \wp_unique_filename( \get_temp_dir(), 'source.' . $format );
			$image = \imagecreatetruecolor( 10, 10 );
			\call_user_func( 'image' . $format, $image, $file );

			return array(
				'file'      => $file,
				'mime_type' => \wp_check_filetype( $file )['type'],
			);
		};
		$post_id  = self::factory()->post->create();
		$url      = 'https://example.com/source.' . $format;

		\add_filter( 'activitypub_pre_download_url', $download );
		$cached = Avatar::cache( $url, $post_id );
		\remove_filter( 'activitypub_pre_download_url', $download );

		if ( false === $cached && 'webp' === $format ) {
			$this->markTestSkipped( 'The image editor cannot read WebP.' );
		}

		$this->assertStringEndsWith( '/' . \md5( $url ) . '.' . $expected, (string) $cached );
		$this->assertSame( array( \md5( $url ) . '.' . $expected ), \array_map( 'basename', (array) \glob( Avatar::get_storage_paths( $post_id )['basedir'] . '/*' ) ) );

		Avatar::invalidate_entity( $post_id );
	}

	/**
	 * Source formats and the extension they are cached under.
	 *
	 * @return array[]
	 */
	public function data_cache_output_formats() {
		return array(
			'jpeg' => array( 'jpeg', 'jpg' ),
			'png'  => array( 'png', 'png' ),
			'gif'  => array( 'gif', 'png' ),
			'webp' => array( 'webp', 'png' ),
		);
	}

	/**
	 * A newer copy in the other format replaces the old one, so it is found and not downloaded again.
	 *
	 * @covers \Activitypub\Cache\File::cache
	 * @covers \Activitypub\Cache\File::get_or_cache
	 */
	public function test_cache_replaces_a_copy_in_the_other_format() {
		$post_id   = self::factory()->post->create();
		$url       = 'https://example.com/emoji';
		$format    = 'jpeg';
		$downloads = 0;
		$download  = static function () use ( &$format, &$downloads ) {
			++$downloads;
			$file  = \get_temp_dir() . \wp_unique_filename( \get_temp_dir(), 'source.' . $format );
			$image = \imagecreatetruecolor( 10, 10 );
			\call_user_func( 'image' . $format, $image, $file );

			return array(
				'file'      => $file,
				'mime_type' => \wp_check_filetype( $file )['type'],
			);
		};
		$basedir   = Avatar::get_storage_paths( $post_id )['basedir'];

		\add_filter( 'activitypub_pre_download_url', $download );
		$first = Avatar::get_or_cache( $url, $post_id );
		\touch( $basedir . '/' . \basename( $first ), \time() - HOUR_IN_SECONDS ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
		\clearstatcache();

		// The source is now a PNG, updated after the first copy was made.
		$format  = 'png';
		$options = array( 'updated' => \gmdate( 'c', \time() - MINUTE_IN_SECONDS ) );
		$second  = Avatar::get_or_cache( $url, $post_id, $options );
		$third   = Avatar::get_or_cache( $url, $post_id, $options );
		\remove_filter( 'activitypub_pre_download_url', $download );

		$this->assertStringEndsWith( '.jpg', (string) $first );
		$this->assertStringEndsWith( '.png', (string) $second );
		$this->assertSame( $second, $third );
		$this->assertSame( 2, $downloads );
		$this->assertSame( array( \md5( $url ) . '.png' ), \array_map( 'basename', (array) \glob( $basedir . '/*' ) ) );

		Avatar::invalidate_entity( $post_id );
	}

	/**
	 * A site that maps the editor's output to another format still gets the format the cache picks.
	 *
	 * @covers \Activitypub\Cache\File::cache
	 * @covers \Activitypub\Cache\File::optimize_image
	 */
	public function test_cache_ignores_the_site_output_format() {
		$editor = \wp_get_image_editor( AP_TESTS_DIR . '/data/assets/test.jpg' );
		if ( \is_wp_error( $editor ) || ! $editor->supports_mime_type( 'image/webp' ) ) {
			$this->markTestSkipped( 'The image editor cannot write WebP.' );
		}

		$output_format = static function () {
			return array( 'image/jpeg' => 'image/webp' );
		};
		$download      = static function () {
			return self::image_download();
		};
		$post_id       = self::factory()->post->create();
		$url           = 'https://example.com/photo.jpg';

		\add_filter( 'image_editor_output_format', $output_format );
		\add_filter( 'activitypub_pre_download_url', $download );
		$cached = Avatar::cache( $url, $post_id );
		\remove_filter( 'activitypub_pre_download_url', $download );
		\remove_filter( 'image_editor_output_format', $output_format );

		$this->assertStringEndsWith( '/' . \md5( $url ) . '.jpg', (string) $cached );
		$file = Avatar::get_storage_paths( $post_id )['basedir'] . '/' . \basename( (string) $cached );
		$this->assertSame( 'image/jpeg', ( new \finfo( FILEINFO_MIME_TYPE ) )->file( $file ) );

		Avatar::invalidate_entity( $post_id );
	}

	/**
	 * A file with a valid image header that the editor cannot decode is not cached.
	 *
	 * @covers \Activitypub\Cache\File::cache
	 * @covers \Activitypub\Cache\File::optimize_image
	 */
	public function test_cache_rejects_an_image_the_editor_cannot_decode() {
		$header   = 'IHDR' . \pack( 'NN', 16, 16 ) . "\x08\x06\x00\x00\x00";
		$tmp_file = \get_temp_dir() . \wp_unique_filename( \get_temp_dir(), 'header-only.png' );
		\file_put_contents( $tmp_file, "\x89PNG\r\n\x1a\n" . \pack( 'N', 13 ) . $header . \pack( 'N', \crc32( $header ) ) . 'not-image-data' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$download = static function () use ( $tmp_file ) {
			return array(
				'file'      => $tmp_file,
				'mime_type' => 'image/png',
			);
		};
		$post_id  = self::factory()->post->create();

		\add_filter( 'activitypub_pre_download_url', $download );
		$cached = Avatar::cache( 'https://example.com/header-only.png', $post_id );
		\remove_filter( 'activitypub_pre_download_url', $download );

		$this->assertFalse( $cached );
		$this->assertFileDoesNotExist( $tmp_file );
		$this->assertSame( array(), (array) \glob( Avatar::get_storage_paths( $post_id )['basedir'] . '/*' ) );
	}

	/**
	 * A file the image editor cannot read is not cached and leaves nothing behind.
	 *
	 * @covers \Activitypub\Cache\File::cache
	 * @covers \Activitypub\Cache\File::optimize_image
	 */
	public function test_cache_rejects_what_the_editor_cannot_read() {
		$post_id  = self::factory()->post->create();
		$fake     = self::image_download();
		$tmp_file = $fake['file'];
		\file_put_contents( $tmp_file, 'not an image' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$download = static function () use ( $fake ) {
			return $fake;
		};

		\add_filter( 'activitypub_pre_download_url', $download );
		$cached = Avatar::cache( 'https://example.com/fake.png', $post_id );
		\remove_filter( 'activitypub_pre_download_url', $download );

		$this->assertFalse( $cached );
		$this->assertFileDoesNotExist( $tmp_file );
		$this->assertSame( array(), (array) \glob( Avatar::get_storage_paths( $post_id )['basedir'] . '/*' ) );
	}

	/**
	 * A file whose extension does not match its content gets a name of its own, with the extension of its content.
	 *
	 * @covers \Activitypub\Cache\File::validate_mime_type
	 */
	public function test_validate_mime_type_gives_the_file_its_own_name() {
		$download = self::image_download();
		$file     = \preg_replace( '/\.jpg$/', '.txt', $download['file'] );
		\rename( $download['file'], $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename

		$method = new \ReflectionMethod( Avatar::class, 'validate_mime_type' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		$result = $method->invoke( null, $file );

		$this->assertIsString( $result );
		$this->assertSame( 'jpg', \pathinfo( $result, PATHINFO_EXTENSION ) );
		$this->assertStringNotContainsString( \pathinfo( $file, PATHINFO_FILENAME ), \basename( $result ) );
		$this->assertFileExists( $result );
		$this->assertFileDoesNotExist( $file );

		\wp_delete_file( $result );
	}

	/**
	 * Only the names the cache gives its files are served.
	 *
	 * @covers \Activitypub\Cache\File::get
	 */
	public function test_get_serves_only_the_names_the_cache_gives() {
		$url  = 'https://example.com/image';
		$dir  = Avatar::get_storage_paths( 'get-images' )['basedir'];
		$hash = \md5( $url );
		\wp_mkdir_p( $dir );
		foreach ( array( 'txt', 'webp', 'gif', 'bmp' ) as $extension ) {
			\file_put_contents( "{$dir}/{$hash}.{$extension}", 'file' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		$this->assertFalse( Avatar::get( $url, 'get-images' ) );

		\file_put_contents( "{$dir}/{$hash}.png", 'file' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->assertStringEndsWith( "/{$hash}.png", (string) Avatar::get( $url, 'get-images' ) );

		Avatar::delete_directory( $dir );
	}

	/**
	 * The download goes to a temporary file of the plugin's own, and stops one byte over the size limit.
	 *
	 * @covers \Activitypub\Cache\File::cache
	 */
	public function test_download_is_streamed_with_a_size_limit() {
		$url     = 'https://example.com/image.jpg';
		$request = array();
		$respond = static function ( $pre, $args, $request_url ) use ( $url, &$request ) {
			if ( $request_url !== $url ) {
				return $pre;
			}
			$request = $args;

			return new \WP_Error( 'http_request_failed', 'Stopped by the test.' );
		};

		\add_filter( 'activitypub_cache_is_safe_url', '__return_true' );
		\add_filter( 'pre_http_request', $respond, 10, 3 );
		$cached = Avatar::cache( $url, self::factory()->post->create() );
		\remove_filter( 'pre_http_request', $respond );
		\remove_filter( 'activitypub_cache_is_safe_url', '__return_true' );

		$this->assertFalse( $cached );
		$this->assertTrue( $request['stream'] );
		$this->assertSame( Avatar::MAX_FILE_SIZE + 1, $request['limit_response_size'] );
		$this->assertTrue( $request['reject_unsafe_urls'] );
		$this->assertStringStartsWith( 'activitypub-cache', \basename( $request['filename'] ) );
		$this->assertFileDoesNotExist( $request['filename'] );
	}

	/**
	 * Only a valid `updated` newer than the cached file downloads it again, not one in the future or an invalid one.
	 *
	 * @covers \Activitypub\Cache\File::get_or_cache
	 */
	public function test_updated_in_the_future_does_not_download_again() {
		$post_id   = self::factory()->post->create();
		$url       = 'https://example.com/avatar.jpg';
		$downloads = 0;
		$download  = static function () use ( &$downloads ) {
			++$downloads;

			return self::image_download();
		};

		\add_filter( 'activitypub_pre_download_url', $download );
		$cached = Avatar::get_or_cache( $url, $post_id );
		foreach ( array( '2099-01-01T00:00:00Z', 'not a date' ) as $updated ) {
			$this->assertSame( $cached, Avatar::get_or_cache( $url, $post_id, array( 'updated' => $updated ) ), $updated );
		}
		$this->assertSame( 1, $downloads );

		// A real update downloads again.
		$file = Avatar::get_storage_paths( $post_id )['basedir'] . '/' . \basename( $cached );
		\touch( $file, \time() - HOUR_IN_SECONDS ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
		\clearstatcache();
		Avatar::get_or_cache( $url, $post_id, array( 'updated' => \gmdate( 'c', \time() - MINUTE_IN_SECONDS ) ) );
		\remove_filter( 'activitypub_pre_download_url', $download );

		$this->assertSame( 2, $downloads );

		Avatar::invalidate_entity( $post_id );
	}

	/**
	 * Test that is_enabled returns true by default.
	 */
	public function test_is_enabled_default() {
		$this->assertTrue( Avatar::is_enabled() );
	}

	/**
	 * Test that is_enabled respects filter.
	 */
	public function test_is_enabled_filter() {
		add_filter( 'activitypub_cache_avatar_enabled', '__return_false' );
		$this->assertFalse( Avatar::is_enabled() );
		remove_filter( 'activitypub_cache_avatar_enabled', '__return_false' );

		$this->assertTrue( Avatar::is_enabled() );
	}

	/**
	 * Test get_storage_paths returns correct structure.
	 *
	 * Uses Media, because Avatar names its folders after a hash of the actor id.
	 */
	public function test_get_storage_paths() {
		$paths = Media::get_storage_paths( 123 );

		$this->assertIsArray( $paths );
		$this->assertArrayHasKey( 'basedir', $paths );
		$this->assertArrayHasKey( 'baseurl', $paths );

		$upload_dir = wp_upload_dir();
		$this->assertStringContainsString( $upload_dir['basedir'], $paths['basedir'] );
		$this->assertStringContainsString( $upload_dir['baseurl'], $paths['baseurl'] );
		$this->assertStringContainsString( '123', $paths['basedir'] );
		$this->assertStringContainsString( '123', $paths['baseurl'] );
	}

	/**
	 * Test get returns false for non-existent cache.
	 */
	public function test_get_returns_false_for_non_existent() {
		$result = Avatar::get( 'https://example.com/image.jpg', 'test-entity' );
		$this->assertFalse( $result );
	}

	/**
	 * Test get returns false for invalid URL.
	 */
	public function test_get_returns_false_for_invalid_url() {
		$result = Avatar::get( 'not-a-url', 'test-entity' );
		$this->assertFalse( $result );
	}

	/**
	 * Test get returns false for empty URL.
	 */
	public function test_get_returns_false_for_empty_url() {
		$result = Avatar::get( '', 'test-entity' );
		$this->assertFalse( $result );
	}

	/**
	 * Test invalidate_entity removes directory.
	 */
	public function test_invalidate_entity() {
		$paths = Avatar::get_storage_paths( 'test-invalidate' );

		// Create directory with a file.
		wp_mkdir_p( $paths['basedir'] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $paths['basedir'] . '/test.txt', 'test content' );

		$this->assertTrue( is_dir( $paths['basedir'] ) );

		// Invalidate.
		$result = Avatar::invalidate_entity( 'test-invalidate' );

		$this->assertTrue( $result );
		$this->assertFalse( is_dir( $paths['basedir'] ) );
	}

	/**
	 * Test invalidate_entity returns true for non-existent directory.
	 */
	public function test_invalidate_entity_non_existent() {
		$result = Avatar::invalidate_entity( 'non-existent-entity' );
		$this->assertTrue( $result );
	}

	/**
	 * Test validate_mime_type accepts valid JPEG files.
	 *
	 * Validates that wp_check_filetype_and_ext receives a proper
	 * extension-to-MIME map instead of a plain MIME list.
	 */
	public function test_validate_mime_type_accepts_valid_jpeg() {
		$method = new \ReflectionMethod( Avatar::class, 'validate_mime_type' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		// Copy test asset to a temp file (simulates download_url() output with .tmp extension).
		$tmp_file = \wp_tempnam( 'test-image.jpg' );
		copy( AP_TESTS_DIR . '/data/assets/test.jpg', $tmp_file );

		$result = $method->invoke( null, $tmp_file );

		// Should return a file path string, not a WP_Error.
		$this->assertNotWPError( $result, 'validate_mime_type should accept valid JPEG files' );
		$this->assertIsString( $result );

		// Clean up.
		if ( \file_exists( $result ) && $result !== $tmp_file ) {
			\wp_delete_file( $result );
		}
		if ( \file_exists( $tmp_file ) ) {
			\wp_delete_file( $tmp_file );
		}
	}

	/**
	 * Test validate_mime_type rejects non-image files.
	 */
	public function test_validate_mime_type_rejects_text_file() {
		$method = new \ReflectionMethod( Avatar::class, 'validate_mime_type' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		$tmp_file = \wp_tempnam( 'test.txt' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		\file_put_contents( $tmp_file, 'This is plain text, not an image.' );

		$result = $method->invoke( null, $tmp_file );

		$this->assertWPError( $result );

		// Clean up.
		if ( \file_exists( $tmp_file ) ) {
			\wp_delete_file( $tmp_file );
		}
	}

	/**
	 * A converted file keeps the name the cache looks it up under.
	 *
	 * A WebP source can already be named after its hash, and sidestepping that name leaves a copy
	 * behind on every request, because the lookup only finds the hash.
	 *
	 * @covers \Activitypub\Cache\File::optimize_image
	 */
	public function test_cache_keeps_the_hash_name_when_the_source_is_webp() {
		$editor = \wp_get_image_editor( AP_TESTS_DIR . '/data/assets/test.jpg' );

		if ( \is_wp_error( $editor ) || ! $editor->supports_mime_type( 'image/webp' ) ) {
			$this->markTestSkipped( 'The image editor cannot write WebP.' );
		}

		$post_id   = self::factory()->post->create();
		$url       = 'https://example.com/avatar.webp';
		$downloads = 0;

		// The remote file is a WebP, named like the file the cache will look for.
		$mock_download = function ( $result, $download_url ) use ( $url, $editor, &$downloads ) {
			if ( $download_url !== $url ) {
				return $result;
			}

			++$downloads;

			// `wp_tempnam()` creates the file it names, and only its name is needed here.
			$placeholder = \wp_tempnam( 'test-avatar' );
			$tmp_file    = \preg_replace( '/\.tmp$/', '.webp', $placeholder );
			$editor->save( $tmp_file, 'image/webp' );
			\wp_delete_file( $placeholder );

			return array(
				'file'      => $tmp_file,
				'mime_type' => 'image/webp',
			);
		};

		\add_filter( 'activitypub_pre_download_url', $mock_download, 10, 2 );
		$cached = Avatar::maybe_cache( $url, 'avatar', $post_id );
		$again  = Avatar::maybe_cache( $url, 'avatar', $post_id );
		\remove_filter( 'activitypub_pre_download_url', $mock_download );

		$paths = Avatar::get_storage_paths( $post_id );
		$files = \glob( $paths['basedir'] . '/*' );

		$this->assertStringEndsWith( \md5( $url ) . '.png', $cached, 'The cached file is named after the URL.' );
		$this->assertSame( $cached, $again, 'The second request finds the cached file.' );
		$this->assertSame( 1, $downloads, 'The file is downloaded once.' );
		$this->assertCount( 1, $files, 'Only one copy of the file is kept.' );

		Avatar::invalidate_entity( $post_id );
	}

	/**
	 * A dry run leaves both formats untouched; deletion keeps the canonical image.
	 *
	 * @covers \Activitypub\Cache\File::remove_duplicates
	 */
	public function test_remove_duplicates_counts_then_removes_copies() {
		$dir  = Avatar::get_storage_paths( 'dedupe-remove' )['basedir'];
		$hash = \md5( 'https://example.com/avatar.webp' );
		\wp_mkdir_p( $dir );
		foreach ( array( "{$hash}.webp", "{$hash}-1.jpg", "{$hash}-3.webp" ) as $name ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			\file_put_contents( "{$dir}/{$name}", 'image' );
		}
		$before = \glob( "{$dir}/*" );

		$preview = Avatar::remove_duplicates( $dir );
		$this->assertSame(
			array(
				'removed'  => 2,
				'bytes'    => 10,
				'promoted' => 0,
				'failed'   => 0,
			),
			$preview
		);
		$this->assertSame( $before, \glob( "{$dir}/*" ), 'A preview changes nothing.' );
		$this->assertSame( $preview, Avatar::remove_duplicates( $dir, true ) );
		$this->assertSame( array( "{$dir}/{$hash}.webp" ), \glob( "{$dir}/*" ) );
		Avatar::delete_directory( $dir );
	}

	/**
	 * Modification time, not the format's counter, determines the promoted copy.
	 *
	 * @covers \Activitypub\Cache\File::remove_duplicates
	 */
	public function test_remove_duplicates_promotes_the_newest_format() {
		$dir  = Avatar::get_storage_paths( 'dedupe-formats' )['basedir'];
		$hash = \md5( 'https://example.com/avatar.svg' );
		\wp_mkdir_p( $dir );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		\file_put_contents( "{$dir}/{$hash}-9.webp", 'older' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Different formats have independent counters.
		\touch( "{$dir}/{$hash}-9.webp", \time() - HOUR_IN_SECONDS );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		\file_put_contents( "{$dir}/{$hash}-1.jpg", 'newest' );

		$preview = Avatar::remove_duplicates( $dir );
		$this->assertSame( 1, $preview['removed'] );
		$this->assertSame( 5, $preview['bytes'] );
		$this->assertSame( 1, $preview['promoted'] );
		$this->assertCount( 2, \glob( "{$dir}/*" ) );
		$this->assertSame( $preview, Avatar::remove_duplicates( $dir, true ) );
		$this->assertSame( array( "{$dir}/{$hash}.jpg" ), \glob( "{$dir}/*" ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( 'newest', \file_get_contents( "{$dir}/{$hash}.jpg" ) );
		Avatar::delete_directory( $dir );
	}

	/**
	 * Only the exact shape the old code produced is touched.
	 *
	 * @covers \Activitypub\Cache\File::remove_duplicates
	 */
	public function test_remove_duplicates_leaves_other_files_alone() {
		$dir  = Avatar::get_storage_paths( 'dedupe-others' )['basedir'];
		$hash = \md5( 'https://example.com/avatar.gif' );
		\wp_mkdir_p( $dir . '/nested' );
		$others = array(
			"{$hash}.webp",          // The canonical file itself.
			'photo-1.webp',          // Not a hash.
			"{$hash}-1.png",         // A format the conversion never produced.
			"{$hash}-0.webp",        // Not a counter wp_unique_filename() hands out.
			\substr( $hash, 0, 8 ) . '-1.webp', // Not a full hash.
		);
		foreach ( $others as $name ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			\file_put_contents( "{$dir}/{$name}", 'image' );
		}
		// A copy in a subdirectory is still found.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		\file_put_contents( "{$dir}/nested/{$hash}-1.webp", 'image' );

		$result = Avatar::remove_duplicates( $dir, true );

		$this->assertSame( 0, $result['removed'], 'Nothing to remove: the nested copy has no canonical file and is promoted.' );
		$this->assertSame( 1, $result['promoted'] );
		foreach ( $others as $name ) {
			$this->assertFileExists( "{$dir}/{$name}", "{$name} is not a duplicate." );
		}
		$this->assertFileExists( "{$dir}/nested/{$hash}.webp" );

		Avatar::delete_directory( $dir );
	}

	/**
	 * A linked directory is not followed, so the cleanup cannot leave the cache or run in circles.
	 *
	 * @covers \Activitypub\Cache\File::remove_duplicates
	 */
	public function test_remove_duplicates_does_not_follow_links() {
		$dir     = Avatar::get_storage_paths( 'dedupe-links' )['basedir'];
		$outside = \get_temp_dir() . 'activitypub-dedupe-outside-' . \wp_generate_password( 8, false );
		$hash    = \md5( 'https://example.com/linked.webp' );
		\wp_mkdir_p( $dir );
		\wp_mkdir_p( $outside );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		\file_put_contents( "{$outside}/{$hash}-1.webp", 'not ours to remove' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_symlink -- The link is the thing under test.
		\symlink( $outside, "{$dir}/elsewhere" );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_symlink -- A link back up must not recurse.
		\symlink( $dir, "{$dir}/loop" );

		$result = Avatar::remove_duplicates( $dir, true );

		$this->assertSame( 0, $result['removed'] + $result['promoted'], 'Nothing behind a link is touched.' );
		$this->assertFileExists( "{$outside}/{$hash}-1.webp" );

		// The links go first: the recursive delete below follows links, into the outside directory and round the loop.
		\wp_delete_file( "{$dir}/elsewhere" );
		\wp_delete_file( "{$dir}/loop" );
		Avatar::delete_directory( $dir );
		Avatar::delete_directory( $outside );
	}

	/**
	 * A directory that does not exist is nothing to clean.
	 *
	 * @covers \Activitypub\Cache\File::remove_duplicates
	 */
	public function test_remove_duplicates_handles_a_missing_directory() {
		$this->assertSame(
			array(
				'removed'  => 0,
				'bytes'    => 0,
				'promoted' => 0,
				'failed'   => 0,
			),
			Avatar::remove_duplicates( Avatar::get_storage_paths( 'nope' )['basedir'], true )
		);
	}

	/**
	 * Read failures are counted, but a vanished directory remains harmless.
	 *
	 * @dataProvider directory_read_cases
	 * @covers \Activitypub\Cache\File::remove_duplicates
	 * @param string $kind   Directory state.
	 * @param int    $failed Expected failure count.
	 * @param bool   $delete Whether to delete duplicates.
	 */
	public function test_remove_duplicates_reports_directory_read_failures( $kind, $failed, $delete ) {
		require_once AP_TESTS_DIR . '/includes/class-cache-directory-stream.php';
		Cache_Directory_Stream::$vanished = false;
		\stream_wrapper_register( 'activitypubcachetest', Cache_Directory_Stream::class );

		$directory = 'empty' === $kind ? Avatar::get_storage_paths( 'dedupe-empty' )['basedir'] : 'activitypubcachetest://' . $kind;
		if ( 'empty' === $kind ) {
			\wp_mkdir_p( $directory );
		}
		$result = Avatar::remove_duplicates( $directory, $delete );
		if ( 'empty' === $kind ) {
			Avatar::delete_directory( $directory );
		}

		\stream_wrapper_unregister( 'activitypubcachetest' );
		\clearstatcache();
		Cache_Directory_Stream::$vanished = false;

		$this->assertSame( $failed, $result['failed'] );
		$this->assertSame( 0, $result['removed'] + $result['promoted'] + $result['bytes'] );
	}

	/**
	 * Directory states in dry-run and deletion modes.
	 *
	 * @return array Test cases.
	 */
	public function directory_read_cases() {
		$cases = array();
		foreach ( array( false, true ) as $delete ) {
			foreach ( array(
				'unreadable'   => 1,
				'open-failure' => 1,
				'vanished'     => 0,
				'missing'      => 0,
				'empty'        => 0,
			) as $kind => $failed ) {
				$cases[ $kind . ( $delete ? '-delete' : '-dry-run' ) ] = array( $kind, $failed, $delete );
			}
		}
		return $cases;
	}

	/**
	 * A heavily duplicated hash uses bounded memory and keeps its newest copy.
	 *
	 * @covers \Activitypub\Cache\File::remove_duplicates
	 */
	public function test_remove_duplicates_bounds_memory_with_many_copies() {
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';

		$cache              = new class() extends Avatar {
			/**
			 * Filesystem used to measure memory during cleanup.
			 *
			 * @var \WP_Filesystem_Direct
			 */
			public static $filesystem;

			/**
			 * Get the measuring filesystem.
			 *
			 * @return \WP_Filesystem_Direct The filesystem.
			 */
			protected static function get_filesystem() {
				return self::$filesystem;
			}
		};
		$filesystem         = new \WP_Filesystem_Direct( null );
		$memory             = 0;
		$cache::$filesystem = $this->getMockBuilder( \WP_Filesystem_Direct::class )
			->setConstructorArgs( array( null ) )
			->onlyMethods( array( 'move' ) )
			->getMock();
		$cache::$filesystem->method( 'move' )->willReturnCallback(
			static function ( $source, $destination, $overwrite = false ) use ( &$memory, $filesystem ) {
				$memory = \memory_get_usage();
				return $filesystem->move( $source, $destination, $overwrite );
			}
		);

		$dir    = Avatar::get_storage_paths( 'dedupe-many' )['basedir'];
		$hash   = \md5( 'https://example.com/many.webp' );
		$copies = 10000;
		\wp_mkdir_p( $dir );

		try {
			for ( $n = 1; $n <= $copies; ++$n ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				\file_put_contents( "{$dir}/{$hash}-{$n}.webp", 'image' );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Ensure counters break equal modification times.
				\touch( "{$dir}/{$hash}-{$n}.webp", 1000000000 );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			\file_put_contents( "{$dir}/{$hash}-{$copies}.webp", 'newest' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Keep the tie deterministic.
			\touch( "{$dir}/{$hash}-{$copies}.webp", 1000000000 );

			$before = \memory_get_usage();
			$result = $cache::remove_duplicates( $dir, true );

			$this->assertLessThan( 2 * MB_IN_BYTES, $memory - $before, 'Memory must not grow with the number of copies of one hash.' );
			$this->assertSame( $copies - 1, $result['removed'] );
			$this->assertSame( 5 * ( $copies - 1 ), $result['bytes'] );
			$this->assertSame( 1, $result['promoted'] );
			$this->assertSame( 0, $result['failed'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$this->assertSame( 'newest', \file_get_contents( "{$dir}/{$hash}.webp" ) );
			$this->assertCount( 1, \glob( "{$dir}/*" ) );
		} finally {
			Avatar::delete_directory( $dir );
		}
	}

	/**
	 * A cached file is still found when `updated` is not a string.
	 *
	 * @covers \Activitypub\Cache\File::get_or_cache
	 */
	public function test_get_or_cache_ignores_updated_of_wrong_type() {
		$post_id  = self::factory()->post->create();
		$url      = 'https://example.com/emoji-updated';
		$download = static function () {
			$file = \get_temp_dir() . \wp_unique_filename( \get_temp_dir(), 'source.png' );
			\imagepng( \imagecreatetruecolor( 10, 10 ), $file );

			return array(
				'file'      => $file,
				'mime_type' => 'image/png',
			);
		};

		\add_filter( 'activitypub_pre_download_url', $download );
		$first  = Avatar::get_or_cache( $url, $post_id );
		$second = Avatar::get_or_cache( $url, $post_id, array( 'updated' => array( 'x' ) ) );
		\remove_filter( 'activitypub_pre_download_url', $download );

		$this->assertNotEmpty( $first );
		$this->assertSame( $first, $second );

		Avatar::invalidate_entity( $post_id );
	}
}
