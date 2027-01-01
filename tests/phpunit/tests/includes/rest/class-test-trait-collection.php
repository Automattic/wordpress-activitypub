<?php
/**
 * Test Collection Trait.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Rest;

use Activitypub\Rest\Collection;

/**
 * Test Collection Trait.
 *
 * @group rest
 * @coversDefaultClass \Activitypub\Rest\Collection
 */
class Test_Trait_Collection extends \WP_UnitTestCase {

	/**
	 * Test class instance.
	 *
	 * @var object
	 */
	protected $instance;

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();

		// Create a test class that uses the trait.
		$this->instance = new class() {
			use Collection;
		};
	}

	/**
	 * Test adding collection links when there's only one page.
	 *
	 * @covers ::prepare_collection_response
	 */
	public function test_prepare_collection_response_single_page() {
		$request = new \WP_REST_Request();
		$request->set_param( 'per_page', 10 );

		$response = array(
			'@context'   => array( 'https://www.w3.org/ns/activitystreams' ),
			'type'       => 'Collection',
			'id'         => 'https://example.org/collection',
			'totalItems' => 5,
			'items'      => array( 'item1', 'item2', 'item3', 'item4', 'item5' ),
		);

		$result = $this->instance->prepare_collection_response( $response, $request );

		// After the change, single-page collections now include pagination links.
		$this->assertArrayHasKey( 'first', $result );
		$this->assertArrayHasKey( 'last', $result );
		$this->assertArrayNotHasKey( 'items', $result, 'Collection (not page) should not have items' );
		$this->assertEquals( 'https://example.org/collection?per_page=10', $result['id'] );
		$this->assertEquals( 'https://example.org/collection?per_page=10&page=1', $result['first'] );
		$this->assertEquals( 'https://example.org/collection?per_page=10&page=1', $result['last'] );
	}

	/**
	 * Test adding collection links for a Collection (not a page).
	 *
	 * @covers ::prepare_collection_response
	 */
	public function test_prepare_collection_response_collection() {
		$request = new \WP_REST_Request();
		$request->set_param( 'per_page', 10 );

		$response = array(
			'type'       => 'Collection',
			'id'         => 'https://example.org/collection',
			'totalItems' => 25,
			'items'      => array( 'item1', 'item2', 'item3' ),
		);

		$result = $this->instance->prepare_collection_response( $response, $request );

		$this->assertEquals( 'Collection', $result['type'] );
		$this->assertEquals( 'https://example.org/collection?per_page=10&page=1', $result['first'] );
		$this->assertEquals( 'https://example.org/collection?per_page=10&page=3', $result['last'] );
		$this->assertArrayNotHasKey( 'items', $result );
		$this->assertArrayNotHasKey( 'orderedItems', $result );
	}

	/**
	 * Test adding collection links for a CollectionPage.
	 *
	 * @covers ::prepare_collection_response
	 */
	public function test_prepare_collection_response_collection_page() {
		$request = new \WP_REST_Request();
		$request->set_param( 'page', 2 );
		$request->set_param( 'per_page', 10 );

		$response = array(
			'type'       => 'Collection',
			'id'         => 'https://example.org/collection',
			'totalItems' => 25,
			'items'      => array( 'item11', 'item12', 'item13' ),
		);

		$result = $this->instance->prepare_collection_response( $response, $request );

		$this->assertEquals( 'CollectionPage', $result['type'] );
		$this->assertEquals( 'https://example.org/collection?per_page=10', $result['partOf'] );
		$this->assertEquals( 'https://example.org/collection?page=2&per_page=10', $result['id'] );
		$this->assertEquals( 'https://example.org/collection?page=1&per_page=10', $result['first'] );
		$this->assertEquals( 'https://example.org/collection?page=3&per_page=10', $result['last'] );
		$this->assertEquals( 'https://example.org/collection?per_page=10&page=3', $result['next'] );
		$this->assertEquals( 'https://example.org/collection?per_page=10&page=1', $result['prev'] );
	}

	/**
	 * Test adding collection links for the first page.
	 *
	 * @covers ::prepare_collection_response
	 */
	public function test_prepare_collection_response_first_page() {
		$request = new \WP_REST_Request();
		$request->set_param( 'page', 1 );
		$request->set_param( 'per_page', 10 );

		$response = array(
			'type'       => 'OrderedCollection',
			'id'         => 'https://example.org/collection',
			'totalItems' => 25,
			'items'      => array( 'item1', 'item2', 'item3' ),
		);

		$result = $this->instance->prepare_collection_response( $response, $request );

		$this->assertEquals( 'OrderedCollectionPage', $result['type'] );
		$this->assertEquals( 'https://example.org/collection?page=1&per_page=10', $result['id'] );
		$this->assertEquals( 'https://example.org/collection?per_page=10&page=2', $result['next'] );
		$this->assertArrayNotHasKey( 'prev', $result );
	}

	/**
	 * Test adding collection links for the last page.
	 *
	 * @covers ::prepare_collection_response
	 */
	public function test_prepare_collection_response_last_page() {
		$request = new \WP_REST_Request();
		$request->set_param( 'page', 3 );
		$request->set_param( 'per_page', 10 );

		$response = array(
			'type'       => 'Collection',
			'id'         => 'https://example.org/collection',
			'totalItems' => 25,
			'items'      => array( 'item21', 'item22', 'item23', 'item24', 'item25' ),
		);

		$result = $this->instance->prepare_collection_response( $response, $request );

		$this->assertEquals( 'CollectionPage', $result['type'] );
		$this->assertEquals( 'https://example.org/collection?page=3&per_page=10', $result['id'] );
		$this->assertEquals( 'https://example.org/collection?per_page=10&page=2', $result['prev'] );
		$this->assertArrayNotHasKey( 'next', $result );
	}

	/**
	 * Test invalid page number.
	 *
	 * @covers ::prepare_collection_response
	 */
	public function test_prepare_collection_response_invalid_page() {
		$request = new \WP_REST_Request();
		$request->set_param( 'page', 5 );
		$request->set_param( 'per_page', 10 );

		// Use non-empty items to test pagination logic (empty items trigger early return).
		$response = array(
			'type'       => 'Collection',
			'id'         => 'https://example.org/collection',
			'totalItems' => 25,
			'items'      => array( 'item1', 'item2' ),
		);

		$result = $this->instance->prepare_collection_response( $response, $request );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertEquals( 'rest_post_invalid_page_number', $result->get_error_code() );
		$this->assertEquals( 400, $result->get_error_data()['status'] );

		// Empty collection with page 1 should return valid response (not an error).
		$request->set_param( 'page', 1 );
		$response['totalItems'] = 0;

		$result = $this->instance->prepare_collection_response( $response, $request );
		$this->assertIsArray( $result );
		$this->assertEquals( 0, $result['totalItems'] );

		// Empty collection with page 2 should return error.
		$request->set_param( 'page', 2 );

		$result = $this->instance->prepare_collection_response( $response, $request );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertEquals( 'rest_post_invalid_page_number', $result->get_error_code() );
		$this->assertEquals( 400, $result->get_error_data()['status'] );
	}

	/**
	 * Test that empty collections skip pagination and return early.
	 *
	 * @covers ::prepare_collection_response
	 */
	public function test_prepare_collection_response_empty_collection() {
		$request = new \WP_REST_Request();
		$request->set_param( 'per_page', 10 );

		$response = array(
			'type'       => 'Collection',
			'id'         => 'https://example.org/collection',
			'totalItems' => 0,
			'items'      => array(),
		);

		$result = $this->instance->prepare_collection_response( $response, $request );

		// Empty collections return early without pagination metadata.
		$this->assertIsArray( $result );
		$this->assertArrayNotHasKey( 'first', $result );
		$this->assertArrayNotHasKey( 'last', $result );
		$this->assertArrayHasKey( '@context', $result );
	}

	/**
	 * Test that pagination links preserve query parameters from original request.
	 *
	 * @covers ::prepare_collection_response
	 */
	public function test_prepare_collection_response_preserves_query_args() {
		$request = new \WP_REST_Request();
		$request->set_param( 'page', 2 );
		$request->set_param( 'per_page', 10 );
		$request->set_param( 'context', 'full' );
		$request->set_param( 'order', 'asc' );

		$response = array(
			'type'         => 'OrderedCollection',
			'id'           => 'https://example.org/collection',
			'totalItems'   => 35,
			'orderedItems' => array( 'item11', 'item12', 'item13' ),
		);

		$result = $this->instance->prepare_collection_response( $response, $request );

		$this->assertEquals( 'OrderedCollectionPage', $result['type'] );
		$this->assertEquals( 'https://example.org/collection?per_page=10&context=full&order=asc', $result['partOf'] );
		$this->assertEquals( 'https://example.org/collection?page=2&per_page=10&context=full&order=asc', $result['id'] );

		// Check that query parameters are preserved in pagination links.
		$this->assertStringContainsString( 'context=full', $result['first'] );
		$this->assertStringContainsString( 'order=asc', $result['first'] );
		$this->assertStringContainsString( 'per_page=10', $result['first'] );
		$this->assertStringContainsString( 'page=1', $result['first'] );

		$this->assertStringContainsString( 'context=full', $result['last'] );
		$this->assertStringContainsString( 'order=asc', $result['last'] );
		$this->assertStringContainsString( 'per_page=10', $result['last'] );
		$this->assertStringContainsString( 'page=4', $result['last'] );

		$this->assertStringContainsString( 'context=full', $result['next'] );
		$this->assertStringContainsString( 'order=asc', $result['next'] );
		$this->assertStringContainsString( 'per_page=10', $result['next'] );
		$this->assertStringContainsString( 'page=3', $result['next'] );

		$this->assertStringContainsString( 'context=full', $result['prev'] );
		$this->assertStringContainsString( 'order=asc', $result['prev'] );
		$this->assertStringContainsString( 'per_page=10', $result['prev'] );
		$this->assertStringContainsString( 'page=1', $result['prev'] );
	}

	/**
	 * Test that the allowed query arguments can be extended through the filter.
	 *
	 * @covers ::prepare_collection_response
	 */
	public function test_prepare_collection_response_query_args_filter() {
		$request = new \WP_REST_Request();
		$request->set_param( 'per_page', 2 );
		$request->set_param( 'custom', 'value' );

		$response = array(
			'type'       => 'OrderedCollection',
			'id'         => 'https://example.org/collection',
			'totalItems' => 5,
			'items'      => array( 'item1', 'item2', 'item3', 'item4', 'item5' ),
		);

		$result = $this->instance->prepare_collection_response( $response, $request );
		$this->assertStringNotContainsString( 'custom=value', $result['first'] );

		$add_custom = static function ( $allowed ) {
			$allowed[] = 'custom';

			return $allowed;
		};
		\add_filter( 'activitypub_rest_collection_query_args', $add_custom );

		$result = $this->instance->prepare_collection_response( $response, $request );

		\remove_filter( 'activitypub_rest_collection_query_args', $add_custom );

		$this->assertStringContainsString( 'custom=value', $result['first'] );
	}

	/**
	 * Test that pagination links preserve query parameters for Collection (non-page) requests.
	 *
	 * @covers ::prepare_collection_response
	 */
	public function test_prepare_collection_response_preserves_query_args_for_collection() {
		$request = new \WP_REST_Request();
		$request->set_param( 'per_page', 2 );
		$request->set_param( 'context', 'full' );
		$request->set_param( 'order', 'desc' );

		$response = array(
			'type'       => 'OrderedCollection',
			'id'         => 'https://example.org/collection',
			'totalItems' => 5,
			'items'      => array( 'item1', 'item2', 'item3', 'item4', 'item5' ),
		);

		$result = $this->instance->prepare_collection_response( $response, $request );

		$this->assertEquals( 'OrderedCollection', $result['type'] );
		$this->assertArrayNotHasKey( 'items', $result );
		$this->assertArrayNotHasKey( 'orderedItems', $result );

		// Check that query parameters are preserved in first and last links.
		$this->assertStringContainsString( 'context=full', $result['first'] );
		$this->assertStringContainsString( 'order=desc', $result['first'] );
		$this->assertStringContainsString( 'per_page=2', $result['first'] );
		$this->assertStringContainsString( 'page=1', $result['first'] );

		$this->assertStringContainsString( 'context=full', $result['last'] );
		$this->assertStringContainsString( 'order=desc', $result['last'] );
		$this->assertStringContainsString( 'per_page=2', $result['last'] );
		$this->assertStringContainsString( 'page=3', $result['last'] );
	}

	/**
	 * Test that every route with a page size accepts at most 100 items per page.
	 *
	 * Loops over every route in the namespace, so a new collection is covered as soon as it is added.
	 *
	 * @coversNothing
	 */
	public function test_every_page_size_has_a_maximum() {
		$checked = 0;

		foreach ( \rest_get_server()->get_routes( ACTIVITYPUB_REST_NAMESPACE ) as $route => $handlers ) {
			foreach ( $handlers as $handler ) {
				if ( ! isset( $handler['args']['per_page'] ) ) {
					continue;
				}

				$request = new \WP_REST_Request( 'GET', $route );
				$request->set_attributes( $handler );

				$this->assertTrue( \rest_validate_request_arg( 100, $request, 'per_page' ), $route );
				$this->assertWPError( \rest_validate_request_arg( 101, $request, 'per_page' ), $route );
				++$checked;
			}
		}

		$this->assertGreaterThan( 0, $checked );
	}
}
