<?php
/**
 * Test file for OAuth Server class.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\OAuth;

use Activitypub\OAuth\Client;
use Activitypub\OAuth\Scope;
use Activitypub\OAuth\Server;
use Activitypub\OAuth\Token;
use Activitypub\Post_Types;

require_once AP_TESTS_DIR . '/includes/functions-login-page-stubs.php';

/**
 * Test class for OAuth Server.
 *
 * @coversDefaultClass \Activitypub\OAuth\Server
 *
 * @group activitypub
 * @group oauth
 */
class Test_Server extends \WP_UnitTestCase {

	/**
	 * Test user ID.
	 *
	 * @var int
	 */
	protected $user_id;

	/**
	 * Test client ID.
	 *
	 * @var string
	 */
	protected $client_id;

	/**
	 * A valid access token string for the test user.
	 *
	 * @var string
	 */
	protected $access_token;

	/**
	 * Original `rest_route` query var, restored on tear down.
	 *
	 * @var mixed
	 */
	protected $original_rest_route;

	/**
	 * Set up the test.
	 */
	public function set_up() {
		parent::set_up();

		\update_option( 'activitypub_api', true );
		Post_Types::register_oauth_post_types();

		$this->user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		\get_user_by( 'id', $this->user_id )->add_cap( 'activitypub' );

		$client          = Client::register(
			array(
				'name'          => 'Test Client',
				'redirect_uris' => array( 'https://example.com/callback' ),
			)
		);
		$this->client_id = $client['client_id'];

		$token              = Token::create( $this->user_id, $this->client_id, array( Scope::READ ) );
		$this->access_token = $token['access_token'];

		global $wp;
		$this->original_rest_route = $wp->query_vars['rest_route'] ?? null;
	}

	/**
	 * Tear down the test.
	 */
	public function tear_down() {
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
		\delete_option( 'activitypub_api' );

		global $wp;
		if ( null === $this->original_rest_route ) {
			unset( $wp->query_vars['rest_route'] );
		} else {
			$wp->query_vars['rest_route'] = $this->original_rest_route;
		}

		// Reset the static OAuth session so it does not leak into later tests.
		Server::authenticate_oauth( null );

		\wp_set_current_user( 0 );

		if ( $this->client_id ) {
			Client::delete( $this->client_id );
		}

		parent::tear_down();
	}

	/**
	 * Present the test user's bearer token on the request.
	 */
	private function set_bearer_header() {
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->access_token;
	}

	/**
	 * Set the REST route the request is dispatching to.
	 *
	 * @param string|null $route The route, or null to clear it (non-REST context).
	 */
	private function set_rest_route( $route ) {
		global $wp;
		if ( null === $route ) {
			unset( $wp->query_vars['rest_route'] );
		} else {
			$wp->query_vars['rest_route'] = $route;
		}
	}

	/**
	 * A valid bearer token must not authenticate core REST routes.
	 *
	 * Regression test: honoring the token on `/wp/v2/*` would grant a full,
	 * unscoped session, letting a `read`-only client write content (CWE-863).
	 *
	 * @covers ::authenticate_oauth
	 */
	public function test_bearer_token_ignored_on_core_rest_route() {
		$this->set_bearer_header();
		$this->set_rest_route( '/wp/v2/posts' );

		$result = Server::authenticate_oauth( null );

		$this->assertNull( $result, 'OAuth must not authenticate core REST routes.' );
		$this->assertFalse( Server::is_oauth_request(), 'No OAuth session should be established.' );
		$this->assertSame( 0, \get_current_user_id(), 'The current user must not be set from the token.' );
	}

	/**
	 * Nothing is hooked while the API is disabled, and the cleanup job is not scheduled.
	 *
	 * The `init` action is registered unconditionally at `plugins_loaded`; the setting is
	 * read here, once the site context is settled.
	 *
	 * @covers ::init
	 */
	public function test_init_hooks_nothing_when_api_disabled() {
		\delete_option( 'activitypub_api' );
		\remove_filter( 'rest_authentication_errors', array( Server::class, 'authenticate_oauth' ), 20 );
		\wp_clear_scheduled_hook( 'activitypub_oauth_cleanup' );

		Server::init();

		$this->assertFalse( \has_filter( 'rest_authentication_errors', array( Server::class, 'authenticate_oauth' ) ) );
		$this->assertFalse( \has_filter( 'rest_pre_dispatch', array( Server::class, 'restrict_to_plugin_routes' ) ) );
		$this->assertFalse( \wp_next_scheduled( 'activitypub_oauth_cleanup' ) );
	}

	/**
	 * The authentication filter and the cleanup job are set up while the API is enabled.
	 *
	 * @covers ::init
	 */
	public function test_init_hooks_authentication_when_api_enabled() {
		\remove_filter( 'rest_authentication_errors', array( Server::class, 'authenticate_oauth' ), 20 );
		\wp_clear_scheduled_hook( 'activitypub_oauth_cleanup' );

		Server::init();

		$this->assertSame( 20, \has_filter( 'rest_authentication_errors', array( Server::class, 'authenticate_oauth' ) ) );
		$this->assertSame( 10, \has_filter( 'rest_pre_dispatch', array( Server::class, 'restrict_to_plugin_routes' ) ) );
		$this->assertNotFalse( \has_action( 'activitypub_oauth_cleanup', array( Server::class, 'cleanup' ) ) );
		$this->assertNotFalse( \wp_next_scheduled( 'activitypub_oauth_cleanup' ) );

		\remove_filter( 'rest_authentication_errors', array( Server::class, 'authenticate_oauth' ), 20 );
		\remove_filter( 'rest_pre_dispatch', array( Server::class, 'restrict_to_plugin_routes' ), 10 );
		\remove_action( 'activitypub_oauth_cleanup', array( Server::class, 'cleanup' ) );
		\wp_clear_scheduled_hook( 'activitypub_oauth_cleanup' );
	}

	/**
	 * A prior authentication error on a core route must be preserved untouched.
	 *
	 * @covers ::authenticate_oauth
	 */
	public function test_bearer_token_preserves_prior_result_on_core_rest_route() {
		$this->set_bearer_header();
		$this->set_rest_route( '/wp/v2/users/me' );

		$prior  = new \WP_Error( 'some_prior_error', 'Prior error.' );
		$result = Server::authenticate_oauth( $prior );

		$this->assertSame( $prior, $result, 'The incoming result must be returned unchanged.' );
		$this->assertFalse( Server::is_oauth_request() );
	}

	/**
	 * A valid bearer token authenticates the plugin's own REST namespace.
	 *
	 * @covers ::authenticate_oauth
	 */
	public function test_bearer_token_authenticates_activitypub_route() {
		$this->set_bearer_header();
		$this->set_rest_route( '/' . ACTIVITYPUB_REST_NAMESPACE . '/actors/' . $this->user_id . '/outbox' );

		$result = Server::authenticate_oauth( null );

		$this->assertTrue( $result, 'OAuth must authenticate ActivityPub routes.' );
		$this->assertTrue( Server::is_oauth_request() );
		$this->assertSame( $this->user_id, \get_current_user_id() );
	}

	/**
	 * A bearer token must not authenticate a user who is not enabled for ActivityPub.
	 *
	 * @covers ::authenticate_oauth
	 */
	public function test_bearer_token_rejected_for_user_without_activitypub_capability() {
		\get_user_by( 'id', $this->user_id )->remove_cap( 'activitypub' );
		$this->set_bearer_header();
		$this->set_rest_route( '/' . ACTIVITYPUB_REST_NAMESPACE . '/proxy' );

		$result = Server::authenticate_oauth( null );

		$this->assertWPError( $result );
		$this->assertSame( 'activitypub_user_not_enabled', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
		$this->assertFalse( Server::is_oauth_request() );
		$this->assertSame( 0, \get_current_user_id() );
	}

	/**
	 * A look-alike namespace prefix must not be treated as an ActivityPub route.
	 *
	 * @covers ::authenticate_oauth
	 */
	public function test_bearer_token_ignored_on_lookalike_namespace() {
		$this->set_bearer_header();
		$this->set_rest_route( '/' . ACTIVITYPUB_REST_NAMESPACE . 'evil/steal' );

		$result = Server::authenticate_oauth( null );

		$this->assertNull( $result );
		$this->assertFalse( Server::is_oauth_request() );
		$this->assertSame( 0, \get_current_user_id() );
	}

	/**
	 * The route is read before it is normalized, so only the registered spelling is known here.
	 * A token on another spelling of a plugin route is not accepted.
	 *
	 * @covers ::authenticate_oauth
	 */
	public function test_bearer_token_ignored_on_another_spelling_of_a_route() {
		$this->set_bearer_header();

		$namespaces = array(
			\strtoupper( ACTIVITYPUB_REST_NAMESPACE ),
			\str_replace( '.', 'x', ACTIVITYPUB_REST_NAMESPACE ),
		);

		foreach ( $namespaces as $namespace ) {
			$this->set_rest_route( '/' . $namespace . '/oauth/revoke' );

			$this->assertNull( Server::authenticate_oauth( null ), $namespace );
			$this->assertFalse( Server::is_oauth_request(), $namespace );
			$this->assertSame( 0, \get_current_user_id(), $namespace );
		}
	}

	/**
	 * An invalid bearer token must not turn the client configuration (FEP-65ca) into a 401.
	 *
	 * @covers ::authenticate_oauth
	 */
	public function test_bearer_token_ignored_on_client_config() {
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer invalid-token';

		foreach ( array( 'client-config', 'client-config/1.0' ) as $path ) {
			$this->set_rest_route( '/' . ACTIVITYPUB_REST_NAMESPACE . '/' . $path );

			$result = Server::authenticate_oauth( null );

			$this->assertNull( $result, \sprintf( 'An invalid token must not fail %s.', $path ) );
			$this->assertFalse( Server::is_oauth_request() );
			$this->assertSame( 0, \get_current_user_id() );
		}
	}

	/**
	 * Outside REST dispatch (e.g. outbox permalinks) the token still authenticates.
	 *
	 * @covers ::authenticate_oauth
	 */
	public function test_bearer_token_authenticates_non_rest_request() {
		$this->set_bearer_header();
		$this->set_rest_route( null );

		$result = Server::authenticate_oauth( null );

		$this->assertTrue( $result, 'Direct (non-REST) callers must still authenticate.' );
		$this->assertTrue( Server::is_oauth_request() );
		$this->assertSame( $this->user_id, \get_current_user_id() );
	}

	/**
	 * The guard lets non-OAuth requests through.
	 *
	 * @covers ::deny_if_oauth
	 */
	public function test_deny_if_oauth_allows_non_oauth_request() {
		$this->assertNull( Server::deny_if_oauth() );
	}

	/**
	 * The guard blocks requests authenticated with a bearer token.
	 *
	 * Protects the plugin's capability-gated admin endpoints from scoped C2S tokens.
	 *
	 * @covers ::deny_if_oauth
	 */
	public function test_deny_if_oauth_blocks_oauth_request() {
		$this->set_bearer_header();
		$this->set_rest_route( '/' . ACTIVITYPUB_REST_NAMESPACE . '/actors/' . $this->user_id . '/outbox' );
		Server::authenticate_oauth( null );

		$result = Server::deny_if_oauth();

		$this->assertWPError( $result );
		$this->assertSame( 'activitypub_oauth_not_allowed', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
	}

	/**
	 * A token without the scope a route requires opens no route a logged-out request cannot.
	 *
	 * A bearer token logs its user in whatever it was consented to, so a permission check that
	 * settles for a login or a capability lets the token in without its scope. `push` is granted
	 * but no route requires it, so a token holding only `push` must get no further than a
	 * logged-out request on any route of the plugin's namespace. The token belongs to an
	 * administrator, so a check on any capability shows up here. A new route fails until it
	 * checks a scope or is listed below.
	 *
	 * @covers ::check_oauth_permission
	 * @covers ::permits_scope
	 */
	public function test_token_without_scope_opens_no_route() {
		$namespace = '/' . ACTIVITYPUB_REST_NAMESPACE;

		// Revocation and introspection authenticate the client with any token it holds (RFC 7009, RFC 7662).
		$token_is_enough = array(
			$namespace . '/oauth/revoke',
			$namespace . '/oauth/introspect',
		);

		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		\get_user_by( 'id', $admin_id )->add_cap( 'activitypub' );
		$push_token = Token::create( $admin_id, $this->client_id, array( Scope::PUSH ) );

		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		\do_action( 'rest_api_init' );
		$routes = $wp_rest_server->get_routes();

		// Every permission check runs as WordPress runs it: an error, false or null refuses.
		$grants = function ( $handler, $method, $route ) use ( $admin_id ) {
			if ( empty( $handler['permission_callback'] ) ) {
				return true;
			}

			// A new request per caller: the rate limit remembers its answer per request.
			$request = new \WP_REST_Request( $method, $route );
			$request->set_url_params(
				array(
					'user_id' => $admin_id,
					'id'      => 'https://remote.example/users/alice',
				)
			);

			$result = \call_user_func( $handler['permission_callback'], $request );

			return ! \is_wp_error( $result ) && false !== $result && null !== $result;
		};

		$opened = array();
		foreach ( $routes as $route => $handlers ) {
			if ( $route !== $namespace && 0 !== \strpos( $route, $namespace . '/' ) ) {
				continue;
			}

			foreach ( $handlers as $handler ) {
				foreach ( \array_keys( $handler['methods'] ) as $method ) {
					unset( $_SERVER['HTTP_AUTHORIZATION'] );
					Server::authenticate_oauth( null );
					\wp_set_current_user( 0 );
					$logged_out = $grants( $handler, $method, $route );

					$_SERVER['HTTP_AUTHORIZATION'] = \sprintf( 'Bearer %s', $push_token['access_token'] );
					$this->set_rest_route( $namespace );
					$this->assertTrue( Server::authenticate_oauth( null ), 'The token logs its user in, as on a real request.' );
					$with_token = $grants( $handler, $method, $route );

					if ( $with_token && ! $logged_out && ! \in_array( $route, $token_is_enough, true ) ) {
						$opened[] = \sprintf( '%s %s', $method, $route );
					}
				}
			}
		}

		$wp_rest_server = null;

		$this->assertSame( array(), \array_diff( $token_is_enough, \array_keys( $routes ) ), 'Every route listed as deliberately open to any token is registered.' );
		$this->assertSame( array(), $opened, 'These routes let a token in without the scope they require.' );
	}

	/**
	 * The consent page refuses an account that is not enabled for ActivityPub.
	 *
	 * `login_form_authorize()` ends in `exit`, which a test cannot cross, so the refusal is read at the
	 * `status_header` filter that the gate reaches before it renders anything.
	 *
	 * @covers ::login_form_authorize
	 */
	public function test_login_form_authorize_refuses_an_account_without_the_capability() {
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		\wp_set_current_user( $subscriber );

		$stop = static function ( $header, $code ): void {
			throw new \Exception( \esc_html( 'status:' . $code ) );
		};
		\add_filter( 'status_header', $stop, 10, 2 );

		$status = 'nothing';

		try {
			Server::login_form_authorize();
		} catch ( \Exception $e ) {
			$status = $e->getMessage();
		}

		\remove_filter( 'status_header', $stop, 10 );

		$this->assertSame( 'status:403', $status, 'A subscriber never reaches the consent form.' );
	}

	/**
	 * The consent page does nothing while the API is off.
	 *
	 * A logged-out visitor is sent to the login screen when the page is handled, so the redirect
	 * shows whether the handler ran.
	 *
	 * @covers ::login_form_authorize
	 */
	public function test_login_form_authorize_needs_the_api() {
		\delete_option( 'activitypub_api' );
		\wp_set_current_user( 0 );

		$stop = static function (): void {
			throw new \Exception( 'redirect' );
		};
		\add_filter( 'wp_redirect', $stop );

		$result = 'nothing';

		try {
			Server::login_form_authorize();
		} catch ( \Exception $e ) {
			$result = $e->getMessage();
		}

		\remove_filter( 'wp_redirect', $stop );

		$this->assertSame( 'nothing', $result );
	}

	/**
	 * The authorization form provides a logout URL that keeps the OAuth request.
	 *
	 * The request parameters must survive the logout round trip exactly, even
	 * when they carry reserved characters.
	 *
	 * @covers ::render_authorize_form
	 */
	public function test_authorize_form_logout_url_preserves_request() {
		\wp_set_current_user( $this->user_id );

		$state = 'abc&def+ghi?jkl/xyz';

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Simulated authorization request.
		$original_get = $_GET;
		$get_params   = array(
			'client_id'             => $this->client_id,
			'redirect_uri'          => 'https://example.com/callback',
			'scope'                 => 'read',
			'state'                 => $state,
			'code_challenge'        => 'challenge',
			'code_challenge_method' => 'S256',
		);
		$_GET         = $get_params;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$method = new \ReflectionMethod( Server::class, 'render_authorize_form' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		ob_start();
		$method->invoke( null );
		$output = ob_get_clean();
		$_GET   = $original_get;

		$form_url = \add_query_arg(
			\array_merge( array( 'action' => 'activitypub_authorize' ), \array_map( 'rawurlencode', $get_params ) ),
			\wp_login_url()
		);

		$this->assertStringContainsString( 'Not you? Log in as a different user.', $output );
		$this->assertStringContainsString( 'href="' . \esc_url( \wp_logout_url( $form_url ) ) . '"', $output );

		// Walk the logout link the way a browser does: read the target, then its query.
		$this->assertSame( 1, \preg_match( '/<a href="([^"]+)">\s*Not you\?/', $output, $matches ) );

		\parse_str( (string) \wp_parse_url( \html_entity_decode( $matches[1], \ENT_QUOTES ), \PHP_URL_QUERY ), $logout_query );
		$this->assertArrayHasKey( 'redirect_to', $logout_query );

		\parse_str( (string) \wp_parse_url( $logout_query['redirect_to'], \PHP_URL_QUERY ), $form_query );

		$expected = \array_merge( array( 'action' => 'activitypub_authorize' ), $get_params );
		$this->assertSame( $expected, $form_query, 'Every OAuth parameter must survive the logout round trip.' );
	}

	/**
	 * A request authenticated by a token is only dispatched to the plugin's own routes.
	 *
	 * Core dispatches embedded links and batch requests as the same user, past the route the
	 * token was checked against.
	 *
	 * @covers ::restrict_to_plugin_routes
	 */
	public function test_token_request_is_only_dispatched_to_plugin_routes() {
		$server      = new \WP_REST_Server();
		$core_route  = new \WP_REST_Request( 'GET', '/wp/v2/users' );
		$own_route   = new \WP_REST_Request( 'GET', '/' . ACTIVITYPUB_REST_NAMESPACE . '/actors/' . $this->user_id );
		$lookalike   = new \WP_REST_Request( 'GET', '/' . ACTIVITYPUB_REST_NAMESPACE . '-other/actors' );
		$not_a_token = Server::restrict_to_plugin_routes( null, $server, $core_route );

		$this->set_bearer_header();
		$this->set_rest_route( '/' . ACTIVITYPUB_REST_NAMESPACE . '/proxy' );
		Server::authenticate_oauth( null );

		$this->assertNull( $not_a_token, 'A request without a token is not affected.' );
		$this->assertNull( Server::restrict_to_plugin_routes( null, $server, $own_route ), 'The plugin route is dispatched.' );

		foreach ( array( $core_route, $lookalike ) as $request ) {
			$result = Server::restrict_to_plugin_routes( null, $server, $request );
			$this->assertWPError( $result, $request->get_route() );
			$this->assertSame( 'activitypub_oauth_not_allowed', $result->get_error_code() );
			$this->assertSame( 403, $result->get_error_data()['status'] );
		}
	}

	/**
	 * Only this class authenticates a Bearer token, so the user and the token are always set together.
	 *
	 * A permission callback that logs a user in on its own leaves the request without a token, and
	 * every check that tells an app from a browser session then takes it for a browser session.
	 *
	 * @covers ::authenticate_oauth
	 * @covers ::is_oauth_request
	 */
	public function test_no_permission_callback_sets_a_user_without_the_token() {
		global $wp_rest_server;
		$wp_rest_server = new \Spy_REST_Server();
		\do_action( 'rest_api_init', $wp_rest_server );

		$routes = $wp_rest_server->get_routes( ACTIVITYPUB_REST_NAMESPACE );

		try {
			$this->assertArrayHasKey( '/' . ACTIVITYPUB_REST_NAMESPACE . '/oauth/revoke', $routes, 'The OAuth routes are part of the check.' );

			foreach ( $routes as $route => $handlers ) {
				foreach ( $handlers as $handler ) {
					if ( empty( $handler['permission_callback'] ) ) {
						continue;
					}

					// Start every callback logged out and without a token.
					unset( $_SERVER['HTTP_AUTHORIZATION'] );
					Server::authenticate_oauth( null );
					\wp_set_current_user( 0 );
					$this->set_bearer_header();

					$method = \array_key_first( $handler['methods'] );
					\call_user_func( $handler['permission_callback'], new \WP_REST_Request( $method, $route ) );

					$this->assertTrue(
						0 === \get_current_user_id() || Server::is_oauth_request(),
						\sprintf( 'The permission callback of %s %s set a user without the token.', $method, $route )
					);
				}
			}
		} finally {
			$wp_rest_server = null;
		}
	}
}
