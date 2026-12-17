<?php
/**
 * Post Types class for consolidating all custom post type and related meta registrations.
 *
 * @package Activitypub
 */

namespace Activitypub;

use Activitypub\Activity\Activity;
use Activitypub\Collection\Extra_Fields;
use Activitypub\Collection\Followers;
use Activitypub\Collection\Following;
use Activitypub\Collection\Inbox;
use Activitypub\Collection\Outbox;
use Activitypub\Collection\Remote_Actors;
use Activitypub\Collection\Remote_Posts;
use Activitypub\OAuth\Client;
use Activitypub\OAuth\Scope;
use Activitypub\OAuth\Token;
use Activitypub\Rest\Reader_Terms_Controller;
use Activitypub\Rest\Remote_Actors_Controller;
use Activitypub\Rest\Remote_Posts_Controller;

/**
 * Post Types class.
 */
class Post_Types {
	/**
	 * The capabilities of post types only the plugin writes.
	 *
	 * Nobody may create, edit, publish or delete their posts, not through XML-RPC, the REST API or
	 * the admin: what the plugin stores there is sent or trusted later. The plugin writes them
	 * without a capability check. Reading is left to core.
	 *
	 * @var string[]
	 */
	const LOCKED_CAPABILITIES = array(
		'create_posts'           => 'do_not_allow',
		'edit_posts'             => 'do_not_allow',
		'edit_others_posts'      => 'do_not_allow',
		'edit_private_posts'     => 'do_not_allow',
		'edit_published_posts'   => 'do_not_allow',
		'publish_posts'          => 'do_not_allow',
		'delete_posts'           => 'do_not_allow',
		'delete_others_posts'    => 'do_not_allow',
		'delete_private_posts'   => 'do_not_allow',
		'delete_published_posts' => 'do_not_allow',
	);

	/**
	 * Initialize the class, registering all custom post types and post meta.
	 *
	 * @return void
	 */
	public static function init() {
		\add_action( 'init', array( self::class, 'register_remote_actors_post_type' ), 11 );
		\add_action( 'init', array( self::class, 'register_inbox_post_type' ), 11 );
		\add_action( 'init', array( self::class, 'register_outbox_post_type' ), 11 );
		\add_action( 'init', array( self::class, 'register_post_post_type' ), 11 );
		\add_action( 'init', array( self::class, 'register_extra_fields_post_types' ), 11 );
		\add_action( 'init', array( self::class, 'register_activitypub_post_meta' ), 11 );
		\add_action( 'init', array( self::class, 'register_oauth_post_types' ), 11 );
		\add_action( 'init', array( self::class, 'register_tombstone_post_type' ), 11 );

		\add_action( 'rest_api_init', array( self::class, 'register_ap_actor_rest_field' ) );
		\add_action( 'rest_api_init', array( self::class, 'register_ap_post_actor_rest_field' ) );
		\add_action( 'rest_api_init', array( self::class, 'register_ap_post_rest_params' ) );

		\add_filter( 'rest_ap_post_query', array( self::class, 'filter_ap_post_by_user' ), 10, 2 );
		\add_filter( 'rest_ap_object_type_query', array( self::class, 'filter_object_type_by_user' ), 10, 2 );
		\add_filter( 'rest_ap_tag_query', array( self::class, 'filter_tag_by_user' ), 10, 2 );
		\add_filter( 'rest_ap_object_type_collection_params', array( self::class, 'register_object_type_user_param' ) );
		\add_filter( 'rest_ap_tag_collection_params', array( self::class, 'register_object_type_user_param' ) );

		\add_filter( 'activitypub_get_actor_extra_fields', array( Extra_Fields::class, 'default_actor_extra_fields' ), 10, 2 );

		\add_filter( 'add_post_metadata', array( self::class, 'prevent_empty_post_meta' ), 10, 4 );
		\add_filter( 'update_post_metadata', array( self::class, 'prevent_empty_post_meta' ), 10, 4 );

		// Add support for ActivityPub to custom post types.
		foreach ( \get_option( 'activitypub_support_post_types', array( 'post' ) ) as $post_type ) {
			\add_post_type_support( $post_type, 'activitypub' );
		}

		\add_filter( 'pre_do_shortcode_tag', array( self::class, 'skip_remote_post_shortcodes' ), 10, 4 );
		\add_filter( 'wp_insert_post_data', array( self::class, 'keep_guid' ), 10, 4 );
	}

	/**
	 * Keep the stored `guid` of a post whose `guid` is an ActivityPub ID when the post is updated.
	 *
	 * On every update, core writes the `guid` back as its `display` filters return it. That
	 * spelling depends on the request and on the WordPress version, so each row would end up in
	 * one of several forms.
	 *
	 * @since unreleased
	 *
	 * @param array $data                The slashed post data that will be stored.
	 * @param array $postarr             The sanitized post data.
	 * @param array $unsanitized_postarr The post data as passed to `wp_insert_post()`.
	 * @param bool  $update              Whether an existing post is updated.
	 *
	 * @return array The post data, with the stored `guid` on an update.
	 */
	public static function keep_guid( $data, $postarr, $unsanitized_postarr, $update ) {
		if ( ! $update ) {
			return $data;
		}

		if ( \in_array( $data['post_type'], array( Remote_Actors::POST_TYPE, Remote_Posts::POST_TYPE, Inbox::POST_TYPE, Outbox::POST_TYPE ), true ) ) {
			// Core unslashes the data after this filter.
			$data['guid'] = \wp_slash( \get_post_field( 'guid', $postarr['ID'], 'raw' ) );
		}

		return $data;
	}

	/**
	 * Keep the shortcodes in a post from another server as text.
	 *
	 * New posts are stored encoded by {@see Sanitize::content()}, posts stored before that are not.
	 * Every shortcode runs through this filter, `[embed]` too.
	 *
	 * @since unreleased
	 *
	 * @param false|string $output The output to short-circuit with, false to run the shortcode.
	 * @param string       $tag    The shortcode name.
	 * @param array|string $attr   The shortcode attributes.
	 * @param array        $m      The regular expression match of the shortcode.
	 *
	 * @return false|string The shortcode as text in a post from another server, else `$output`.
	 */
	public static function skip_remote_post_shortcodes( $output, $tag, $attr, $m ) {
		return is_ap_post( \get_post() ) ? $m[0] : $output;
	}

	/**
	 * Register the Remote Actors post type and its meta.
	 *
	 * @return void
	 */
	public static function register_remote_actors_post_type() {
		\register_post_type(
			Remote_Actors::POST_TYPE,
			array(
				'labels'                => array(
					'name'          => \_x( 'Followers', 'post_type plural name', 'activitypub' ),
					'singular_name' => \_x( 'Follower', 'post_type single name', 'activitypub' ),
				),
				'public'                => false,
				'capabilities'          => array(
					'create_posts' => false,
				),
				'show_in_rest'          => true,
				'rest_controller_class' => Remote_Actors_Controller::class,
				'hierarchical'          => false,
				'rewrite'               => false,
				'query_var'             => false,
				'delete_with_user'      => false,
				'can_export'            => true,
				'supports'              => array( 'custom-fields' ),
			)
		);

		// Register meta for Remote Actors post type.
		\register_post_meta(
			Remote_Actors::POST_TYPE,
			'_activitypub_inbox',
			array(
				'type'              => 'string',
				'single'            => true,
				'sanitize_callback' => 'sanitize_url',
			)
		);

		\register_post_meta(
			Remote_Actors::POST_TYPE,
			'_activitypub_errors',
			array(
				'type'              => 'string',
				'single'            => false,
				'sanitize_callback' => 'sanitize_text_field',
			)
		);

		\register_post_meta(
			Remote_Actors::POST_TYPE,
			Followers::FOLLOWER_META_KEY,
			array(
				'type'              => 'string',
				'single'            => false,
				'sanitize_callback' => 'sanitize_text_field',
			)
		);
	}

	/**
	 * Register the Inbox post type and its meta.
	 *
	 * @return void
	 */
	public static function register_inbox_post_type() {
		\register_post_type(
			Inbox::POST_TYPE,
			array(
				'labels'              => array(
					'name'          => \_x( 'Inbox', 'post_type plural name', 'activitypub' ),
					'singular_name' => \_x( 'Inbox Item', 'post_type single name', 'activitypub' ),
				),
				'capabilities'        => self::LOCKED_CAPABILITIES,
				'map_meta_cap'        => true,
				'public'              => false,
				'show_in_rest'        => false,
				'rewrite'             => false,
				'query_var'           => false,
				'supports'            => array( 'title', 'editor', 'author', 'custom-fields' ),
				'delete_with_user'    => true,
				'can_export'          => true,
				'exclude_from_search' => true,
			)
		);

		// Register meta for Inbox post type.
		\register_post_meta(
			Inbox::POST_TYPE,
			'_activitypub_object_id',
			array(
				'type'              => 'string',
				'single'            => true,
				'description'       => 'The ID (ActivityPub URI) of the object that the inbox item is about.',
				'sanitize_callback' => 'sanitize_url',
			)
		);

		\register_post_meta(
			Inbox::POST_TYPE,
			'_activitypub_activity_type',
			array(
				'type'              => 'string',
				'description'       => 'The type of the activity',
				'single'            => true,
				'show_in_rest'      => true,
				'sanitize_callback' => static function ( $value ) {
					$schema = array(
						'type'    => 'string',
						'enum'    => Activity::TYPES,
						'default' => 'Create',
					);

					if ( \is_wp_error( \rest_validate_enum( $value, $schema, '' ) ) ) {
						return $schema['default'];
					}

					return $value;
				},
			)
		);

		\register_post_meta(
			Inbox::POST_TYPE,
			'_activitypub_activity_remote_actor',
			array(
				'type'              => 'string',
				'single'            => true,
				'description'       => 'The ID (ActivityPub URI) of the remote actor that sent the activity.',
				'sanitize_callback' => 'sanitize_url',
			)
		);

		\register_post_meta(
			Inbox::POST_TYPE,
			'activitypub_content_visibility',
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => true,
				'sanitize_callback' => static function ( $value ) {
					$schema = array(
						'type'    => 'string',
						'enum'    => array( ACTIVITYPUB_CONTENT_VISIBILITY_PUBLIC, ACTIVITYPUB_CONTENT_VISIBILITY_QUIET_PUBLIC, ACTIVITYPUB_CONTENT_VISIBILITY_PRIVATE, ACTIVITYPUB_CONTENT_VISIBILITY_LOCAL ),
						'default' => ACTIVITYPUB_CONTENT_VISIBILITY_PUBLIC,
					);

					if ( \is_wp_error( \rest_validate_enum( $value, $schema, '' ) ) ) {
						return $schema['default'];
					}

					return $value;
				},
			)
		);

		\register_post_meta(
			Inbox::POST_TYPE,
			'_activitypub_user_id',
			array(
				'type'              => 'integer',
				'single'            => false, // Allow multiple values - one per recipient.
				'description'       => 'User ID of a recipient of this activity. Multiple entries allowed.',
				'sanitize_callback' => 'absint',
				'show_in_rest'      => true,
			)
		);
	}

	/**
	 * Register the Outbox post type and its meta.
	 *
	 * @return void
	 */
	public static function register_outbox_post_type() {
		\register_post_type(
			Outbox::POST_TYPE,
			array(
				'labels'              => array(
					'name'          => \_x( 'Outbox', 'post_type plural name', 'activitypub' ),
					'singular_name' => \_x( 'Outbox Item', 'post_type single name', 'activitypub' ),
				),
				'capabilities'        => self::LOCKED_CAPABILITIES,
				'map_meta_cap'        => true,
				'public'              => false,
				'show_in_rest'        => false,
				'rewrite'             => false,
				'query_var'           => false,
				'supports'            => array( 'title', 'editor', 'author', 'custom-fields' ),
				'delete_with_user'    => true,
				'can_export'          => true,
				'exclude_from_search' => true,
			)
		);

		// Register meta for Outbox post type.
		/**
		 * Register Activity Type meta for Outbox items.
		 *
		 * @see https://www.w3.org/TR/activitystreams-vocabulary/#activity-types
		 */
		\register_post_meta(
			Outbox::POST_TYPE,
			'_activitypub_activity_type',
			array(
				'type'              => 'string',
				'description'       => 'The type of the activity',
				'single'            => true,
				'show_in_rest'      => true,
				'sanitize_callback' => static function ( $value ) {
					$schema = array(
						'type'    => 'string',
						'enum'    => Activity::TYPES,
						'default' => 'Announce',
					);

					if ( \is_wp_error( \rest_validate_enum( $value, $schema, '' ) ) ) {
						return $schema['default'];
					}

					return $value;
				},
			)
		);

		\register_post_meta(
			Outbox::POST_TYPE,
			'_activitypub_activity_actor',
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => true,
				'sanitize_callback' => static function ( $value ) {
					$schema = array(
						'type'    => 'string',
						'enum'    => array( 'application', 'blog', 'user' ),
						'default' => 'user',
					);

					if ( \is_wp_error( \rest_validate_enum( $value, $schema, '' ) ) ) {
						return $schema['default'];
					}

					return $value;
				},
			)
		);

		\register_post_meta(
			Outbox::POST_TYPE,
			'_activitypub_outbox_offset',
			array(
				'type'              => 'integer',
				'single'            => true,
				'description'       => 'Keeps track of the followers offset when processing outbox items.',
				'sanitize_callback' => 'absint',
				'default'           => 0,
			)
		);

		\register_post_meta(
			Outbox::POST_TYPE,
			'_activitypub_object_id',
			array(
				'type'              => 'string',
				'single'            => true,
				'description'       => 'The ID (ActivityPub URI) of the object that the outbox item is about.',
				'sanitize_callback' => 'sanitize_url',
			)
		);

		\register_post_meta(
			Outbox::POST_TYPE,
			'activitypub_content_visibility',
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => true,
				'sanitize_callback' => static function ( $value ) {
					$schema = array(
						'type'    => 'string',
						'enum'    => array( ACTIVITYPUB_CONTENT_VISIBILITY_PUBLIC, ACTIVITYPUB_CONTENT_VISIBILITY_QUIET_PUBLIC, ACTIVITYPUB_CONTENT_VISIBILITY_PRIVATE, ACTIVITYPUB_CONTENT_VISIBILITY_LOCAL ),
						'default' => ACTIVITYPUB_CONTENT_VISIBILITY_PUBLIC,
					);

					if ( \is_wp_error( \rest_validate_enum( $value, $schema, '' ) ) ) {
						return $schema['default'];
					}

					return $value;
				},
			)
		);
	}

	/**
	 * Register the Post post type.
	 *
	 * @return void
	 */
	public static function register_post_post_type() {
		\register_post_type(
			Remote_Posts::POST_TYPE,
			array(
				'labels'                => array(
					'name'          => \_x( 'Posts', 'post_type plural name', 'activitypub' ),
					'singular_name' => \_x( 'Post', 'post_type single name', 'activitypub' ),
				),
				'map_meta_cap'          => true,
				'public'                => false,
				'capabilities'          => self::LOCKED_CAPABILITIES,
				'show_in_rest'          => true,
				'rest_controller_class' => Remote_Posts_Controller::class,
				'rewrite'               => false,
				'query_var'             => false,
				'supports'              => array( 'title', 'editor', 'author', 'custom-fields', 'excerpt', 'comments' ),
				'delete_with_user'      => true,
				'can_export'            => true,
				'exclude_from_search'   => true,
				'taxonomies'            => array( 'ap_tag', 'ap_object_type' ),
			)
		);

		// Only the plugin creates, renames, assigns and deletes the terms.
		$term_capabilities = array(
			'manage_terms' => 'do_not_allow',
			'edit_terms'   => 'do_not_allow',
			'delete_terms' => 'do_not_allow',
			'assign_terms' => 'do_not_allow',
		);

		\register_taxonomy(
			'ap_tag',
			array( Remote_Posts::POST_TYPE ),
			array(
				'public'                => false,
				'query_var'             => true,
				'show_in_rest'          => true,
				'rest_controller_class' => Reader_Terms_Controller::class,
				'capabilities'          => $term_capabilities,
			)
		);

		\register_taxonomy(
			'ap_object_type',
			array( Remote_Posts::POST_TYPE ),
			array(
				'public'                => false,
				'query_var'             => true,
				'show_in_rest'          => true,
				'rest_controller_class' => Reader_Terms_Controller::class,
				'capabilities'          => $term_capabilities,
			)
		);

		\register_post_meta(
			Remote_Posts::POST_TYPE,
			'_activitypub_remote_actor_id',
			array(
				'type'              => 'integer',
				'single'            => true,
				'description'       => 'The local ID of the remote actor that created the object.',
				'sanitize_callback' => 'absint',
			)
		);

		\register_post_meta(
			Remote_Posts::POST_TYPE,
			'_activitypub_user_id',
			array(
				'type'              => 'integer',
				'single'            => true,
				'description'       => 'The ID of the local user that received the activity.',
				'sanitize_callback' => 'absint',
			)
		);
	}

	/**
	 * Register the Extra Fields post types.
	 *
	 * @return void
	 */
	public static function register_extra_fields_post_types() {
		$extra_field_args = array(
			'labels'              => array(
				'name'          => \_x( 'Extra fields', 'post_type plural name', 'activitypub' ),
				'singular_name' => \_x( 'Extra field', 'post_type single name', 'activitypub' ),
				'add_new'       => \__( 'Add new', 'activitypub' ),
				'add_new_item'  => \__( 'Add new extra field', 'activitypub' ),
				'new_item'      => \__( 'New extra field', 'activitypub' ),
				'edit_item'     => \__( 'Edit extra field', 'activitypub' ),
				'view_item'     => \__( 'View extra field', 'activitypub' ),
				'all_items'     => \__( 'All extra fields', 'activitypub' ),
			),
			'public'              => false,
			'hierarchical'        => false,
			'query_var'           => false,
			'has_archive'         => false,
			'publicly_queryable'  => false,
			'show_in_menu'        => false,
			'delete_with_user'    => true,
			'can_export'          => true,
			'exclude_from_search' => true,
			'show_in_rest'        => true,
			'map_meta_cap'        => true,
			'show_ui'             => true,
			'supports'            => array( 'title', 'editor', 'page-attributes', 'author' ),
			'capabilities'        => array(
				'create_posts'        => 'activitypub', // Require activitypub capability to create extra fields.
				'edit_others_posts'   => 'do_not_allow', // Disallow editing others' Extra Fields (only own ones).
				'delete_others_posts' => 'manage_options', // Only an administrator removes the Extra Field of another user.
			),
		);

		\register_post_type( Extra_Fields::USER_POST_TYPE, $extra_field_args );

		// Blog Extra Fields belong to the blog: creating, editing, publishing and deleting them require manage_options.
		$extra_field_args['capabilities'] = \array_fill_keys( \array_keys( self::LOCKED_CAPABILITIES ), 'manage_options' );
		\register_post_type( Extra_Fields::BLOG_POST_TYPE, $extra_field_args );

		/**
		 * Fires after ActivityPub custom post types have been registered.
		 */
		\do_action( 'activitypub_after_register_post_type' );
	}

	/**
	 * Register OAuth 2.0 post types for C2S support.
	 *
	 * Registers post type for OAuth clients.
	 * Note: Tokens are stored in user meta and authorization codes in transients.
	 *
	 * @return void
	 */
	public static function register_oauth_post_types() {
		// OAuth Clients post type.
		\register_post_type(
			Client::POST_TYPE,
			array(
				'labels'              => array(
					'name'          => \_x( 'OAuth Clients', 'post_type plural name', 'activitypub' ),
					'singular_name' => \_x( 'OAuth Client', 'post_type single name', 'activitypub' ),
				),
				'capabilities'        => self::LOCKED_CAPABILITIES,
				'map_meta_cap'        => true,
				'public'              => false,
				'show_in_rest'        => false,
				'hierarchical'        => false,
				'rewrite'             => false,
				'query_var'           => false,
				'delete_with_user'    => false,
				'can_export'          => true,
				'supports'            => array( 'title', 'editor', 'custom-fields' ),
				'exclude_from_search' => true,
			)
		);

		// OAuth Client meta.
		\register_post_meta(
			Client::POST_TYPE,
			'_activitypub_client_id',
			array(
				'type'              => 'string',
				'single'            => true,
				'description'       => 'Unique OAuth client identifier (UUID).',
				'sanitize_callback' => 'sanitize_text_field',
			)
		);

		\register_post_meta(
			Client::POST_TYPE,
			'_activitypub_client_secret_hash',
			array(
				'type'              => 'string',
				'single'            => true,
				'description'       => 'SHA-256 hash of the client secret (null for public clients).',
				'sanitize_callback' => 'sanitize_text_field',
			)
		);

		\register_post_meta(
			Client::POST_TYPE,
			'_activitypub_redirect_uris',
			array(
				'type'              => 'array',
				'single'            => true,
				'description'       => 'Allowed redirect URIs for this client.',
				'sanitize_callback' => static function ( $value ) {
					if ( ! \is_array( $value ) ) {
						return array();
					}
					return \array_map( array( Sanitize::class, 'redirect_uri' ), $value );
				},
			)
		);

		\register_post_meta(
			Client::POST_TYPE,
			'_activitypub_allowed_scopes',
			array(
				'type'              => 'array',
				'single'            => true,
				'description'       => 'Allowed OAuth scopes for this client.',
				'sanitize_callback' => array( Scope::class, 'sanitize' ),
			)
		);

		\register_post_meta(
			Client::POST_TYPE,
			'_activitypub_is_public',
			array(
				'type'              => 'boolean',
				'single'            => true,
				'description'       => 'Whether this is a public client (PKCE-only, no secret).',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => true,
			)
		);

		\register_post_meta(
			Client::POST_TYPE,
			Token::USER_META_KEY,
			array(
				'type'              => 'integer',
				'single'            => false,
				'description'       => 'User IDs that have active tokens for this client.',
				'sanitize_callback' => 'absint',
			)
		);
	}

	/**
	 * Register the ap_tombstone post type.
	 *
	 * Stores local tombstone URLs out of the autoloaded options row.
	 * The post type is fully internal — never queried publicly, never shown in UI.
	 *
	 * @since 8.3.0
	 *
	 * @return void
	 */
	public static function register_tombstone_post_type() {
		\register_post_type(
			Tombstone::POST_TYPE,
			array(
				'labels'              => array(
					'name'          => \_x( 'Tombstones', 'post_type plural name', 'activitypub' ),
					'singular_name' => \_x( 'Tombstone', 'post_type single name', 'activitypub' ),
				),
				'capabilities'        => self::LOCKED_CAPABILITIES,
				'map_meta_cap'        => true,
				'public'              => false,
				'publicly_queryable'  => false,
				'show_ui'             => false,
				'show_in_menu'        => false,
				'show_in_nav_menus'   => false,
				'show_in_admin_bar'   => false,
				'show_in_rest'        => false,
				'exclude_from_search' => true,
				'has_archive'         => false,
				'rewrite'             => false,
				'query_var'           => false,
				'can_export'          => false,
				'delete_with_user'    => false,
				'supports'            => array(),
			)
		);
	}

	/**
	 * Register post meta for ActivityPub supported post types.
	 *
	 * @return void
	 */
	public static function register_activitypub_post_meta() {
		$ap_post_types = \get_post_types_by_support( 'activitypub' );
		foreach ( $ap_post_types as $post_type ) {
			\register_post_meta(
				$post_type,
				'activitypub_content_warning',
				array(
					'show_in_rest'      => true,
					'single'            => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				)
			);

			\register_post_meta(
				$post_type,
				'activitypub_content_visibility',
				array(
					'type'              => 'string',
					'single'            => true,
					'show_in_rest'      => true,
					'sanitize_callback' => static function ( $value ) {
						$schema = array(
							'type'    => 'string',
							'enum'    => array( ACTIVITYPUB_CONTENT_VISIBILITY_PUBLIC, ACTIVITYPUB_CONTENT_VISIBILITY_QUIET_PUBLIC, ACTIVITYPUB_CONTENT_VISIBILITY_PRIVATE, ACTIVITYPUB_CONTENT_VISIBILITY_LOCAL ),
							'default' => ACTIVITYPUB_CONTENT_VISIBILITY_PUBLIC,
						);

						if ( \is_wp_error( \rest_validate_enum( $value, $schema, '' ) ) ) {
							return $schema['default'];
						}

						return $value;
					},
				)
			);

			\register_post_meta(
				$post_type,
				'activitypub_max_image_attachments',
				array(
					'type'              => 'integer',
					'single'            => true,
					'show_in_rest'      => true,
					'default'           => \get_option( 'activitypub_max_image_attachments', ACTIVITYPUB_MAX_IMAGE_ATTACHMENTS ),
					'sanitize_callback' => 'absint',
				)
			);

			\register_post_meta(
				$post_type,
				'activitypub_interaction_policy_quote',
				array(
					'type'              => 'string',
					'single'            => true,
					'show_in_rest'      => true,
					'default'           => \get_option( 'activitypub_default_quote_policy', ACTIVITYPUB_INTERACTION_POLICY_ANYONE ),
					'sanitize_callback' => static function ( $value ) {
						$schema = array(
							'type'    => 'string',
							'enum'    => array( ACTIVITYPUB_INTERACTION_POLICY_ANYONE, ACTIVITYPUB_INTERACTION_POLICY_FOLLOWERS, ACTIVITYPUB_INTERACTION_POLICY_ME ),
							'default' => ACTIVITYPUB_INTERACTION_POLICY_ANYONE,
						);

						if ( \is_wp_error( \rest_validate_enum( $value, $schema, '' ) ) ) {
							return $schema['default'];
						}

						return $value;
					},
				)
			);

			\register_post_meta(
				$post_type,
				'activitypub_status',
				array(
					'type'              => 'string',
					'single'            => true,
					'show_in_rest'      => true,
					'sanitize_callback' => static function ( $value ) {
						// Allow empty values to pass through without setting a default.
						if ( empty( $value ) ) {
							return '';
						}

						$schema = array(
							'type'    => 'string',
							'enum'    => array(
								ACTIVITYPUB_OBJECT_STATE_PENDING,
								ACTIVITYPUB_OBJECT_STATE_FEDERATED,
								ACTIVITYPUB_OBJECT_STATE_FAILED,
								ACTIVITYPUB_OBJECT_STATE_DELETED,
							),
							'default' => '',
						);

						if ( \is_wp_error( \rest_validate_enum( $value, $schema, '' ) ) ) {
							return $schema['default'];
						}

						return $value;
					},
				)
			);
		}
	}

	/**
	 * Register REST field for ap_actor posts.
	 *
	 * @return void
	 */
	public static function register_ap_actor_rest_field() {
		\register_rest_field(
			Remote_Actors::POST_TYPE,
			'activitypub_json',
			array(
				/**
				 * Get the raw post content without WordPress content filtering.
				 *
				 * @param array $response Prepared response array.
				 * @return string The raw post content.
				 */
				'get_callback' => static function ( $response ) {
					return \get_post_field( 'post_content', $response['id'] );
				},
				'schema'       => array(
					'description' => 'Raw ActivityPub JSON data without WordPress content filtering',
					'type'        => 'string',
					'context'     => array( 'view', 'edit' ),
				),
			)
		);

		// Add formatted actor data field.
		\register_rest_field(
			Remote_Actors::POST_TYPE,
			'actor_info',
			array(
				'get_callback' => function ( $response ) {
					$actor = Remote_Actors::get_actor( $response['id'] );
					if ( \is_wp_error( $actor ) ) {
						return null;
					}
					return array(
						'username'   => $actor->get_preferred_username(),
						'name'       => $actor->get_name() ?? $actor->get_preferred_username(),
						'icon'       => \sanitize_url( object_to_uri( $actor->get_icon() ) ?? '' ),
						'url'        => \sanitize_url( object_to_uri( $actor->get_url() ?? $actor->get_id() ) ?? '' ),
						'webfinger'  => Remote_Actors::get_acct( $response['id'] ),
						'identifier' => $actor->get_id(),
					);
				},
				'schema'       => array(
					'description' => 'Parsed ActivityPub actor information',
					'type'        => 'object',
					'context'     => array( 'view', 'edit' ),
				),
			)
		);

		// Add follow status field.
		\register_rest_field(
			Remote_Actors::POST_TYPE,
			'follow_status',
			array(
				'get_callback' => function ( $response ) {
					$current_user_id = \get_current_user_id();
					if ( ! $current_user_id ) {
						return array( 'follows_back' => false );
					}
					return array(
						'follows_back' => Following::check_status( $current_user_id, $response['id'] ),
					);
				},
				'schema'       => array(
					'description' => 'Follow relationship status',
					'type'        => 'object',
					'context'     => array( 'view', 'edit' ),
				),
			)
		);

		// Add custom query parameter for filtering by follower relationships.
		\add_filter( 'rest_ap_actor_query', array( self::class, 'filter_ap_actor_query_by_follower' ), 10, 2 );
	}

	/**
	 * Filter WP_Query args to support follower_of parameter.
	 *
	 * @param array            $args    Array of arguments for WP_Query.
	 * @param \WP_REST_Request $request The REST API request.
	 * @return array Modified query arguments.
	 */
	public static function filter_ap_actor_query_by_follower( $args, $request ) {
		$follower_of = isset( $request['follower_of'] ) ? (int) $request['follower_of'] : null;

		// Users who cannot list users may only ever see their own followers.
		if ( ! \current_user_can( 'list_users' ) ) {
			$follower_of = \get_current_user_id();
		}

		if ( null === $follower_of ) {
			return $args;
		}

		// Add meta_query to filter by _activitypub_following.
		if ( ! isset( $args['meta_query'] ) ) {
			$args['meta_query'] = array(); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		}

		$args['meta_query'][] = array(
			'key'   => Followers::FOLLOWER_META_KEY,
			'value' => $follower_of,
		);

		return $args;
	}

	/**
	 * Register a REST field for the ap_post post type to embed remote actor data.
	 *
	 * @return void
	 */
	public static function register_ap_post_actor_rest_field() {
		\register_rest_field(
			Remote_Posts::POST_TYPE,
			'actor_info',
			array(
				/**
				 * Get the remote actor data for an ap_post.
				 *
				 * @param array $response Prepared response array.
				 * @return array|null The actor data or null if not found.
				 */
				'get_callback' => function ( $response ) {
					$id    = \get_post_meta( $response['id'], '_activitypub_remote_actor_id', true );
					$actor = Remote_Actors::get_actor( $id );

					if ( \is_wp_error( $actor ) ) {
						return null;
					}

					return array(
						'username'   => $actor->get_preferred_username(),
						'name'       => $actor->get_name() ?? $actor->get_preferred_username(),
						'icon'       => \sanitize_url( object_to_uri( $actor->get_icon() ) ?? '' ),
						'url'        => \sanitize_url( object_to_uri( $actor->get_url() ?? $actor->get_id() ) ?? '' ),
						'webfinger'  => Remote_Actors::get_acct( $id ),
						'identifier' => $actor->get_id(),
					);
				},
				'schema'       => array(
					'description' => 'Remote actor data',
					'type'        => 'object',
					'context'     => array( 'view', 'edit' ),
				),
			)
		);
	}

	/**
	 * Register custom REST API parameters for ap_post endpoint.
	 *
	 * @return void
	 */
	public static function register_ap_post_rest_params() {
		\add_filter(
			'rest_' . Remote_Posts::POST_TYPE . '_collection_params',
			function ( $params ) {
				$params['user_id'] = array(
					'description'       => \__( 'Filter posts by user ID (0 for site/blog actor).', 'activitypub' ),
					'type'              => 'integer',
					'sanitize_callback' => 'absint',
				);

				$params['ap_object_type'] = array(
					'description' => 'Filter posts by ActivityPub object type.',
					'type'        => 'array',
					'items'       => array(
						'type'    => 'integer',
						'minimum' => 0,
					),
				);

				$params['ap_tag'] = array(
					'description' => 'Filter posts by ActivityPub tag (term IDs).',
					'type'        => 'array',
					'items'       => array(
						'type'    => 'integer',
						'minimum' => 0,
					),
				);

				return $params;
			}
		);
	}

	/**
	 * Filter ap_post REST query to only show posts for the current user.
	 *
	 * @param array            $args    Query arguments.
	 * @param \WP_REST_Request $request The REST API request.
	 *
	 * @return array Modified query arguments.
	 */
	public static function filter_ap_post_by_user( $args, $request ) {
		/*
		 * Scope to one actor's feed. `scope_user_id()` pins the value to the current user unless
		 * the caller can `list_users`, so only a privileged caller can ask for another actor or
		 * for 0, the site/blog actor. This runs for every request, whatever else is being
		 * filtered on, or a tag or object type filter would match the whole cache.
		 */
		if ( ! isset( $args['meta_query'] ) ) {
			$args['meta_query'] = array(); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		}

		$args['meta_query'][] = array(
			'key'     => '_activitypub_user_id',
			'value'   => self::scope_user_id( isset( $request['user_id'] ) ? $request['user_id'] : null ),
			'compare' => '=',
		);

		// Filter by tag if provided.
		$ap_tag = $request->get_param( 'ap_tag' );
		if ( ! empty( $ap_tag ) ) {
			if ( ! isset( $args['tax_query'] ) ) {
				$args['tax_query'] = array(); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
			}

			$args['tax_query'][] = array(
				'taxonomy' => 'ap_tag',
				'field'    => 'term_id',
				'terms'    => $ap_tag,
			);
		}

		// Filter by object type if provided.
		if ( ! empty( $request['ap_object_type'] ) ) {
			if ( ! isset( $args['tax_query'] ) ) {
				$args['tax_query'] = array(); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
			}

			$args['tax_query'][] = array(
				'taxonomy' => 'ap_object_type',
				'field'    => 'term_id',
				'terms'    => $request['ap_object_type'],
			);
		}

		return $args;
	}

	/**
	 * Clamp a requested user ID to a feed the current user is allowed to read.
	 *
	 * Users who can list users may read any actor's reader data, everybody else is
	 * limited to their own.
	 *
	 * @since 9.3.0
	 *
	 * @param int|null $requested_user_id The requested user ID, or null when none was given.
	 * @return int The user ID to scope the query to.
	 */
	private static function scope_user_id( $requested_user_id ) {
		$current_user_id = \get_current_user_id();

		if ( null === $requested_user_id ) {
			return $current_user_id;
		}

		$requested_user_id = (int) $requested_user_id;

		if ( $requested_user_id !== $current_user_id && ! \current_user_can( 'list_users' ) ) {
			return $current_user_id;
		}

		return $requested_user_id;
	}

	/**
	 * Register user_id parameter for ap_object_type taxonomy REST API.
	 *
	 * @param array $params Existing collection parameters.
	 *
	 * @return array Modified collection parameters.
	 */
	public static function register_object_type_user_param( $params ) {
		$params['user_id'] = array(
			'description'       => \__( 'Filter terms to those with posts from this user ID.', 'activitypub' ),
			'type'              => 'integer',
			'sanitize_callback' => 'absint',
		);

		return $params;
	}

	/**
	 * Filter ap_object_type REST query to only return terms that have posts for the given user.
	 *
	 * Uses a direct SQL query to efficiently get term IDs without loading all post IDs.
	 *
	 * @param array            $args    Query arguments.
	 * @param \WP_REST_Request $request The REST API request.
	 *
	 * @return array Modified query arguments.
	 */
	public static function filter_object_type_by_user( $args, $request ) {
		return self::filter_terms_by_user( $args, $request, 'ap_object_type' );
	}

	/**
	 * Filter the ap_tag REST query to terms that have posts for the given user.
	 *
	 * @param array            $args    Query arguments.
	 * @param \WP_REST_Request $request The REST API request.
	 *
	 * @return array Modified query arguments.
	 */
	public static function filter_tag_by_user( $args, $request ) {
		return self::filter_terms_by_user( $args, $request, 'ap_tag' );
	}

	/**
	 * Filter a reader taxonomy REST query to terms that have posts for the given user.
	 *
	 * @param array            $args     Query arguments.
	 * @param \WP_REST_Request $request  The REST API request.
	 * @param string           $taxonomy The taxonomy to scope.
	 *
	 * @return array Modified query arguments.
	 */
	private static function filter_terms_by_user( $args, $request, $taxonomy ) {
		$user_id = $request->get_param( 'user_id' );

		// Users who cannot list users may only ever see terms from their own feed.
		if ( ! \current_user_can( 'list_users' ) ) {
			$user_id = \get_current_user_id();
		}

		if ( null === $user_id ) {
			return $args;
		}

		global $wpdb;

		// Get term IDs that have at least one ap_post for this user.
		$term_ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT DISTINCT tt.term_id
				FROM {$wpdb->term_taxonomy} tt
				INNER JOIN {$wpdb->term_relationships} tr ON tt.term_taxonomy_id = tr.term_taxonomy_id
				INNER JOIN {$wpdb->posts} p ON tr.object_id = p.ID
				INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
				WHERE tt.taxonomy = %s
				AND p.post_type = %s
				AND pm.meta_key = '_activitypub_user_id'
				AND pm.meta_value = %s",
				$taxonomy,
				Remote_Posts::POST_TYPE,
				$user_id
			)
		);

		/*
		 * `include => array( 0 )` does not restrict anything: `WP_Term_Query` adds the `IN` clause
		 * only when the imploded id list is truthy, and the string "0" is not, so the clause is
		 * dropped and every term comes back. An id that cannot exist forces the empty result.
		 */
		if ( empty( $term_ids ) ) {
			$term_ids = array( PHP_INT_MAX );
		}

		$args['include'] = \array_map( 'intval', $term_ids );

		return $args;
	}

	/**
	 * Prevent empty or default meta values.
	 *
	 * @param null|bool $check      Whether to allow updating metadata for the given type.
	 * @param int       $object_id  ID of the object metadata is for.
	 * @param string    $meta_key   Metadata key.
	 * @param mixed     $meta_value Metadata value. Must be serializable if non-scalar.
	 *
	 * @return null|bool Whether to allow updating metadata for the given type.
	 */
	public static function prevent_empty_post_meta( $check, $object_id, $meta_key, $meta_value ) {
		$post_metas = array(
			'activitypub_content_visibility'    => '',
			'activitypub_content_warning'       => '',
			'activitypub_max_image_attachments' => (string) \get_option( 'activitypub_max_image_attachments', ACTIVITYPUB_MAX_IMAGE_ATTACHMENTS ),
		);

		if ( isset( $post_metas[ $meta_key ] ) && $post_metas[ $meta_key ] === (string) $meta_value ) {
			if ( 'update_post_metadata' === \current_action() ) {
				\delete_post_meta( $object_id, $meta_key );
			}

			$check = true;
		}

		return $check;
	}
}
