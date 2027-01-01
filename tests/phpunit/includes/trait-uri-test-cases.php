<?php
/**
 * Shared URI cases for collection save and lookup tests.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests;

use Activitypub\Post_Types;

/**
 * URI fixtures used by the collection tests.
 */
trait Uri_Test_Cases {
	/**
	 * URLs containing individual special characters and combinations.
	 *
	 * @return array<string, string[]> Test cases.
	 */
	public function uri_provider() {
		return array(
			'plain'                      => array( 'https://example.com/uri-test/plain' ),
			'ampersand'                  => array( 'https://example.com/uri-test/?a=1&b=2' ),
			'multiple ampersands'        => array( 'https://example.com/uri-test/?a=1&b=2&c=3' ),
			'apostrophe'                 => array( "https://example.com/uri-test/o'brien" ),
			'apostrophe and ampersand'   => array( "https://example.com/uri-test/o'brien?a=1&b=2" ),
			'percent encoded characters' => array( 'https://example.com/uri-test/o%27brien?value=%26%22' ),
			'encoded and raw characters' => array( 'https://example.com/uri-test/o%27brien?value=%26&b=2#fragment' ),
			'literal named entity'       => array( 'https://example.com/uri-test/?a=1&amp;b=2' ),
			'literal numeric entity'     => array( 'https://example.com/uri-test/?a=1&#038;b=2' ),
		);
	}

	/**
	 * Pairs of a stored ID and a different ID that the database collation treats as equal.
	 *
	 * @return array<string, string[]> Test cases: stored ID, requested ID.
	 */
	public function lookalike_uri_provider() {
		return array(
			'accent in host'          => array( 'https://bücher.example/uri-test/note', 'https://bucher.example/uri-test/note' ),
			'accent and case in host' => array( 'https://BÜCHER.example/uri-test/note', 'https://bucher.example/uri-test/note' ),
			'accent in path'          => array( 'https://example.com/uri-test/café', 'https://example.com/uri-test/cafe' ),
			'case in path'            => array( 'https://example.com/uri-test/Note', 'https://example.com/uri-test/note' ),
		);
	}

	/**
	 * Pairs of a stored ID and a different ID that URL escaping turns into the stored one, or that is stored the same way.
	 *
	 * @return array<string, string[]> Test cases: stored ID, requested ID.
	 */
	public function escaped_uri_provider() {
		return array(
			'caret dropped'    => array( 'https://example.com/uri-test/note', 'https://example.com/uri-test/note^' ),
			'backtick dropped' => array( 'https://example.com/uri-test/note', 'https://example.com/uri-test/note`' ),
			'braces dropped'   => array( 'https://example.com/uri-test/note', 'https://example.com/uri-test/{note}' ),
			'quote dropped'    => array( 'https://example.com/uri-test/note', 'https://example.com/uri-test/no"te' ),
			'entity rewritten' => array( 'https://example.com/uri-test/?x=1&y=2', 'https://example.com/uri-test/?x=1&#38;y=2' ),
			'named entity'     => array( 'https://example.com/uri-test/?a=1&b=2', 'https://example.com/uri-test/?a=1&amp;b=2' ),
			'numeric entity'   => array( 'https://example.com/uri-test/?a=1&b=2', 'https://example.com/uri-test/?a=1&#038;b=2' ),
		);
	}

	/**
	 * Pairs of a stored handle and a different handle that the database collation treats as equal.
	 *
	 * @return array<string, string[]> Test cases: stored handle, requested handle.
	 */
	public function lookalike_acct_provider() {
		return array(
			'accent in host' => array( 'alice@bücher.example', 'alice@bucher.example' ),
			'accent in user' => array( 'älice@example.com', 'alice@example.com' ),
		);
	}

	/**
	 * Pairs of a stored handle and a handle that only differs in case, which is the same handle.
	 *
	 * @return array<string, string[]> Test cases: stored handle, requested handle.
	 */
	public function same_acct_provider() {
		return array(
			'case in user' => array( 'alice@example.com', 'Alice@example.com' ),
			'case in host' => array( 'alice@example.com', 'alice@Example.COM' ),
			'case of both' => array( 'Alice@Example.com', 'aLICE@example.COM' ),
		);
	}

	/**
	 * Run a callback in which an update rewrites the `guid`, as it did before the plugin kept it.
	 *
	 * Sites still hold rows that core rewrote on an update, and every lookup has to find them.
	 * The test case restores the hooks if the callback fails.
	 *
	 * @param callable $callback The code to run.
	 *
	 * @return mixed What the callback returns.
	 */
	protected function with_rewritten_guid( $callback ) {
		\remove_filter( 'wp_insert_post_data', array( Post_Types::class, 'keep_guid' ) );
		$result = $callback();
		// The registration of Post_Types::init().
		\add_filter( 'wp_insert_post_data', array( Post_Types::class, 'keep_guid' ), 10, 4 );

		return $result;
	}

	/**
	 * Run a callback with the `post_guid` display filters that WordPress adds in wp-admin.
	 *
	 * In wp-admin, including `admin-ajax.php`, default-filters.php also runs `wp_strip_all_tags()`
	 * and `wp_kses_data()` on `post_guid`, and every `wp_update_post()` writes the guid back through
	 * them. The tests run outside wp-admin, so these filters are not registered by default.
	 *
	 * @param callable $callback The code to run as if in wp-admin.
	 *
	 * @return mixed What the callback returns.
	 */
	protected function with_admin_guid_filters( $callback ) {
		\add_filter( 'post_guid', 'wp_strip_all_tags' );
		\add_filter( 'post_guid', 'wp_kses_data' );

		try {
			return $this->with_rewritten_guid( $callback );
		} finally {
			\remove_filter( 'post_guid', 'wp_strip_all_tags' );
			\remove_filter( 'post_guid', 'wp_kses_data' );
		}
	}

	/**
	 * Build an actor fixture with the supplied identifier.
	 *
	 * @param string $uri Actor ID.
	 * @return array Actor data.
	 */
	protected function actor_for_uri( $uri ) {
		return array(
			'id'                => $uri,
			'type'              => 'Person',
			'url'               => $uri,
			'inbox'             => 'https://example.com/inbox',
			'preferredUsername' => 'uri-test',
		);
	}
}
