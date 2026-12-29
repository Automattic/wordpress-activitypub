<?php
/**
 * Blocks file.
 *
 * @package Activitypub
 */

namespace Activitypub;

use Activitypub\Cache\Comment_Media;
use Activitypub\Cache\Media;
use Activitypub\Cache\Stats_Image;
use Activitypub\Collection\Actors;
use Activitypub\Collection\Followers;
use Activitypub\Collection\Following;
use Activitypub\Collection\Remote_Actors;
use Activitypub\Transformer\Base;

/**
 * Block class.
 */
class Blocks {

	/**
	 * HTML tags to skip during block conversion.
	 *
	 * @var array<string>
	 */
	const SKIP_TAGS = array( 'BR', 'CITE', 'SOURCE' );

	/**
	 * HTML void elements that have no closing tag.
	 *
	 * @var array<string>
	 */
	const VOID_TAGS = array( 'AREA', 'BASE', 'BR', 'COL', 'EMBED', 'HR', 'IMG', 'INPUT', 'LINK', 'META', 'SOURCE', 'TRACK', 'WBR' );

	/**
	 * Map of HTML tag names to WordPress block types.
	 *
	 * @var array<string, string>
	 */
	const BLOCK_MAP = array(
		'UL'         => 'list',
		'OL'         => 'list',
		'IMG'        => 'image',
		'BLOCKQUOTE' => 'quote',
		'H1'         => 'heading',
		'H2'         => 'heading',
		'H3'         => 'heading',
		'H4'         => 'heading',
		'H5'         => 'heading',
		'H6'         => 'heading',
		'P'          => 'paragraph',
		'A'          => 'paragraph',
		'ABBR'       => 'paragraph',
		'B'          => 'paragraph',
		'CODE'       => 'paragraph',
		'EM'         => 'paragraph',
		'I'          => 'paragraph',
		'STRONG'     => 'paragraph',
		'SUB'        => 'paragraph',
		'SUP'        => 'paragraph',
		'SPAN'       => 'paragraph',
		'U'          => 'paragraph',
		'FIGURE'     => 'image',
		'HR'         => 'separator',
	);

	/**
	 * Initialize the class, registering WordPress hooks.
	 *
	 * @return void
	 */
	public static function init() {
		// This is already being called on the init hook, so just add it.
		self::register_blocks();
		self::register_patterns();
		self::register_templates();

		\add_action( 'pre_get_posts', array( self::class, 'filter_query_loop_vars' ) );

		\add_action( 'load-post-new.php', array( self::class, 'handle_in_reply_to_get_param' ) );
		\add_action( 'load-post-new.php', array( self::class, 'handle_quotation_of_get_param' ) );
		// Add editor plugin.
		\add_action( 'enqueue_block_editor_assets', array( self::class, 'enqueue_editor_assets' ) );
		\add_action( 'rest_api_init', array( self::class, 'register_rest_fields' ) );

		\add_filter( 'activitypub_import_mastodon_post_data', array( self::class, 'filter_import_mastodon_post_data' ), 10, 2 );
		\add_filter( 'activitypub_attachments', array( self::class, 'add_stats_image_attachment' ), 10, 2 );

		// Before do_blocks() at 9.
		\add_filter( 'the_content', array( Emoji::class, 'remove_blocks_in_tags' ), 8 );

		foreach ( array( 'reply', 'quote', 'emoji', 'image', 'audio', 'video', 'stats', 'posts-and-replies' ) as $block_name ) {
			// Late, after the callbacks that rebuild some of these blocks for federation.
			\add_filter( 'render_block_activitypub/' . $block_name, __NAMESPACE__ . '\encode_shortcode_brackets', 20 );
		}

		\add_action( 'activitypub_before_get_content', array( self::class, 'add_post_transformation_callbacks' ) );
		\add_filter( 'activitypub_the_content', array( self::class, 'remove_post_transformation_callbacks' ) );
	}

	/**
	 * Enqueue the block editor assets.
	 *
	 * @return void
	 */
	public static function enqueue_editor_assets() {
		$data = array(
			'namespace'             => ACTIVITYPUB_REST_NAMESPACE,
			'defaultAvatarUrl'      => ACTIVITYPUB_PLUGIN_URL . 'assets/img/mp.jpg',
			'enabled'               => array(
				'blog'  => ! is_user_type_disabled( 'blog' ),
				'users' => ! is_user_type_disabled( 'user' ),
			),
			'profileUrls'           => array(
				'user' => \admin_url( 'profile.php#activitypub' ),
				'blog' => \admin_url( 'options-general.php?page=activitypub&tab=blog-profile' ),
			),
			'showAvatars'           => (bool) \get_option( 'show_avatars' ),
			'defaultQuotePolicy'    => \get_option( 'activitypub_default_quote_policy', ACTIVITYPUB_INTERACTION_POLICY_ANYONE ),
			'objectType'            => \get_option( 'activitypub_object_type', ACTIVITYPUB_DEFAULT_OBJECT_TYPE ),
			'noteLength'            => ACTIVITYPUB_NOTE_LENGTH,
			'statsImageUrlEndpoint' => Stats_Image::is_available() ? \get_rest_url( null, ACTIVITYPUB_REST_NAMESPACE . '/stats/image-url/{user_id}/{year}' ) : '',
			'reactionTypes'         => self::get_reaction_types(),
			'useHashtags'           => '1' === \get_option( 'activitypub_use_hashtags', '0' ),
		);
		\wp_localize_script( 'wp-editor', '_activityPubOptions', $data );

		// Check for our supported post types.
		$current_screen = \get_current_screen();
		$ap_post_types  = \get_post_types_by_support( 'activitypub' );
		if ( ! $current_screen || ! \in_array( $current_screen->post_type, $ap_post_types, true ) ) {
			return;
		}

		$asset_data = include ACTIVITYPUB_PLUGIN_DIR . 'build/editor-plugin/plugin.asset.php';
		$plugin_url = \plugins_url( 'build/editor-plugin/plugin.js', ACTIVITYPUB_PLUGIN_FILE );
		\wp_enqueue_script( 'activitypub-block-editor', $plugin_url, $asset_data['dependencies'], $asset_data['version'], true );

		$asset_data = include ACTIVITYPUB_PLUGIN_DIR . 'build/pre-publish-panel/plugin.asset.php';
		$plugin_url = \plugins_url( 'build/pre-publish-panel/plugin.js', ACTIVITYPUB_PLUGIN_FILE );
		\wp_enqueue_script( 'activitypub-pre-publish-panel', $plugin_url, $asset_data['dependencies'], $asset_data['version'], true );
		\wp_set_script_translations( 'activitypub-pre-publish-panel', 'activitypub', ACTIVITYPUB_PLUGIN_DIR . 'languages' );
	}

	/**
	 * Enqueue the reply handle script if the in_reply_to GET param is set.
	 *
	 * @return void
	 */
	public static function handle_in_reply_to_get_param() {
		self::enqueue_intent_script( 'in_reply_to', 'reply-intent' );
	}

	/**
	 * Enqueue an intent script when its URL parameter is present.
	 *
	 * The script reads the parameter itself and prefills the matching block, so nothing
	 * is read here beyond the presence of the parameter.
	 *
	 * @since 9.4.0
	 *
	 * @param string $param  The URL parameter carrying the address.
	 * @param string $script The build folder and script handle suffix.
	 *
	 * @return void
	 */
	private static function enqueue_intent_script( $param, $script ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, the script only prefills a block.
		if ( ! isset( $_GET[ $param ] ) ) {
			return;
		}

		$asset_data = include ACTIVITYPUB_PLUGIN_DIR . 'build/' . $script . '/plugin.asset.php';
		$plugin_url = \plugins_url( 'build/' . $script . '/plugin.js', ACTIVITYPUB_PLUGIN_FILE );
		\wp_enqueue_script( 'activitypub-' . $script, $plugin_url, $asset_data['dependencies'], $asset_data['version'], true );
	}

	/**
	 * Enqueue the quote intent script if the quotation_of GET param is set.
	 *
	 * @since 9.4.0
	 *
	 * @return void
	 */
	public static function handle_quotation_of_get_param() {
		self::enqueue_intent_script( 'quotation_of', 'quote-intent' );
	}

	/**
	 * Register the blocks.
	 *
	 * @return void
	 */
	public static function register_blocks() {
		\register_block_type_from_metadata( ACTIVITYPUB_PLUGIN_DIR . '/build/extra-fields' );
		\register_block_type_from_metadata( ACTIVITYPUB_PLUGIN_DIR . '/build/follow-me' );
		\register_block_type_from_metadata( ACTIVITYPUB_PLUGIN_DIR . '/build/followers' );
		\register_block_type_from_metadata( ACTIVITYPUB_PLUGIN_DIR . '/build/posts-and-replies' );
		\register_block_type_from_metadata( ACTIVITYPUB_PLUGIN_DIR . '/build/stats' );

		// Only register the Following block if the Following feature is enabled.
		if ( '1' === \get_option( 'activitypub_following_ui', '0' ) ) {
			\register_block_type_from_metadata( ACTIVITYPUB_PLUGIN_DIR . '/build/following' );
		}
		// Register reactions block, conditionally removing facepile style if avatars are disabled.
		$reactions_args = array();
		if ( ! \get_option( 'show_avatars', true ) ) {
			// Compact is the default then, so only Counts is left to pick.
			$reactions_args['styles'] = array(
				array(
					'name'  => 'counts',
					'label' => \__( 'Counts', 'activitypub' ),
				),
			);
		}
		\register_block_type_from_metadata( ACTIVITYPUB_PLUGIN_DIR . '/build/reactions', $reactions_args );

		\register_block_type_from_metadata(
			ACTIVITYPUB_PLUGIN_DIR . '/build/reply',
			array(
				'render_callback' => array( self::class, 'render_reply_block' ),
			)
		);

		\register_block_type_from_metadata(
			ACTIVITYPUB_PLUGIN_DIR . '/build/quote',
			array(
				'render_callback' => array( self::class, 'render_quote_block' ),
			)
		);

		// Register remote media blocks (server-side only, no editor UI).
		\register_block_type(
			'activitypub/emoji',
			array(
				'attributes'      => array(
					'url'     => array( 'type' => 'string' ),
					'updated' => array( 'type' => 'string' ),
				),
				'uses_context'    => array( 'postId', 'activitypub/commentId' ),
				'render_callback' => array( self::class, 'render_emoji_block' ),
			)
		);

		\register_block_type(
			'activitypub/image',
			array(
				'attributes'      => array(
					'url'        => array( 'type' => 'string' ),
					'urlEncoded' => array( 'type' => 'boolean' ),
					'alt'        => array( 'type' => 'string' ),
				),
				'uses_context'    => array( 'postId', 'activitypub/commentId' ),
				'render_callback' => array( self::class, 'render_image_block' ),
			)
		);

		\register_block_type(
			'activitypub/audio',
			array(
				'attributes'      => array(
					'url' => array( 'type' => 'string' ),
				),
				'uses_context'    => array( 'postId', 'activitypub/commentId' ),
				'render_callback' => array( self::class, 'render_audio_block' ),
			)
		);

		\register_block_type(
			'activitypub/video',
			array(
				'attributes'      => array(
					'url' => array( 'type' => 'string' ),
				),
				'uses_context'    => array( 'postId', 'activitypub/commentId' ),
				'render_callback' => array( self::class, 'render_video_block' ),
			)
		);
	}

	/**
	 * Register block patterns for ActivityPub.
	 *
	 * @return void
	 */
	public static function register_patterns() {
		// Register the ActivityPub pattern category.
		\register_block_pattern_category(
			'activitypub',
			array(
				'label' => \__( 'Fediverse', 'activitypub' ),
			)
		);

		// Register each pattern.
		require ACTIVITYPUB_PLUGIN_DIR . '/patterns/author-header.php';
		require ACTIVITYPUB_PLUGIN_DIR . '/patterns/author-profile.php';
		require ACTIVITYPUB_PLUGIN_DIR . '/patterns/follow-page.php';
		require ACTIVITYPUB_PLUGIN_DIR . '/patterns/profile-page.php';
		require ACTIVITYPUB_PLUGIN_DIR . '/patterns/social-sidebar.php';

		// Only register the Following page pattern if the Following feature is enabled.
		if ( '1' === \get_option( 'activitypub_following_ui', '0' ) ) {
			require ACTIVITYPUB_PLUGIN_DIR . '/patterns/following-page.php';
		}

		// Only register the Stats post starter pattern in December and January.
		$month = (int) \gmdate( 'n' );
		if ( 12 === $month || 1 === $month ) {
			require ACTIVITYPUB_PLUGIN_DIR . '/patterns/stats-post.php';
		}
	}

	/**
	 * Register FSE templates for block themes.
	 *
	 * @return void
	 */
	public static function register_templates() {
		// Only register templates for block themes on WP 6.7+.
		if ( ! \function_exists( 'register_block_template' ) || ! \wp_is_block_theme() ) {
			return;
		}

		// Use the core `author` hierarchy slug so WP can resolve this for author archives.
		\register_block_template(
			'activitypub//author',
			array(
				'title'       => \__( 'Author Archive (Fediverse)', 'activitypub' ),
				'description' => \__( 'Displays an author archive with Fediverse profile and follow options.', 'activitypub' ),
				'content'     => '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->
<!-- wp:group {"tagName":"main","layout":{"type":"constrained"}} -->
<main class="wp-block-group">
	<!-- wp:pattern {"slug":"activitypub/author-profile"} /-->
	<!-- wp:spacer {"height":"32px"} -->
	<div style="height:32px" aria-hidden="true" class="wp-block-spacer"></div>
	<!-- /wp:spacer -->
	<!-- wp:activitypub/posts-and-replies /-->
	<!-- wp:query {"queryId":0,"query":{"perPage":10,"pages":0,"offset":0,"postType":"post","order":"desc","orderBy":"date","author":"","search":"","exclude":[],"sticky":"","inherit":true}} -->
	<div class="wp-block-query">
		<!-- wp:post-template -->
			<!-- wp:post-title {"isLink":true} /-->
			<!-- wp:post-excerpt /-->
		<!-- /wp:post-template -->
		<!-- wp:query-pagination -->
			<!-- wp:query-pagination-previous /-->
			<!-- wp:query-pagination-numbers /-->
			<!-- wp:query-pagination-next /-->
		<!-- /wp:query-pagination -->
	</div>
	<!-- /wp:query -->
</main>
<!-- /wp:group -->
<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->',
				'post_types'  => array(),
			)
		);
	}

	/**
	 * Register REST fields needed for blocks.
	 *
	 * @return void
	 */
	public static function register_rest_fields() {
		// Register the post_count field for Follow Me block.
		\register_rest_field(
			'user',
			'post_count',
			array(
				/**
				 * Get the number of published posts.
				 *
				 * @param array            $response   Prepared response array.
				 * @param string           $field_name The field name.
				 * @param \WP_REST_Request $request    The request object.
				 * @return int The number of published posts.
				 */
				'get_callback' => static function ( $response, $field_name, $request ) {
					return (int) \count_user_posts( $request->get_param( 'id' ), 'post', true );
				},
				'schema'       => array(
					'description' => 'Number of published posts',
					'type'        => 'integer',
					'context'     => array( 'activitypub' ),
				),
			)
		);

		// Tells the editor whether the post endpoints will answer for this post, so the Reactions block only asks when they do.
		\register_rest_field(
			\get_post_types_by_support( 'activitypub' ),
			'activitypub_publicly_queryable',
			array(
				/**
				 * Whether the post is publicly queryable via ActivityPub.
				 *
				 * @param array $response Prepared response array.
				 * @return bool True if the post is publicly queryable.
				 */
				'get_callback' => static function ( $response ) {
					return is_post_publicly_queryable( $response['id'] );
				},
				'schema'       => array(
					'description' => 'Whether the post is publicly queryable via ActivityPub',
					'type'        => 'boolean',
					'context'     => array( 'edit' ),
				),
			)
		);

		// Lets the Quote block show whether the quoted author accepted or declined.
		\register_rest_field(
			\get_post_types_by_support( 'activitypub' ),
			'activitypub_quote',
			array(
				/**
				 * Quote handshake state for the editor.
				 *
				 * @param array $response Prepared response array.
				 * @return array { request: string|null, authorization: string|null, rejected: bool }
				 */
				'get_callback' => static function ( $response ) {
					return array(
						// The URL the answer was for: a stamp or a rejection says nothing about a URL the author never saw.
						'request'       => \get_post_meta( $response['id'], '_activitypub_quote_request', true ) ?: null,
						'authorization' => \get_post_meta( $response['id'], '_activitypub_quote_authorization', true ) ?: null,
						'rejected'      => (bool) \get_post_meta( $response['id'], '_activitypub_quote_rejected', true ),
					);
				},
				'schema'       => array(
					'description' => 'FEP-044f quote handshake state of the post',
					'type'        => 'object',
					'context'     => array( 'edit' ),
				),
			)
		);
	}

	/**
	 * Get the user ID from a user string.
	 *
	 * @param string $user_string The user string. Can be a user ID, 'blog', or 'inherit'.
	 * @return int|null The user ID, or null if the 'inherit' string is not supported in this context.
	 */
	public static function get_user_id( $user_string ) {
		if ( \is_numeric( $user_string ) ) {
			return \absint( $user_string );
		}

		// If the user string is 'blog', return the Blog User ID.
		if ( 'blog' === $user_string ) {
			return Actors::BLOG_USER_ID;
		}

		// The only other value should be 'inherit', which means to use the query context to determine the User.
		if ( 'inherit' !== $user_string ) {
			return null;
		}

		// For a homepage/front page, if the Blog User is active, use it.
		if ( ( \is_front_page() || \is_home() ) && ! is_user_type_disabled( 'blog' ) ) {
			return Actors::BLOG_USER_ID;
		}

		// If we're in a loop, use the post author.
		$author_id = \get_the_author_meta( 'ID' );
		if ( $author_id ) {
			return $author_id;
		}

		// For other pages, the queried object will clue us in.
		$queried_object = \get_queried_object();
		if ( ! $queried_object ) {
			return null;
		}

		// If we're on a user archive page, use that user's ID.
		if ( \is_a( $queried_object, 'WP_User' ) ) {
			return $queried_object->ID;
		}

		// For a single post, use the post author's ID.
		if ( \is_a( $queried_object, 'WP_Post' ) ) {
			return \get_the_author_meta( 'ID' );
		}

		// We won't properly account for some conditions, like tag archives.
		return null;
	}

	/**
	 * Render an actor list block (followers or following).
	 *
	 * @param string    $endpoint   The endpoint type ('followers' or 'following').
	 * @param array     $attributes Block attributes.
	 * @param \WP_Block $block      Block instance.
	 * @param string    $content    Block content.
	 *
	 * @return string|void The HTML to render, or void to render nothing.
	 */
	public static function render_actor_list_block( $endpoint, $attributes, $block, $content ) {
		if ( is_activitypub_request() || \is_feed() ) {
			return '';
		}

		$attributes = \wp_parse_args( $attributes );
		$block_name = 'followers' === $endpoint ? \__( 'Followers', 'activitypub' ) : \__( 'Following', 'activitypub' );

		if ( empty( $content ) ) {
			// Fallback for v1.0.0 blocks.
			/* translators: %s: Block type (Followers or Following) */
			$_title  = $attributes['title'] ?? \sprintf( \__( 'Fediverse %s', 'activitypub' ), $block_name );
			$content = '<h3 class="wp-block-heading">' . \esc_html( $_title ) . '</h3>';
			unset( $attributes['title'], $attributes['className'] );
		} else {
			$content = \implode( PHP_EOL, \wp_list_pluck( $block->parsed_block['innerBlocks'], 'innerHTML' ) );
			// Hide empty headings.
			if ( empty( \wp_strip_all_tags( $content ) ) ) {
				$content = '';
			}
		}

		$user_id = self::get_user_id( $attributes['selectedUser'] );
		if ( \is_null( $user_id ) ) {
			/* translators: %s: Block type (Followers or Following) */
			return \sprintf( '<!-- %s block: `inherit` mode does not display on this type of page -->', $block_name );
		}

		$user = Actors::get_by_id( $user_id );
		if ( \is_wp_error( $user ) ) {
			/* translators: 1: Block type (Followers or Following), 2: User ID */
			return \sprintf( '<!-- %1$s block: `%2$s` not an active ActivityPub user -->', $block_name, $user_id );
		}

		if ( ! Actors::show_social_graph( $user_id ) ) {
			/* translators: %s: Block type (Followers or Following) */
			return \sprintf( '<!-- %s block: social graph is hidden for this user -->', $block_name );
		}

		$_per_page     = \max( 1, \absint( $attributes['per_page'] ) );
		$_show_avatars = (bool) \get_option( 'show_avatars' );

		// Query the appropriate collection.
		if ( 'followers' === $endpoint ) {
			$data  = Followers::query( $user_id, $_per_page );
			$items = $data['followers'];
		} else {
			$data  = Following::query( $user_id, $_per_page );
			$items = $data['following'];
		}

		// Prepare items data for the Interactivity API context.
		$prepared_items = \array_map(
			static function ( $item ) {
				$actor = Remote_Actors::get_actor( $item );

				// Restrict URLs to http/https schemes to prevent XSS via javascript: URIs.
				$url = object_to_uri( $actor->get_url() ) ?: $actor->get_id();

				return array(
					'handle' => '@' . $actor->get_webfinger(),
					'icon'   => $actor->get_icon(),
					'name'   => $actor->get_name() ?: $actor->get_preferred_username(),
					'url'    => \esc_url( $url, array( 'http', 'https' ) ),
				);
			},
			$items
		);

		$store_name = 'activitypub/' . $endpoint;

		// Set up the Interactivity API config.
		\wp_interactivity_config(
			$store_name,
			array(
				'defaultAvatarUrl' => ACTIVITYPUB_PLUGIN_URL . 'assets/img/mp.jpg',
				'namespace'        => ACTIVITYPUB_REST_NAMESPACE,
			)
		);

		// Set initial context data.
		$context = array(
			'items'     => $prepared_items,
			'isLoading' => false,
			'order'     => $attributes['order'],
			'page'      => 1,
			'pages'     => \ceil( $data['total'] / $_per_page ),
			'perPage'   => $_per_page,
			'total'     => $data['total'],
			'userId'    => $user_id,
			'endpoint'  => $endpoint,
		);

		// Get block wrapper attributes with the data-wp-interactive attribute.
		$wrapper_attributes = \get_block_wrapper_attributes(
			array(
				'id'                  => \wp_unique_id( 'activitypub-' . $endpoint . '-block-' ),
				'data-wp-interactive' => $store_name,
				// Core runs the content's shortcodes in attributes too; the browser decodes the attribute before reading the JSON.
				'data-wp-context'     => encode_shortcode_brackets( \wp_json_encode( $context, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP ) ),
			)
		);

		/* translators: %s: Block type (Followers or Following) */
		$nav_label = \sprintf( \__( '%s navigation', 'activitypub' ), $block_name );

		\ob_start();
		?>
		<div <?php echo $wrapper_attributes; // phpcs:ignore WordPress.Security.EscapeOutput ?>>
			<?php echo $content; // phpcs:ignore WordPress.Security.EscapeOutput ?>

			<?php
			self::render_actor_list(
				array(
					'show_avatars' => $_show_avatars,
					'total'        => $data['total'],
					'per_page'     => $_per_page,
					'nav_label'    => $nav_label,
					'items'        => $prepared_items,
					'namespace'    => $store_name,
				)
			);
			?>
		</div>
		<?php
		return \ob_get_clean();
	}

	/**
	 * Whether a block of the plugin may act on its URL: download it, cache it or build an img from it.
	 *
	 * These blocks belong to content the ActivityPub path stores: received comments and remote
	 * posts. Other code can render the same blocks, so the callback checks where the content came
	 * from. A comment is identified by the plugin's own context key, which only
	 * Comment::render_blocks() sets. Without it, the post in context, or the global post, decides.
	 *
	 * @since 9.4.4
	 *
	 * @param \WP_Block|null $block The block instance.
	 *
	 * @return bool True for a block of a received comment or a remote post.
	 */
	private static function is_activitypub_content( $block ) {
		$comment_id = $block->context['activitypub/commentId'] ?? 0;
		if ( $comment_id ) {
			return Comment::was_received( $comment_id );
		}

		return is_ap_post( $block->context['postId'] ?? null );
	}

	/**
	 * Render the emoji block.
	 *
	 * Replaces emoji shortcode with cached img tag at runtime.
	 *
	 * @param array          $attrs   The block attributes.
	 * @param string         $content The block inner content (emoji shortcode).
	 * @param \WP_Block|null $block   Optional. The block instance.
	 *
	 * @return string The rendered emoji img tag.
	 */
	public static function render_emoji_block( $attrs, $content, $block = null ) {
		if ( empty( $attrs['url'] ) || empty( $content ) || ! self::is_activitypub_content( $block ) ) {
			return $content;
		}

		$url       = $attrs['url'];
		$shortcode = \trim( $content );
		$name      = \trim( $shortcode, ':' );

		/**
		 * Filters a remote media URL for caching.
		 *
		 * @param string      $url       The remote media URL.
		 * @param string      $context   The context ('emoji').
		 * @param int|null    $entity_id The entity ID.
		 * @param array       $options   Additional options.
		 */
		$cached_url = \apply_filters(
			'activitypub_remote_media_url',
			$url,
			'emoji',
			null,
			array( 'updated' => $attrs['updated'] ?? null )
		);

		return Emoji::get_img_tag( $cached_url ?: $url, $name );
	}

	/**
	 * Render the image block.
	 *
	 * Replaces remote image URL with cached URL at runtime.
	 *
	 * @param array          $attrs   The block attributes.
	 * @param string         $content The block inner content (img tag).
	 * @param \WP_Block|null $block   Optional. The block instance.
	 *
	 * @return string The rendered content with cached URL, or the image description if a comment image has no URL.
	 */
	public static function render_image_block( $attrs, $content, $block = null ) {
		if ( ! self::is_activitypub_content( $block ) ) {
			return $content;
		}

		$comment_id = $block->context['activitypub/commentId'] ?? null;

		// Only blocks that carry their alt text can rebuild a missing img.
		if ( empty( $attrs['url'] ) || ( empty( $content ) && ! isset( $attrs['alt'] ) ) ) {
			return $comment_id ? self::render_image_description( $attrs ) : $content;
		}

		$url       = self::get_image_url( $attrs );
		$processor = new \WP_HTML_Tag_Processor( $content );
		if ( isset( $attrs['alt'] ) && ( ! $processor->next_tag( array( 'tag_name' => 'IMG' ) ) || ! $processor->get_attribute( 'src' ) ) ) {
			// Comment sanitization removes img attributes; retain them in the block instead.
			$content = \sprintf( '<img src="%s" alt="%s" loading="lazy" style="max-width:100%%;height:auto" />', \esc_url( \htmlspecialchars( $url, ENT_QUOTES, 'UTF-8', true ) ), \esc_attr( $attrs['alt'] ) );
		}

		/*
		 * An img that sanitization kept, on a site that allows images in comments, still has the
		 * size the remote server gave it. Comments are also shown where no stylesheet limits
		 * images, as in the comments list of the admin, so the image carries the limit itself.
		 */
		if ( $comment_id ) {
			$processor = new \WP_HTML_Tag_Processor( $content );
			if ( $processor->next_tag( array( 'tag_name' => 'IMG' ) ) ) {
				$processor->set_attribute( 'style', 'max-width:100%;height:auto' );
				$content = $processor->get_updated_html();
			}
		}

		// Get entity ID from context, comment images are cached per comment.
		$cache_context = $comment_id ? Comment_Media::CONTEXT : Media::CONTEXT;
		$entity_id     = $comment_id ?: ( $block->context['postId'] ?? null );
		$post          = \get_post();
		if ( ! $entity_id && $post ) {
			$entity_id = $post->ID;
		}

		/**
		 * Filters a remote image URL for caching.
		 *
		 * @param string      $url       The remote image URL.
		 * @param string      $context   The context ('media' or 'comment_media').
		 * @param int|null    $entity_id The entity ID, a comment ID for 'comment_media'.
		 * @param array       $options   Additional options.
		 */
		$cached_url = \apply_filters( 'activitypub_remote_media_url', $url, $cache_context, $entity_id, array() );

		if ( $cached_url && $cached_url !== $url ) {
			$processor = new \WP_HTML_Tag_Processor( $content );
			if ( $processor->next_tag( array( 'tag_name' => 'IMG' ) ) ) {
				$processor->set_attribute( 'src', $cached_url );
				// Browsers prefer srcset candidates, which still point to the remote host.
				$processor->remove_attribute( 'srcset' );
				return $processor->get_updated_html();
			}
		}

		return $content;
	}

	/**
	 * Get the remote URL of an image block.
	 *
	 * @since 9.4.0
	 *
	 * @param array $attrs The image block attributes.
	 *
	 * @return string The remote URL, empty if the block has none.
	 */
	public static function get_image_url( $attrs ) {
		if ( empty( $attrs['url'] ) || ! \is_string( $attrs['url'] ) ) {
			return '';
		}

		// Comment sanitization would mangle a raw URL, so generated blocks store it encoded.
		return ! empty( $attrs['urlEncoded'] ) ? \wp_specialchars_decode( $attrs['url'], ENT_QUOTES ) : $attrs['url'];
	}

	/**
	 * Render the description of an image that is not shown.
	 *
	 * @since 9.4.0
	 *
	 * @param array $attrs The image block attributes.
	 *
	 * @return string The description as a paragraph.
	 */
	public static function render_image_description( $attrs ) {
		$alt = $attrs['alt'] ?? '';

		return '<p>' . \esc_html(
			/* translators: %s: Image description. */
			$alt ? \sprintf( \__( 'Image: %s', 'activitypub' ), $alt ) : \__( 'Image', 'activitypub' )
		) . '</p>';
	}

	/**
	 * Render the audio block.
	 *
	 * Replaces remote audio URL with cached URL at runtime.
	 *
	 * @param array          $attrs   The block attributes.
	 * @param string         $content The block inner content (audio tag).
	 * @param \WP_Block|null $block   Optional. The block instance.
	 *
	 * @return string The rendered content with cached URL.
	 */
	public static function render_audio_block( $attrs, $content, $block = null ) {
		if ( empty( $attrs['url'] ) || empty( $content ) || ! self::is_activitypub_content( $block ) ) {
			return $content;
		}

		$url = $attrs['url'];

		// Get entity ID from context.
		$entity_id = null;
		$post      = \get_post();
		if ( $post ) {
			$entity_id = $post->ID;
		}

		/**
		 * Filters a remote audio URL for caching.
		 *
		 * @param string      $url       The remote audio URL.
		 * @param string      $context   The context ('audio').
		 * @param int|null    $entity_id The entity ID.
		 * @param array       $options   Additional options.
		 */
		$cached_url = \apply_filters( 'activitypub_remote_media_url', $url, 'audio', $entity_id, array() );

		if ( $cached_url && $cached_url !== $url ) {
			return \str_replace( $url, $cached_url, $content );
		}

		return $content;
	}

	/**
	 * Render the video block.
	 *
	 * Replaces remote video URL with cached URL at runtime.
	 *
	 * @param array          $attrs   The block attributes.
	 * @param string         $content The block inner content (video tag).
	 * @param \WP_Block|null $block   Optional. The block instance.
	 *
	 * @return string The rendered content with cached URL.
	 */
	public static function render_video_block( $attrs, $content, $block = null ) {
		if ( empty( $attrs['url'] ) || empty( $content ) || ! self::is_activitypub_content( $block ) ) {
			return $content;
		}

		$url = $attrs['url'];

		// Get entity ID from context.
		$entity_id = null;
		$post      = \get_post();
		if ( $post ) {
			$entity_id = $post->ID;
		}

		/**
		 * Filters a remote video URL for caching.
		 *
		 * @param string      $url       The remote video URL.
		 * @param string      $context   The context ('video').
		 * @param int|null    $entity_id The entity ID.
		 * @param array       $options   Additional options.
		 */
		$cached_url = \apply_filters( 'activitypub_remote_media_url', $url, 'video', $entity_id, array() );

		if ( $cached_url && $cached_url !== $url ) {
			return \str_replace( $url, $cached_url, $content );
		}

		return $content;
	}

	/**
	 * Render the reply block.
	 *
	 * @see https://indieweb.org/in-reply-to
	 * @see https://indieweb.org/reply-context
	 *
	 * @param array $attrs The block attributes.
	 *
	 * @return string The HTML to render.
	 */
	public static function render_reply_block( $attrs ) {
		if ( is_activitypub_request() ) {
			$attrs['embedPost'] = false;
		}

		// Return early if no URL is provided.
		if ( empty( $attrs['url'] ) ) {
			return null;
		}

		/*
		 * In feed contexts (RSS, Atom, and anything else WordPress treats as a feed) the styled
		 * embed card depends on plugin CSS that isn't loaded, so it degrades to an unreadable
		 * wall of text. Substitute the same simplified mention link the federation path uses,
		 * and if the remote lookup fails fall through to the plain `<a class="u-in-reply-to">`
		 * link below so the feed item still surfaces *some* indication that it's a reply.
		 */
		if ( \is_feed() ) {
			$mention = self::generate_reply_link( '', array( 'attrs' => $attrs ) );
			if ( ! empty( $mention ) ) {
				return $mention;
			}
			$attrs['embedPost'] = false;
		}

		$show_embed = isset( $attrs['embedPost'] ) && $attrs['embedPost'];

		$wrapper_attrs = \get_block_wrapper_attributes(
			array(
				'aria-label'       => \__( 'Reply', 'activitypub' ),
				'class'            => 'activitypub-reply-block u-in-reply-to h-cite',
				'data-in-reply-to' => $attrs['url'],
			)
		);

		// Try to get the embed if requested.
		$embed = null;
		if ( $show_embed ) {
			// Use the theme's content width or a reasonable default to avoid narrow embeds.
			$embed_width = ! empty( $GLOBALS['content_width'] ) ? $GLOBALS['content_width'] : 600;
			$embed       = \wp_oembed_get( $attrs['url'], array( 'width' => $embed_width ) );
			if ( $embed ) {
				\wp_enqueue_script( 'wp-embed' );
			}
		}

		// Show the link if embed is not requested or if embed failed.
		$inner = $embed ? $embed : \sprintf(
			'<p><a title="%2$s" aria-label="%2$s" href="%1$s" class="u-in-reply-to" target="_blank">%3$s</a></p>',
			\esc_url( $attrs['url'] ),
			\esc_attr__( 'This post is a response to the referenced content.', 'activitypub' ),
			// translators: %s is the URL of the post being replied to.
			\sprintf( \__( '&#8620;%s', 'activitypub' ), \str_replace( array( 'https://', 'http://' ), '', \esc_url( $attrs['url'] ) ) )
		);

		return \sprintf( '<div %1$s>%2$s</div>', $wrapper_attrs, $inner );
	}

	/**
	 * Render the Quote block.
	 *
	 * @since 9.4.0
	 *
	 * @see https://indieweb.org/quotation
	 *
	 * @param array          $attrs   The block attributes.
	 * @param string         $content The block inner content (unused).
	 * @param \WP_Block|null $block   The block instance, used to resolve the post outside the loop.
	 *
	 * @return string|null The block HTML.
	 */
	public static function render_quote_block( $attrs, $content = '', $block = null ) {
		if ( empty( $attrs['url'] ) ) {
			return null;
		}

		$url     = $attrs['url'];
		$post_id = $block instanceof \WP_Block && ! empty( $block->context['postId'] ) ? (int) $block->context['postId'] : \get_the_ID();
		// A rejection only covers the URL it was answered for; a new URL starts a new handshake.
		$rejected = $post_id
			&& \get_post_meta( $post_id, '_activitypub_quote_rejected', true )
			&& \get_post_meta( $post_id, '_activitypub_quote_request', true ) === $url;
		// A declined quote, an invalid ActivityPub URL, or a post the block context couldn't resolve (the
		// rejection meta is then unreadable) is shown as a plain link the site does not vouch for.
		$is_quote = $post_id && ! $rejected && ( $attrs['isValidActivityPub'] ?? true );

		$show_embed = $is_quote && ! empty( $attrs['embedPost'] ) && ! is_activitypub_request() && ! \is_feed();

		$wrapper_attrs = \get_block_wrapper_attributes(
			array(
				'aria-label'        => \__( 'Quote', 'activitypub' ),
				'class'             => 'activitypub-quote-block u-quotation-of h-cite',
				'data-quotation-of' => $url,
			)
		);

		$embed = null;
		if ( $show_embed ) {
			$embed_width = ! empty( $GLOBALS['content_width'] ) ? $GLOBALS['content_width'] : 600;
			$embed       = \wp_oembed_get( $url, array( 'width' => $embed_width ) );

			if ( $embed ) {
				\wp_enqueue_script( 'wp-embed' );
			}
		}

		// The citation needs a link to the source at a minimum, and the card carries one already.
		$link = \sprintf(
			'<p><a class="u-url" href="%1$s" target="_blank">%2$s</a></p>',
			\esc_url( $url ),
			\esc_html( \str_replace( array( 'https://', 'http://' ), '', $url ) )
		);

		// The embed carries the link, so it replaces it, the way the Reply block does it.
		$inner = $embed ? $embed : $link;

		return \sprintf( '<div %1$s>%2$s</div>', $wrapper_attrs, $inner );
	}

	/**
	 * Get the comment and reaction types the reactions block counts.
	 *
	 * Comments come first, with the labels core uses. The reaction types bring their icons and
	 * labels from the comment type registry.
	 *
	 * @since 9.4.0
	 *
	 * @return array[] Types keyed by comment type, each with `icon`, `count_single` and `count_plural`.
	 */
	public static function get_reaction_types() {
		// Core's comment icon when it has one (WordPress 7.1+), else the bundled SVG.
		$icon  = \function_exists( 'wp_get_icon' ) ? \wp_get_icon( 'core/comment' ) : '';
		$types = array(
			'comment' => array(
				'icon'         => $icon ? $icon : '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><path d="M18 4H6c-1.1 0-2 .9-2 2v12.9c0 .6.5 1.1 1.1 1.1.3 0 .5-.1.8-.3L8.5 17H18c1.1 0 2-.9 2-2V6c0-1.1-.9-2-2-2zm.5 11c0 .3-.2.5-.5.5H7.9l-2.4 2.4V6c0-.3.2-.5.5-.5h12c.3 0 .5.2.5.5v9z"/></svg>',
				/* translators: %s: Number of comments. */
				'count_single' => \_n( '%s Comment', '%s Comments', 1, 'default' ),
				/* translators: %s: Number of comments. */
				'count_plural' => \_n( '%s Comment', '%s Comments', 2, 'default' ),
			),
		);

		foreach ( Comment::get_comment_types() as $slug => $type ) {
			$types[ $slug ] = array(
				'icon'         => $type['icon'] ?? '',
				'count_single' => $type['count_single'] ?? '',
				'count_plural' => $type['count_plural'] ?? '',
			);
		}

		return $types;
	}

	/**
	 * Renders a modal component that can be used by different blocks.
	 *
	 * @param array $args {
	 *     Arguments for the modal.
	 *
	 *     @type string $content       The modal content HTML.
	 *     @type string $id            Optional ID prefix for the modal elements.
	 *     @type bool   $is_compact    Whether the modal is compact (popover-style). Default false.
	 *     @type string $title         Static title text for the modal header.
	 *     @type string $title_binding Optional Interactivity API binding for a dynamic title
	 *                                 (e.g. 'context.modal.title'). When set, uses data-wp-text
	 *                                 on the title element and enables dynamic compact toggling.
	 * }
	 *
	 * @return void
	 */
	public static function render_modal( $args = array() ) {
		$defaults = array(
			'content'       => '',
			'id'            => '',
			'is_compact'    => false,
			'title'         => '',
			'title_binding' => '',
		);

		$args = \wp_parse_args( $args, $defaults );

		$has_header = ! $args['is_compact'] || ! empty( $args['title'] ) || ! empty( $args['title_binding'] );
		$title_id   = '';
		if ( $has_header ) {
			// The dialog is named by its heading, so the heading always needs an id.
			$title_id = ! empty( $args['id'] ) ? $args['id'] . '-title' : \wp_unique_id( 'activitypub-modal-title-' );
		}
		?>

		<div
			class="activitypub-modal__overlay<?php echo \esc_attr( $args['is_compact'] ? ' compact' : '' ); ?>"
			data-wp-bind--hidden="!context.modal.isOpen"
			data-wp-watch="callbacks.handleModalEffects"
			<?php if ( ! empty( $args['title_binding'] ) ) : ?>
				data-wp-class--compact="context.modal.isCompact"
			<?php endif; ?>
			role="dialog"
			aria-modal="true"
			<?php if ( $title_id ) : ?>
				aria-labelledby="<?php echo \esc_attr( $title_id ); ?>"
			<?php endif; ?>
			hidden
		>
			<div class="activitypub-modal__frame">
				<?php if ( $has_header ) : ?>
					<div class="activitypub-modal__header">
						<h2
							class="activitypub-modal__title"
							id="<?php echo \esc_attr( $title_id ); ?>"
							<?php if ( ! empty( $args['title_binding'] ) ) : ?>
								data-wp-text="<?php echo \esc_attr( $args['title_binding'] ); ?>"
							<?php endif; ?>
						><?php echo \esc_html( $args['title'] ); ?></h2>
						<button
							type="button"
							class="activitypub-modal__close wp-element-button"
							data-wp-on--click="actions.closeModal"
							aria-label="<?php echo \esc_attr__( 'Close dialog', 'activitypub' ); ?>"
						>
							<svg fill="currentColor" width="24" height="24" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">
								<path d="M13 11.8l6.1-6.3-1-1-6.1 6.2-6.1-6.2-1 1 6.1 6.3-6.5 6.7 1 1 6.5-6.6 6.5 6.6 1-1z"></path>
							</svg>
						</button>
					</div>
				<?php endif; ?>
				<div class="activitypub-modal__content">
					<?php echo $args['content']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Renders a help section explaining the Fediverse inside modal dialogs.
	 *
	 * Outputs a collapsible `<details>` element that explains decentralized
	 * interactions to users unfamiliar with the Fediverse.
	 *
	 * @since 8.0.0
	 *
	 * @return void
	 */
	public static function render_modal_help() {
		?>
		<details class="activitypub-dialog__help">
			<summary><?php \esc_html_e( 'Why do I need to enter my profile?', 'activitypub' ); ?></summary>
			<p>
				<?php \esc_html_e( 'This site is part of the ⁂ open social web, a network of interconnected social platforms (like Mastodon, Pixelfed, Friendica, and others). Unlike centralized social media, your account lives on a platform of your choice, and you can interact with people across different platforms.', 'activitypub' ); ?>
			</p>
			<p>
				<?php \esc_html_e( 'By entering your profile, we can send you to your account where you can complete this action.', 'activitypub' ); ?>
			</p>
		</details>
		<?php
	}

	/**
	 * Renders an actor list component that can be used by different blocks.
	 *
	 * @param array $args Arguments for the actor list.
	 *
	 * @return void
	 */
	public static function render_actor_list( $args = array() ) {
		$defaults = array(
			'show_avatars'    => true,
			'show_pagination' => true,
			'total'           => 0,
			'per_page'        => 10,
			'nav_label'       => \__( 'Actor navigation', 'activitypub' ),
			'items'           => array(),
			'namespace'       => '',
		);

		$args = \wp_parse_args( $args, $defaults );

		// Sanitize numeric values, ensuring per_page is at least 1 to avoid division by zero.
		$args['total']    = \absint( $args['total'] );
		$args['per_page'] = \max( 1, \absint( $args['per_page'] ) );

		/*
		 * One item, as the template for the browser or, with its data, as rendered on the server.
		 * The server renders the items itself (`data-wp-each-child`), so the names from other
		 * servers are encoded like other remote text before the content's shortcodes run.
		 */
		$render_item = static function ( $item = null ) use ( $args ): void {
			$icon = (string) object_to_uri( $item['icon'] ?? null );
			?>
					<li class="activitypub-actor-item"<?php echo $item ? ' data-wp-each-child="' . \esc_attr( $args['namespace'] . '::context.items' ) . '"' : ''; ?>>
						<a href="<?php echo $item ? \esc_url( $item['url'] ) : '#'; ?>"
							data-wp-bind--href="context.item.url"
							class="activitypub-actor-link"
							target="_blank"
							rel="external noreferrer noopener"
							<?php echo $item ? 'title="' . \esc_attr( $item['handle'] ) . '"' : ''; ?>
							data-wp-bind--title="context.item.handle">

							<?php if ( $args['show_avatars'] ) : ?>
							<img
								data-wp-bind--src="context.item.icon.url"
								data-wp-on--error="callbacks.setDefaultAvatar"
								src="<?php echo $item ? \esc_url( $icon ) : ''; ?>"
								alt=""
								class="activitypub-actor-avatar"
								width="48"
								height="48"
							>
							<?php endif; ?>

							<div class="activitypub-actor-info">
								<span class="activitypub-actor-name" data-wp-text="context.item.name"><?php echo $item ? \esc_html( $item['name'] ) : ''; ?></span>
								<span class="activitypub-actor-handle" data-wp-text="context.item.handle"><?php echo $item ? \esc_html( $item['handle'] ) : ''; ?></span>
							</div>

							<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24" class="external-link-icon" aria-hidden="true" focusable="false" fill="currentColor">
								<path d="M18.2 17c0 .7-.6 1.2-1.2 1.2H7c-.7 0-1.2-.6-1.2-1.2V7c0-.7.6-1.2 1.2-1.2h3.2V4.2H7C5.5 4.2 4.2 5.5 4.2 7v10c0 1.5 1.2 2.8 2.8 2.8h10c1.5 0 2.8-1.2 2.8-2.8v-3.6h-1.5V17zM14.9 3v1.5h3.7l-6.4 6.4 1.1 1.1 6.4-6.4v3.7h1.5V3h-6.3z"></path>
							</svg>
						</a>
					</li>
			<?php
		};
		?>

		<div class="activitypub-actor-list-container">
			<ul class="activitypub-actor-list">
				<template data-wp-each="context.items">
					<?php $render_item(); ?>
				</template>
				<?php
				\ob_start();
				// The items need the store to be recognized by the browser.
				foreach ( $args['namespace'] ? $args['items'] : array() as $item ) {
					$render_item( $item );
				}
				echo encode_shortcode_brackets( \ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in $render_item().
				?>
			</ul>

			<?php if ( $args['show_pagination'] && $args['total'] > $args['per_page'] ) : ?>
			<nav class="activitypub-actor-list-pagination" role="navigation">
				<h1 class="screen-reader-text"><?php echo \esc_html( $args['nav_label'] ); ?></h1>
				<a
					href="#"
					role="button"
					class="pagination-previous"
					data-wp-on--click="actions.previousPage"
					data-wp-bind--aria-disabled="state.disablePreviousLink"
					aria-label="<?php \esc_attr_e( 'Previous page', 'activitypub' ); ?>"
				>
					<?php \esc_html_e( 'Previous', 'activitypub' ); ?>
				</a>

				<div class="pagination-info" data-wp-text="state.paginationText"></div>

				<a
					href="#"
					role="button"
					class="pagination-next"
					data-wp-on--click="actions.nextPage"
					data-wp-bind--aria-disabled="state.disableNextLink"
					aria-label="<?php \esc_attr_e( 'Next page', 'activitypub' ); ?>"
				>
					<?php \esc_html_e( 'Next', 'activitypub' ); ?>
				</a>
			</nav>

			<div class="activitypub-actor-list-loading" data-wp-bind--aria-hidden="!context.isLoading">
				<div class="loading-spinner"></div>
			</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Converts content to blocks before saving to the database.
	 *
	 * @param array $data The post data to be inserted.
	 * @param array $post The Mastodon Create activity.
	 *
	 * @return array
	 */
	public static function filter_import_mastodon_post_data( $data, $post ) {
		// Convert paragraphs to blocks.
		\preg_match_all( '#<p>.*?</p>#is', $data['post_content'], $matches );
		$blocks = \array_map(
			static function ( $paragraph ) {
				return '<!-- wp:paragraph -->' . PHP_EOL . $paragraph . PHP_EOL . '<!-- /wp:paragraph -->' . PHP_EOL;
			},
			$matches[0] ?? array()
		);

		$data['post_content'] = \rtrim( \implode( PHP_EOL, $blocks ), PHP_EOL );

		// Add reply block if it's a reply.
		$in_reply_to = string_or_empty( $post['object']['inReplyTo'] ?? null );
		if ( $in_reply_to ) {
			$reply_block          = \sprintf( '<!-- wp:activitypub/reply {"url":"%1$s","embedPost":true} /-->' . PHP_EOL, \esc_url( $in_reply_to ) );
			$data['post_content'] = $reply_block . $data['post_content'];
		}

		return $data;
	}

	/**
	 * Add Interactivity directions to the specified element.
	 *
	 * @param string                                        $content    The block content.
	 * @param array{tag_name?: string, class_name?: string} $selector   The tag processor query for the element to add directions to.
	 * @param string[]                                      $attributes The attributes to add to the element.
	 *
	 * @return string The updated content.
	 */
	public static function add_directions( $content, $selector, $attributes ) {
		$tags = new \WP_HTML_Tag_Processor( $content );

		while ( $tags->next_tag( $selector ) ) {
			foreach ( $attributes as $key => $value ) {
				if ( 'class' === $key ) {
					$tags->add_class( $value );
					continue;
				}

				$tags->set_attribute( $key, $value );
			}
		}

		return $tags->get_updated_html();
	}

	/**
	 * Add post transformation callbacks.
	 *
	 * @param object $post The post object.
	 *
	 * @return void
	 */
	public static function add_post_transformation_callbacks( $post ) {
		\add_filter( 'render_block_core/embed', array( self::class, 'revert_embed_links' ), 10, 2 );
		\add_filter( 'render_block_activitypub/stats', '__return_empty_string' );
		\add_filter( 'render_block_activitypub/quote', array( self::class, 'generate_quote_link' ), 10, 2 );

		// Only transform reply link if it's the first block in the post.
		$blocks = \parse_blocks( $post->post_content );
		if ( ! empty( $blocks ) && 'activitypub/reply' === $blocks[0]['blockName'] ) {
			\add_filter( 'render_block_activitypub/reply', array( self::class, 'generate_reply_link' ), 10, 2 );
		}
	}

	/**
	 * Remove post transformation callbacks.
	 *
	 * @param string $content The post content.
	 *
	 * @return string The updated content.
	 */
	public static function remove_post_transformation_callbacks( $content ) {
		\remove_filter( 'render_block_core/embed', array( self::class, 'revert_embed_links' ) );
		\remove_filter( 'render_block_activitypub/reply', array( self::class, 'generate_reply_link' ) );
		\remove_filter( 'render_block_activitypub/stats', '__return_empty_string' );
		\remove_filter( 'render_block_activitypub/quote', array( self::class, 'generate_quote_link' ) );

		return $content;
	}

	/**
	 * Generate HTML @ link for reply block.
	 *
	 * @param string $block_content The block content.
	 * @param array  $block         The block data.
	 *
	 * @return string The HTML @ link.
	 */
	public static function generate_reply_link( $block_content, $block ) {
		// Unhook ourselves after first execution to ensure only the first reply block gets transformed.
		\remove_filter( 'render_block_activitypub/reply', array( self::class, 'generate_reply_link' ) );

		// Return empty string if no URL is provided.
		if ( empty( $block['attrs']['url'] ) ) {
			return '';
		}

		$url = $block['attrs']['url'];

		// The site is not requested while its own content is built, so the author of its own post or comment is read from the database.
		if ( is_local_url( $url ) ) {
			$author_url = Base::get_local_author( $url );
		} else {
			// Try to get ActivityPub representation. Is likely already cached.
			$object     = Proxy::get( $url );
			$author_url = \is_wp_error( $object ) ? '' : string_or_empty( $object['attributedTo'] ?? null );
		}

		if ( ! $author_url ) {
			return '';
		}

		// Fetch author information. An actor of this site is read from the database.
		$author = is_local_url( $author_url ) ? Actors::get_by_resource( $author_url ) : Proxy::get( $author_url );
		if ( \is_wp_error( $author ) ) {
			return '';
		}
		$author = \is_object( $author ) ? \json_decode( $author->to_json(), true ) : $author;

		// Get webfinger identifier.
		$webfinger = string_or_empty( $author['webfinger'] ?? null );
		$username  = string_or_empty( $author['preferredUsername'] ?? null );
		if ( $webfinger ) {
			$webfinger = \str_replace( 'acct:', '', $webfinger );
		} elseif ( $username && ! empty( $author['url'] ) ) {
			// Construct webfinger-style identifier from username and domain.
			$domain    = \wp_parse_url( (string) object_to_uri( $author['url'] ), PHP_URL_HOST );
			$webfinger = '@' . $username . '@' . $domain;
		}

		if ( ! $webfinger ) {
			return '';
		}

		// The link targets the replied-to post, so it carries the reply microformat, not the mention one.
		return \sprintf(
			'<p class="ap-reply-mention"><a rel="in-reply-to ugc" class="u-in-reply-to" href="%1$s" title="%2$s">%3$s</a></p>',
			\esc_url( $url ),
			\esc_attr( $webfinger ),
			\esc_html( '@' . \strtok( $webfinger, '@' ) )
		);
	}

	/**
	 * Replace the Quote block with a plain link in the ActivityPub content.
	 *
	 * Receivers render the quoted post from the `quote` property; inlining the embed would duplicate it.
	 *
	 * @since 9.4.0
	 *
	 * @param string $block_content The block content.
	 * @param array  $block         The block data.
	 *
	 * @return string The link markup.
	 */
	public static function generate_quote_link( $block_content, $block ) {
		if ( empty( $block['attrs']['url'] ) ) {
			return '';
		}

		return \sprintf( '<p><a href="%1$s">%2$s</a></p>', \esc_url( $block['attrs']['url'] ), \esc_html( $block['attrs']['url'] ) );
	}

	/**
	 * Add the stats image as an attachment when a post contains the stats block.
	 *
	 * Parses the post content for activitypub/stats blocks and appends each
	 * as an Image attachment to the ActivityPub object.
	 *
	 * @since 8.1.0
	 *
	 * @param array    $attachments The existing attachments.
	 * @param \WP_Post $post        The post object.
	 *
	 * @return array The attachments with stats images appended.
	 */
	public static function add_stats_image_attachment( $attachments, $post ) {
		if ( ! Stats_Image::is_available() ) {
			return $attachments;
		}

		/*
		 * The stats image intentionally bypasses the `activitypub_max_image_attachments`
		 * limit because it replaces the block content rather than being an inline image
		 * extracted from the post. It is always appended so that the share-pic is
		 * included in the federated activity regardless of the attachment cap.
		 */
		$blocks       = \parse_blocks( $post->post_content );
		$stats_blocks = self::find_blocks_recursive( $blocks, 'activitypub/stats' );

		foreach ( $stats_blocks as $block ) {
			$user_id = self::get_user_id( $block['attrs']['selectedUser'] ?? 'blog' );

			if ( null === $user_id ) {
				continue;
			}

			$year = (int) ( $block['attrs']['year'] ?? (int) \gmdate( 'Y' ) - 1 );
			$url  = Stats_Image::get_url( $user_id, $year );

			if ( \is_wp_error( $url ) ) {
				continue;
			}

			// Determine mime type from URL extension.
			$mime_type = \str_ends_with( $url, '.webp' ) ? 'image/webp' : 'image/png';

			$attachments[] = array(
				'type'      => 'Image',
				'mediaType' => $mime_type,
				'url'       => $url,
				'name'      => \sprintf(
					/* translators: %d: The year */
					\__( 'Fediverse Stats %d', 'activitypub' ),
					$year
				),
			);
		}

		return $attachments;
	}

	/**
	 * Recursively find blocks of a given type in a block tree.
	 *
	 * @since 8.1.0
	 *
	 * @param array  $blocks     The parsed blocks.
	 * @param string $block_name The block name to search for.
	 *
	 * @return array The matching blocks.
	 */
	private static function find_blocks_recursive( $blocks, $block_name ) {
		$found = array();

		foreach ( $blocks as $block ) {
			if ( $block_name === $block['blockName'] ) {
				$found[] = $block;
			}

			if ( ! empty( $block['innerBlocks'] ) ) {
				$found = \array_merge( $found, self::find_blocks_recursive( $block['innerBlocks'], $block_name ) );
			}
		}

		return $found;
	}

	/**
	 * Transform Embed blocks to block level link.
	 *
	 * Remote servers will simply drop iframe elements, rendering incomplete content.
	 *
	 * @see https://www.w3.org/TR/activitypub/#security-sanitizing-content
	 * @see https://www.w3.org/wiki/ActivityPub/Primer/HTML
	 *
	 * @param string $block_content The block content (html).
	 * @param object $block         The block object.
	 *
	 * @return string A block level link
	 */
	public static function revert_embed_links( $block_content, $block ) {
		if ( ! isset( $block['attrs']['url'] ) ) {
			return $block_content;
		}

		// Escape once and reuse: the URL is also the visible link text, so it must be safe there too.
		$url = \esc_url( $block['attrs']['url'] );

		return '<p><a href="' . $url . '">' . $url . '</a></p>';
	}

	/**
	 * Convert HTML content to blocks.
	 *
	 * Tokenizes the content with wp_html_split(), tracks nesting depth,
	 * and wraps each top-level element in block comment delimiters.
	 *
	 * @since 8.1.0
	 *
	 * @param string $content The HTML content.
	 *
	 * @return string The content converted to blocks.
	 */
	public static function convert_from_html( $content ) {
		if ( empty( $content ) ) {
			return '';
		}

		$tokens       = \wp_html_split( $content );
		$_content     = '';
		$depth        = 0;
		$current_tag  = '';
		$current_html = '';

		foreach ( $tokens as $token ) {
			if ( '' === $token ) {
				continue;
			}

			// Text content — accumulate only inside a top-level element.
			if ( '<' !== $token[0] ) {
				if ( $depth > 0 ) {
					$current_html .= $token;
				}
				continue;
			}

			// Closing tag.
			if ( '/' === $token[1] ) {
				$current_html .= $token;
				--$depth;

				if ( 0 === $depth && '' !== $current_tag ) {
					$_content    .= self::to_block( $current_tag, $current_html );
					$current_tag  = '';
					$current_html = '';
				}
				continue;
			}

			// Extract the tag name from the opening tag.
			if ( ! \preg_match( '/^<([a-zA-Z][a-zA-Z0-9]*)/', $token, $m ) ) {
				if ( $depth > 0 ) {
					$current_html .= $token;
				}
				continue;
			}

			$tag = \strtoupper( $m[1] );

			// Start of a new top-level element.
			if ( 0 === $depth ) {
				$current_tag  = $tag;
				$current_html = $token;
			} else {
				$current_html .= $token;
			}

			// Void elements don't increase depth — flush immediately at top level.
			if ( \in_array( $tag, self::VOID_TAGS, true ) ) {
				if ( 0 === $depth && '' !== $current_tag ) {
					$_content    .= self::to_block( $current_tag, $current_html );
					$current_tag  = '';
					$current_html = '';
				}
			} else {
				++$depth;
			}
		}

		return $_content;
	}

	/**
	 * Wrap an HTML element in block comment delimiters.
	 *
	 * @since 8.1.0
	 *
	 * @param string $tag  The uppercase tag name.
	 * @param string $html The element HTML.
	 *
	 * @return string The block-wrapped HTML, or empty string for skipped tags.
	 */
	private static function to_block( $tag, $html ) {
		if ( \in_array( $tag, self::SKIP_TAGS, true ) ) {
			return '';
		}

		$block_type  = self::BLOCK_MAP[ $tag ] ?? 'html';
		$block_attrs = array();

		if ( 'OL' === $tag ) {
			$block_attrs['ordered'] = true;
		}

		return \get_comment_delimited_block_content( $block_type, $block_attrs, \trim( $html ) );
	}

	/**
	 * Filter the main query to exclude replies.
	 *
	 * Adds a WHERE clause to exclude posts containing the `activitypub/reply`
	 * block when the visitor has explicitly requested the "Posts" tab via
	 * `?filter=posts`. This filters the main query so that Query Loop blocks
	 * with `inherit: true` also pick up the filter.
	 *
	 * The filter only attaches on that explicit opt-in. Admin, feed, and any
	 * regular frontend request (front page, archives, search…) are never
	 * touched, which is why no block-presence probing is needed: the only
	 * way `?filter=posts` appears in a URL is from a click on the
	 * `activitypub/posts-and-replies` tab block.
	 *
	 * @since 8.1.0
	 *
	 * @param WP_Query $query The WP_Query instance.
	 *
	 * @return void
	 */
	public static function filter_query_loop_vars( $query ) {
		// Never touch admin or feed queries.
		if ( \is_admin() || $query->is_feed() ) {
			return;
		}

		if ( ! $query->is_main_query() || $query->is_singular() ) {
			return;
		}

		// Skip the reply-exclusion filter for queries that only target
		// non-ActivityPub post types to avoid a full table scan.
		$query_post_type = $query->get( 'post_type' );
		if ( ! empty( $query_post_type ) && 'any' !== $query_post_type ) {
			$query_post_types = (array) $query_post_type;
			if ( ! \array_intersect( $query_post_types, \get_post_types_by_support( 'activitypub' ) ) ) {
				return;
			}
		}

		// Only filter when the "Posts" tab has been explicitly selected.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['filter'] ) || 'posts' !== \sanitize_key( \wp_unslash( $_GET['filter'] ) ) ) {
			return;
		}

		\add_filter( 'posts_where', array( self::class, 'exclude_replies_where' ) );
	}

	/**
	 * Exclude posts containing the activitypub/reply block.
	 *
	 * Removes itself after the first execution to avoid
	 * affecting secondary queries on the same page.
	 *
	 * @since 8.1.0
	 *
	 * @param string $where The WHERE clause.
	 * @return string Modified WHERE clause.
	 */
	public static function exclude_replies_where( $where ) {
		\remove_filter( 'posts_where', array( self::class, 'exclude_replies_where' ) );

		global $wpdb;

		$where .= $wpdb->prepare(
			" AND {$wpdb->posts}.post_content NOT LIKE %s",
			'%<!-- wp:activitypub/reply%'
		);

		return $where;
	}
}
