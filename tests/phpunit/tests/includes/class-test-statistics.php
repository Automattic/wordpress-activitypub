<?php
/**
 * Test file for Statistics.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests;

use Activitypub\Collection\Followers;
use Activitypub\Collection\Outbox;
use Activitypub\Collection\Remote_Actors;
use Activitypub\Statistics;

/**
 * Test class for Statistics.
 *
 * @coversDefaultClass \Activitypub\Statistics
 */
class Test_Statistics extends \WP_UnitTestCase {

	/**
	 * Test that the earliest-outbox lookup falls back to `post_date` when
	 * `post_date_gmt` is the MySQL zero-date.
	 *
	 * Regression for a production warning where dereferencing
	 * `post_date_gmt` produced a PHP warning and a silent 1970 year.
	 *
	 * @covers ::backfill_historical_stats
	 */
	public function test_backfill_falls_back_to_post_date_when_gmt_is_corrupt() {
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		\get_user_by( 'id', $user_id )->add_cap( 'activitypub' );
		self::factory()->post->create( array( 'post_author' => $user_id ) );

		$outbox_id = self::factory()->post->create(
			array(
				'post_type'   => Outbox::POST_TYPE,
				'post_author' => $user_id,
				'post_date'   => '2024-06-15 12:00:00',
				'meta_input'  => array( '_activitypub_activity_type' => 'Create' ),
			)
		);

		// Corrupt `post_date_gmt` after insert; `post_date` stays valid.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			$wpdb->posts,
			array( 'post_date_gmt' => '0000-00-00 00:00:00' ),
			array( 'ID' => $outbox_id ),
			array( '%s' ),
			array( '%d' )
		);
		\clean_post_cache( $outbox_id );

		// Target the regression user explicitly so the assertion isn't sensitive
		// to other AP-capable users that may already exist in the suite.
		$user_index = \array_search( $user_id, Statistics::get_active_user_ids(), true );
		$this->assertNotFalse( $user_index, 'Test user should be in the active-user list.' );

		$errors   = array();
		$relevant = E_WARNING | E_USER_WARNING | E_NOTICE | E_USER_NOTICE;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
		\set_error_handler(
			static function ( $errno, $errstr ) use ( &$errors, $relevant ) {
				if ( $errno & $relevant ) {
					$errors[] = $errstr;
				}
				return false;
			},
			$relevant
		);

		try {
			// Single-month batch so the returned `year` is exactly the derived
			// earliest year, not the year-after-batch.
			$result = Statistics::backfill_historical_stats( 1, $user_index );
		} finally {
			\restore_error_handler();
		}

		$this->assertEmpty( $errors, 'No warnings should fire when `post_date_gmt` is zero-dated.' );
		$this->assertIsArray( $result, 'Scheduler should keep going, not crash.' );
		$this->assertSame(
			$user_index,
			$result['user_index'],
			'User should not be skipped — fallback to `post_date` must yield a valid earliest year.'
		);
		$this->assertSame(
			2024,
			$result['year'],
			'Earliest year must come from `post_date` (2024-06-15), not a coerced epoch / null.'
		);
		$this->assertSame(
			2,
			$result['month'],
			'After one batched month starting at January, the cursor should advance to February.'
		);
	}

	/**
	 * The backfill starts at the earliest interaction with a possible date: not from before the
	 * plugin existed and not from before the post it belongs to.
	 *
	 * @covers ::backfill_historical_stats
	 */
	public function test_backfill_ignores_interactions_with_impossible_dates() {
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		\get_user_by( 'id', $user_id )->add_cap( 'activitypub' );

		$post_id     = self::factory()->post->create(
			array(
				'post_author' => $user_id,
				'post_date'   => '2024-01-10 12:00:00',
			)
		);
		$old_post_id = self::factory()->post->create(
			array(
				'post_author' => $user_id,
				'post_date'   => '1941-03-01 12:00:00',
			)
		);

		$comments = array(
			// Before the plugin existed and before its post.
			array( $post_id, '1941-05-01 12:00:00' ),
			// Before its post.
			array( $post_id, '2019-05-01 12:00:00' ),
			// After its post, but before the plugin existed.
			array( $old_post_id, '1950-05-01 12:00:00' ),
			// Possible.
			array( $post_id, '2024-06-15 12:00:00' ),
		);

		foreach ( $comments as list( $comment_post_id, $date ) ) {
			$comment_id = self::factory()->comment->create(
				array(
					'comment_post_ID'  => $comment_post_id,
					'comment_date'     => $date,
					'comment_date_gmt' => $date,
				)
			);
			\add_comment_meta( $comment_id, 'protocol', 'activitypub' );
		}

		$user_index = \array_search( $user_id, Statistics::get_active_user_ids(), true );
		$this->assertNotFalse( $user_index, 'Test user should be in the active-user list.' );

		$result = Statistics::backfill_historical_stats( 1, $user_index );

		$this->assertSame( $user_index, $result['user_index'] );
		$this->assertSame( 2024, $result['year'] );
		$this->assertSame( 2, $result['month'] );
	}

	/**
	 * A run that still carries a year from before the plugin existed continues at the first possible year.
	 *
	 * @covers ::backfill_historical_stats
	 */
	public function test_backfill_raises_an_earlier_year() {
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		\get_user_by( 'id', $user_id )->add_cap( 'activitypub' );

		$user_index = \array_search( $user_id, Statistics::get_active_user_ids(), true );

		$result = Statistics::backfill_historical_stats( 1, $user_index, 1941, 5 );

		$this->assertSame( Statistics::FIRST_YEAR, $result['year'] );
		$this->assertSame( 6, $result['month'] );
	}

	/**
	 * Create a user with one follower that was added in 2020.
	 *
	 * @return int The user ID.
	 */
	private function create_user_with_follower() {
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		\get_user_by( 'id', $user_id )->add_cap( 'activitypub' );

		self::factory()->post->create(
			array(
				'post_type'  => Remote_Actors::POST_TYPE,
				'post_date'  => '2020-02-01 12:00:00',
				'meta_input' => array( Followers::FOLLOWER_META_KEY => $user_id ),
			)
		);

		$this->assertSame( 1, Statistics::get_follower_count( $user_id ) );

		return $user_id;
	}

	/**
	 * A month without activity is not stored, also when the user has followers, and a stored
	 * one is removed. A month with activity is stored.
	 *
	 * @covers ::collect_monthly_stats
	 * @covers ::has_activity
	 */
	public function test_collect_monthly_stats_only_stores_months_with_activity() {
		$user_id = $this->create_user_with_follower();

		self::factory()->post->create(
			array(
				'post_author' => $user_id,
				'post_date'   => '2023-04-10 12:00:00',
			)
		);

		Statistics::save_monthly_stats( $user_id, 2023, 3, array( 'posts_count' => 0 ) );

		$stats = Statistics::collect_monthly_stats( $user_id, 2023, 3 );

		$this->assertSame( 1, $stats['followers_total'] );
		$this->assertFalse( Statistics::get_monthly_stats( $user_id, 2023, 3 ) );

		Statistics::collect_monthly_stats( $user_id, 2023, 4 );

		$this->assertSame( 1, Statistics::get_monthly_stats( $user_id, 2023, 4 )['posts_count'] );
	}

	/**
	 * A year without a stored month reports no change in followers.
	 *
	 * @covers ::compile_annual_summary
	 */
	public function test_compile_annual_summary_without_stored_months() {
		$user_id = $this->create_user_with_follower();

		$summary = Statistics::compile_annual_summary( $user_id, 2023 );

		$this->assertSame( 1, $summary['followers_start'] );
		$this->assertSame( 1, $summary['followers_end'] );
		$this->assertSame( 0, $summary['followers_net_change'] );
	}

	/**
	 * On the last days of a month, the month before is still the calendar month before, and the
	 * last twelve months have each month once.
	 *
	 * @covers ::get_rolling_monthly_breakdown
	 * @covers ::get_period_comparison
	 */
	public function test_months_on_the_last_day_of_a_month() {
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );

		foreach ( array( '2026-02-10 12:00:00', '2026-02-20 12:00:00', '2026-03-10 12:00:00' ) as $date ) {
			self::factory()->post->create(
				array(
					'post_author' => $user_id,
					'post_date'   => $date,
				)
			);
		}

		// Move the current time of the site to March 31, 2026. Queries read the time zone from its name.
		\update_option( 'timezone_string', 'UTC' );
		$offset = ( \gmmktime( 12, 0, 0, 3, 31, 2026 ) - \time() ) / HOUR_IN_SECONDS;
		$filter = static function () use ( $offset ) {
			return $offset;
		};
		\add_filter( 'pre_option_gmt_offset', $filter, 11 );

		$months     = Statistics::get_rolling_monthly_breakdown( $user_id );
		$comparison = Statistics::get_period_comparison( $user_id );

		\remove_filter( 'pre_option_gmt_offset', $filter, 11 );

		$this->assertSame( array( 4, 5, 6, 7, 8, 9, 10, 11, 12, 1, 2, 3 ), \wp_list_pluck( $months, 'month' ) );
		$this->assertSame( 2025, $months[0]['year'] );
		$this->assertSame( 2, $months[10]['posts_count'] );
		$this->assertSame( 1, $comparison['posts']['current'] );
		$this->assertSame( -1, $comparison['posts']['change'] );
	}
}
