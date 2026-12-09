<?php
/**
 * WordPress Post Transformer Class file.
 *
 * @package Activitypub
 */

namespace Activitypub\Transformer;

use Activitypub\Activity\Base_Object;
use Activitypub\Collection\Actors;
use Activitypub\Collection\Interactions;
use Activitypub\Collection\Replies;
use Activitypub\Model\Blog;
use Activitypub\Proxy;
use Activitypub\Shortcodes;

use function Activitypub\esc_hashtag;
use function Activitypub\generate_post_summary;
use function Activitypub\get_content_visibility;
use function Activitypub\get_content_warning;
use function Activitypub\get_enclosures;
use function Activitypub\get_max_attachments;
use function Activitypub\get_post_id;
use function Activitypub\get_post_url;
use function Activitypub\get_rest_url_by_path;
use function Activitypub\is_post_publicly_queryable;
use function Activitypub\is_single_user;
use function Activitypub\object_to_id;
use function Activitypub\site_supports_blocks;

/**
 * WordPress Post Transformer.
 *
 * The Post Transformer is responsible for transforming a WP_Post object into different other
 * Object-Types.
 *
 * Currently supported are:
 *
 * - Activitypub\Activity\Base_Object
 *
 * @property \WP_Post $item The post being transformed.
 */
class Post extends Base {
	/**
	 * The User as Actor Object.
	 *
	 * @var \Activitypub\Activity\Actor
	 */
	private $actor_object = null;

	/**
	 * The content.
	 *
	 * @var string|false False indicates not yet computed.
	 */
	private $content = false;

	/**
	 * The summary.
	 *
	 * @var string|false False indicates not yet computed.
	 */
	private $summary = false;

	/**
	 * The tags.
	 *
	 * @var array|false False indicates not yet computed.
	 */
	private $tags = false;

	/**
	 * The attachment.
	 *
	 * @var array|false False indicates not yet computed.
	 */
	private $attachment = false;

	/**
	 * The mentions.
	 *
	 * @var array|false False indicates not yet computed.
	 */
	private $mentions = false;

	/**
	 * The in_reply_to.
	 *
	 * @var string|array|null|false False indicates not yet computed.
	 */
	private $in_reply_to = false;

	/**
	 * The quoted object URI, or null once resolved to "not a quote".
	 *
	 * @since 9.4.0
	 *
	 * @var string|null|false
	 */
	private $quote = false;

	/**
	 * Transforms the WP_Post object to an ActivityPub Object
	 *
	 * @return \Activitypub\Activity\Base_Object The ActivityPub Object
	 */
	public function to_object() {
		/*
		 * A redacted (password-protected or non-public) post is, from the
		 * Fediverse's perspective, gone — the soft-delete path that reaches here
		 * emits a Delete. Represent it as a Tombstone: content-free by type, so
		 * no body-derived field (content, summary, tags, @-mentions, location,
		 * attachments…) can ever leak, even one added to the transformer later.
		 *
		 * Address the teardown to the public collection. A post only reaches the
		 * soft-delete path after being federated, and only public / quiet-public
		 * posts federate (private and local ones never do), so the original
		 * audience was always public — broadcasting the Delete tears the copy
		 * down everywhere it may exist. Private/direct activities are deleted via
		 * their own outbox path and keep their original (non-public) audience, so
		 * they are not affected by this.
		 */
		if ( $this->is_redacted() ) {
			$tombstone = $this->to_tombstone();
			$tombstone->set_to( array( 'https://www.w3.org/ns/activitystreams#Public' ) );

			return $tombstone;
		}

		$post   = $this->item;
		$object = parent::to_object();

		$content_warning = get_content_warning( $post );
		if ( ! empty( $content_warning ) ) {
			$object->set_sensitive( true );
			$object->set_summary( $content_warning );
			$object->set_summary_map( null );
			$object->set_dcterms( array( 'subject' => $content_warning ) );
		}

		return $object;
	}

	/**
	 * Returns a Tombstone object for the post.
	 *
	 * @return Base_Object The Tombstone object.
	 */
	public function to_tombstone() {
		$object = new Base_Object();
		$object->set_type( 'Tombstone' );
		$object->set_id( $this->get_id() );
		// Preserve the permalink so the tombstone registry can resolve a request
		// to it, even on sites whose ActivityPub ID is the post-ID URL (?p=123).
		$object->set_url( $this->get_url() );
		$object->set_former_type( $this->get_type() );
		$object->set_published( $this->get_published() );
		$object->set_updated( $this->get_updated() );

		$deleted_at = \get_post_meta( $this->item->ID, 'activitypub_deleted_at', true );
		if ( $deleted_at ) {
			$object->set_deleted( \gmdate( ACTIVITYPUB_DATE_TIME_RFC3339, $deleted_at ) );
		}

		return $object;
	}

	/**
	 * Get the content visibility.
	 *
	 * @return string The content visibility.
	 */
	public function get_content_visibility() {
		if ( ! $this->content_visibility ) {
			return get_content_visibility( $this->item );
		}

		return $this->content_visibility;
	}

	/**
	 * Get the Interaction Policy.
	 *
	 * @see https://docs.gotosocial.org/en/latest/federation/interaction_policy/
	 *
	 * @return array The interaction policy.
	 */
	public function get_interaction_policy() {
		return array(
			'canAnnounce' => $this->get_public_interaction_policy(),
			'canLike'     => $this->get_public_interaction_policy(),
			'canQuote'    => $this->get_quote_policy(),
			'canReply'    => $this->get_public_interaction_policy(),
		);
	}

	/**
	 * Returns the User-Object of the Author of the Post.
	 *
	 * If `single_user` mode is enabled, the Blog-User is returned.
	 *
	 * @return \Activitypub\Activity\Actor The User-Object.
	 */
	public function get_actor_object() {
		if ( $this->actor_object ) {
			return $this->actor_object;
		}

		$blog_user          = new Blog();
		$this->actor_object = $blog_user;

		if ( is_single_user() ) {
			return $blog_user;
		}

		$user = Actors::get_by_id( (int) $this->item->post_author );

		if ( $user && ! \is_wp_error( $user ) ) {
			$this->actor_object = $user;
			return $user;
		}

		return $blog_user;
	}

	/**
	 * Returns the ID of the Post.
	 *
	 * Posts past `activitypub_last_post_with_permalink_as_id` use the post-ID URL
	 * as their canonical ActivityPub ID — stable across slug changes. Posts at
	 * or below the threshold are *legacy* and use their permalink as the ID,
	 * which means a slug change effectively renames the federated object.
	 *
	 * On withdrawal, the saved canonical URL preserves the published identity
	 * even if the status change also changes the permalink or slug.
	 *
	 * @return string The Posts ID.
	 */
	public function get_id() {
		return get_post_id( $this->item->ID );
	}

	/**
	 * Returns the URL of the Post.
	 *
	 * @return string The Posts URL.
	 */
	public function get_url() {
		return get_post_url( $this->item );
	}

	/**
	 * Returns the User-URL of the Author of the Post.
	 *
	 * If `single_user` mode is enabled, the URL of the Blog-User is returned.
	 *
	 * @return string The User-URL.
	 */
	protected function get_attributed_to() {
		return $this->get_actor_object()->get_id();
	}

	/**
	 * Returns the featured image as `Image`.
	 *
	 * @return array|null The Image or null if no image is available.
	 */
	protected function get_image() {
		$post_id = $this->item->ID;

		// List post thumbnail first if this post has one.
		if (
			! \function_exists( 'has_post_thumbnail' ) ||
			! \has_post_thumbnail( $post_id )
		) {
			return null;
		}

		$id         = \get_post_thumbnail_id( $post_id );
		$image_size = 'large';

		/**
		 * Filter the image URL returned for each post.
		 *
		 * @param array|false $thumbnail  The image URL, or false if no image is available.
		 * @param int         $id         The attachment ID.
		 * @param string      $image_size The image size to retrieve. Set to 'large' by default.
		 */
		$thumbnail = \apply_filters(
			'activitypub_get_image',
			$this->get_attachment_image_src( $id, $image_size ),
			$id,
			$image_size
		);

		if ( ! $thumbnail ) {
			return null;
		}

		$mime_type = \get_post_mime_type( $id );

		$image = array(
			'type'      => 'Image',
			'url'       => \esc_url_raw( $thumbnail[0] ),
			'mediaType' => \esc_attr( $mime_type ),
		);

		$alt = \get_post_meta( $id, '_wp_attachment_image_alt', true );
		if ( $alt ) {
			$image['name'] = \wp_strip_all_tags( \html_entity_decode( $alt, ENT_QUOTES, 'UTF-8' ) );
		}

		return $image;
	}

	/**
	 * Returns a poster image for a media attachment, based on the Featured Image with a
	 * fallback to the site-icon.
	 *
	 * Stays `protected` rather than `private`: the podcast integrations extend this class and
	 * call it, and {@see Base::transform_attachment()} calls it from the parent.
	 *
	 * Deliberately not called `get_icon()`: {@see Base::transform_object_properties()} maps each
	 * getter onto the property of the same name, and FEP-b2b8 reserves `icon` for the author's
	 * avatar.
	 *
	 * @since 9.4.0 Renamed from `get_icon()`, so it no longer maps onto the object.
	 *
	 * @see https://fediverse.codeberg.page/fep/fep/b2b8/
	 *
	 * @return array|null The poster image or null if none is available.
	 */
	protected function get_media_icon() {
		$post_id = $this->item->ID;

		// List post thumbnail first if this post has one.
		if ( \has_post_thumbnail( $post_id ) ) {
			$id = \get_post_thumbnail_id( $post_id );
		} else {
			// Try site_logo, falling back to site_icon, first.
			$id = \get_option( 'site_icon' );
		}

		if ( ! $id ) {
			return null;
		}

		$image_size = 'thumbnail';

		/**
		 * Filter the image URL returned for each post.
		 *
		 * @param array|false $thumbnail  The image URL, or false if no image is available.
		 * @param int         $id         The attachment ID.
		 * @param string      $image_size The image size to retrieve. Set to 'large' by default.
		 */
		$thumbnail = \apply_filters(
			'activitypub_get_image',
			$this->get_attachment_image_src( $id, $image_size ),
			$id,
			$image_size
		);

		if ( ! $thumbnail ) {
			return null;
		}

		$mime_type = \get_post_mime_type( $id );

		$image = array(
			'type'      => 'Image',
			'url'       => \esc_url_raw( $thumbnail[0] ),
			'mediaType' => \esc_attr( $mime_type ),
		);

		$alt = \get_post_meta( $id, '_wp_attachment_image_alt', true );
		if ( $alt ) {
			$image['name'] = \wp_strip_all_tags( \html_entity_decode( $alt, ENT_QUOTES, 'UTF-8' ) );
		}

		return $image;
	}

	/**
	 * Generates all Media Attachments for a Post.
	 *
	 * @return array The Attachments.
	 */
	protected function get_attachment() {
		if ( false !== $this->attachment ) {
			return $this->attachment;
		}

		$max_media = get_max_attachments( $this->item->ID );

		if ( 0 === $max_media ) {
			$this->attachment = array();

			return $this->attachment;
		}

		$media = array(
			'image' => array(),
			'audio' => array(),
			'video' => array(),
		);
		$id    = $this->item->ID;

		// List post thumbnail first if this post has one.
		if ( \has_post_thumbnail( $id ) ) {
			$media['image'][] = array( 'id' => \get_post_thumbnail_id( $id ) );
		}

		$media = $this->get_enclosures( $media );

		if ( site_supports_blocks() && \has_blocks( $this->item->post_content ) ) {
			$media = $this->get_block_attachments( $media, $max_media );
		} else {
			$media = $this->parse_html_images( $media, $max_media, $this->item->post_content );
		}

		$media = $this->filter_media_by_object_type( $media, \get_post_format( $this->item ), $this->item );

		/**
		 * Filter the attachment IDs for a post.
		 *
		 * @param array    $media The media array grouped by type.
		 * @param \WP_Post $item  The post object.
		 *
		 * @return array The filtered attachment IDs.
		 */
		$media = \apply_filters( 'activitypub_attachment_ids', $media, $this->item );

		// Deduplicate and limit after filter to ensure plugins adding attachments don't cause duplicates.
		$media = $this->filter_unique_attachments( $media );
		$media = \array_slice( $media, 0, $max_media );

		$attachments = \array_filter( \array_map( array( $this, 'transform_attachment' ), $media ) );

		/**
		 * Filter the attachments for a post.
		 *
		 * @param array    $attachments The attachments.
		 * @param \WP_Post $item        The post object.
		 *
		 * @return array The filtered attachments.
		 */
		$this->attachment = \apply_filters( 'activitypub_attachments', $attachments, $this->item );

		return $this->attachment;
	}

	/**
	 * Returns the ActivityStreams 2.0 Object-Type for a Post based on the
	 * settings and the Post-Type.
	 *
	 * @see https://www.w3.org/TR/activitystreams-vocabulary/#activity-types
	 *
	 * @return string The Object-Type.
	 */
	protected function get_type() {
		$post_format_setting = \get_option( 'activitypub_object_type', ACTIVITYPUB_DEFAULT_OBJECT_TYPE );

		if ( 'wordpress-post-format' !== $post_format_setting ) {
			$object_type = \ucfirst( $post_format_setting );
		} elseif ( ! \post_type_supports( $this->item->post_type, 'title' ) || ! $this->item->post_title ) {
			$object_type = 'Note';
		} elseif ( 'page' === \get_post_type( $this->item ) ) {
			$object_type = 'Page';
		} elseif ( ! \get_post_format( $this->item ) ) {
			$object_type = 'Article';
		} else {
			$object_type = 'Note';
		}

		/**
		 * Filters the ActivityPub object type for a post.
		 *
		 * Allows downstream consumers to override the discriminator that
		 * decides whether a post federates as Note, Article, or Page.
		 * The filtered value propagates to all internal callers of
		 * get_type(), including former_type/tombstone handling,
		 * summary and title decisions, the content template, and the
		 * preview guard, not only the wire-format type property.
		 *
		 * @since 8.1.1
		 *
		 * @param string   $object_type The computed ActivityPub object type.
		 * @param \WP_Post $post        The WordPress post being transformed.
		 */
		return \apply_filters( 'activitypub_post_object_type', $object_type, $this->item );
	}

	/**
	 * Returns the Audience for the Post.
	 *
	 * @return string|null The audience.
	 */
	public function get_audience() {
		$actor_mode = \get_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		if ( ACTIVITYPUB_ACTOR_AND_BLOG_MODE === $actor_mode ) {
			$blog = new Blog();
			return $blog->get_id();
		}

		return null;
	}

	/**
	 * Returns a list of Tags, used in the Post.
	 *
	 * This includes hashtags, mentions, and categories.
	 *
	 * The default category is excluded while it still has the name WordPress gives it on
	 * install ("Uncategorized"): then it says nothing about the post. A renamed default
	 * category is used on purpose and federates like any other.
	 *
	 * @return array The list of tags.
	 */
	protected function get_tag() {
		if ( false !== $this->tags ) {
			return $this->tags;
		}

		$tags = parent::get_tag();

		$post_tags = \get_the_tags( $this->item->ID );
		if ( $post_tags ) {
			foreach ( $post_tags as $post_tag ) {
				// Tag can be empty.
				if ( ! $post_tag ) {
					continue;
				}

				$tags[] = array(
					'type' => 'Hashtag',
					'href' => \esc_url_raw( \get_tag_link( $post_tag->term_id ) ),
					'name' => esc_hashtag( $post_tag->name ),
				);
			}
		}

		$default_category = (int) \get_option( 'default_category' );

		foreach ( \get_the_category( $this->item->ID ) as $term ) {
			if ( (int) $term->term_id === $default_category && $this->is_uncategorized( $term->name ) ) {
				continue;
			}

			$transformer = Factory::get_transformer( $term );

			if ( ! \is_wp_error( $transformer ) ) {
				$tags[] = $transformer->to_object()->to_array( false );
			}
		}

		$this->tags = \array_unique( $tags, SORT_REGULAR );

		return $this->tags;
	}

	/**
	 * Whether a name is the one core gives the default category on install: "Uncategorized", in
	 * English or in the site's language (not the user's). The locale is only switched when needed.
	 *
	 * @param string $name The name of the category.
	 *
	 * @return bool True if it is the install name.
	 */
	private function is_uncategorized( $name ) {
		if ( 'Uncategorized' === $name ) {
			return true;
		}

		$switched      = \switch_to_locale( \get_locale() );
		$uncategorized = \__( 'Uncategorized', 'default' );

		if ( $switched ) {
			\restore_previous_locale();
		}

		return $uncategorized === $name;
	}

	/**
	 * Returns the summary for the ActivityPub Item.
	 *
	 * The summary will be generated based on the user settings and only if the
	 * object type is not set to `note`.
	 *
	 * @return string|null The summary or null if the object type is `note`.
	 */
	protected function get_summary() {
		if ( 'Note' === $this->get_type() ) {
			return null;
		}

		if ( false !== $this->summary ) {
			return $this->summary;
		}

		$this->summary = generate_post_summary( $this->item );

		return $this->summary;
	}

	/**
	 * Returns the title for the ActivityPub Item.
	 *
	 * The title will be generated based on the user settings and only if the
	 * object type is not set to `note`.
	 *
	 * @return string|null The title or null if the object type is `note`.
	 */
	protected function get_name() {
		if ( 'Note' === $this->get_type() ) {
			return null;
		}

		$title = \get_the_title( $this->item->ID );

		if ( ! $title ) {
			return null;
		}

		return \wp_strip_all_tags(
			\html_entity_decode(
				$title
			)
		);
	}

	/**
	 * Returns the content for the ActivityPub Item.
	 *
	 * The content will be generated based on the user settings.
	 *
	 * @return string The content.
	 */
	protected function get_content() {
		if ( false !== $this->content ) {
			return $this->content;
		}

		global $post;

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$post    = $this->item;
		$content = $this->get_post_content_template();

		/**
		 * Provides an action hook so plugins can add their own hooks/filters before AP content is generated.
		 *
		 * Example: if a plugin adds a filter to `the_content` to add a button to the end of posts, it can also remove that filter here.
		 *
		 * @param \WP_Post $post The post object.
		 */
		\do_action( 'activitypub_before_get_content', $post );

		// It seems that shortcodes are only applied to published posts.
		if ( \is_preview() ) {
			$post->post_status = 'publish';
		}

		// Register our shortcodes just in time.
		Shortcodes::register();
		// Fill in the shortcodes.
		\setup_postdata( $post );
		$content = \do_shortcode( $content );
		\wp_reset_postdata();

		// Don't need these anymore, should never appear in a post.
		Shortcodes::unregister();

		/**
		 * Filters the post content after it was transformed for ActivityPub.
		 *
		 * @param string   $content The transformed post content.
		 * @param \WP_Post $post    The post object being transformed.
		 */
		$this->content = \apply_filters( 'activitypub_the_content', $content, $post );

		return $this->content;
	}

	/**
	 * Returns the in-reply-to URL of the post.
	 *
	 * @see https://www.w3.org/TR/activitystreams-vocabulary/#dfn-inreplyto
	 *
	 * @return string|array|null The in-reply-to URL of the post.
	 */
	protected function get_in_reply_to() {
		if ( false !== $this->in_reply_to ) {
			return $this->in_reply_to;
		}

		if ( ! site_supports_blocks() ) {
			$this->in_reply_to = null;
			return $this->in_reply_to;
		}

		$reply_urls = array();
		$blocks     = \parse_blocks( $this->item->post_content );

		foreach ( $blocks as $block ) {
			if ( 'activitypub/reply' === $block['blockName'] && isset( $block['attrs']['url'] ) ) {

				// Check if the URL has been validated as ActivityPub. Default to true for backwards compatibility.
				if ( $block['attrs']['isValidActivityPub'] ?? true ) {
					$reply_urls[] = $this->get_canonical_reply_url( $block['attrs']['url'] );
				}
			}
		}

		if ( empty( $reply_urls ) ) {
			$this->in_reply_to = null;

			return $this->in_reply_to;
		}

		if ( 1 === \count( $reply_urls ) ) {
			$this->in_reply_to = \current( $reply_urls );

			return $this->in_reply_to;
		}

		$this->in_reply_to = \array_values( \array_unique( $reply_urls ) );

		return $this->in_reply_to;
	}

	/**
	 * Returns the id of the object a reply URL points at.
	 *
	 * A link to a post as seen from another server, like `https://a.example/@user@b.example/123`,
	 * redirects to the post on its own server. The reply is sent to the id of that post.
	 *
	 * @since unreleased
	 *
	 * @param string $url The URL from the reply block.
	 *
	 * @return string The object id, or the URL if the object cannot be fetched.
	 */
	private function get_canonical_reply_url( $url ) {
		$object = Proxy::get( $url );

		if ( \is_wp_error( $object ) ) {
			return $url;
		}

		return object_to_id( $object ) ?? $url;
	}

	/**
	 * Returns the URI quoted by the first valid Quote block.
	 *
	 * @see https://codeberg.org/fediverse/fep/src/branch/main/fep/044f/fep-044f.md
	 * @since 9.4.0
	 *
	 * @return string|null The quoted object URI, or null if there is none or the quote was rejected.
	 */
	public function get_quote() {
		if ( false !== $this->quote ) {
			return $this->quote;
		}

		$this->quote = null;

		if ( ! site_supports_blocks() ) {
			return $this->quote;
		}

		foreach ( \parse_blocks( $this->item->post_content ) as $block ) {
			// Blocks whose URL failed the editor's ActivityPub check are not federated as quotes.
			if ( 'activitypub/quote' === $block['blockName'] && ! empty( $block['attrs']['url'] ) && ( $block['attrs']['isValidActivityPub'] ?? true ) ) {
				$this->quote = $block['attrs']['url'];
				break;
			}
		}

		// A rejection only covers the URL it was answered for; a new URL starts a new handshake.
		if ( $this->quote && \get_post_meta( $this->item->ID, '_activitypub_quote_rejected', true ) && \get_post_meta( $this->item->ID, '_activitypub_quote_request', true ) === $this->quote ) {
			$this->quote = null;
		}

		return $this->quote;
	}

	/**
	 * Returns the Fedibird alias of the quote property.
	 *
	 * @since 9.4.0
	 *
	 * @return string|null The quoted object URI.
	 */
	protected function get_quote_uri() {
		return $this->get_quote();
	}

	/**
	 * Returns the Misskey alias of the quote property.
	 *
	 * @since 9.4.0
	 *
	 * @return string|null The quoted object URI.
	 */
	protected function get__misskey_quote() {
		return $this->get_quote();
	}

	/**
	 * Returns the QuoteAuthorization stamp URI once the quoted author accepted.
	 *
	 * @since 9.4.0
	 *
	 * @return string|null The stamp URI or null.
	 */
	protected function get_quote_authorization() {
		$quote = $this->get_quote();

		// The stamp authorizes exactly one quoted object; after a URL change it no longer applies.
		if ( ! $quote || \get_post_meta( $this->item->ID, '_activitypub_quote_request', true ) !== $quote ) {
			return null;
		}

		return \get_post_meta( $this->item->ID, '_activitypub_quote_authorization', true ) ?: null;
	}

	/**
	 * Returns the published date of the post.
	 *
	 * @return string The published date of the post.
	 */
	protected function get_published() {
		$published = \strtotime( $this->item->post_date_gmt );

		return \gmdate( ACTIVITYPUB_DATE_TIME_RFC3339, $published );
	}

	/**
	 * Returns the updated date of the post.
	 *
	 * @return string|null The updated date of the post.
	 */
	protected function get_updated() {
		$published = \strtotime( $this->item->post_date_gmt );
		$updated   = \strtotime( $this->item->post_modified_gmt );

		if ( $updated > $published ) {
			return \gmdate( ACTIVITYPUB_DATE_TIME_RFC3339, $updated );
		}

		return null;
	}

	/**
	 * Returns the location of the post as a Place object.
	 *
	 * Uses WordPress Geodata post meta fields to build the location.
	 *
	 * @see https://codex.wordpress.org/Geodata
	 * @see https://www.w3.org/TR/activitystreams-vocabulary/#dfn-location
	 *
	 * @return array|null The Place object or null if no public geodata is available.
	 */
	protected function get_location() {
		$post_id = $this->item->ID;
		$meta    = \get_post_meta( $post_id );

		// If geo_public exists and is explicitly set to 0, don't share location.
		if ( isset( $meta['geo_public'] ) && '0' === $meta['geo_public'][0] ) {
			return null;
		}

		// Both latitude and longitude are required for a valid location.
		// Use is_numeric() instead of empty() since 0 is a valid coordinate (Equator/Prime Meridian).
		$has_latitude  = isset( $meta['geo_latitude'][0] ) && \is_numeric( $meta['geo_latitude'][0] );
		$has_longitude = isset( $meta['geo_longitude'][0] ) && \is_numeric( $meta['geo_longitude'][0] );

		if ( ! $has_latitude || ! $has_longitude ) {
			return null;
		}

		$place = array(
			'type'      => 'Place',
			'latitude'  => (float) $meta['geo_latitude'][0],
			'longitude' => (float) $meta['geo_longitude'][0],
		);

		// Add the address/name if available.
		if ( ! empty( $meta['geo_address'][0] ) ) {
			$place['name'] = \sanitize_text_field( $meta['geo_address'][0] );
		}

		/**
		 * Filter the location Place object for a post.
		 *
		 * @param array    $place   The Place object.
		 * @param \WP_Post $post    The post object.
		 * @param int      $post_id The post ID.
		 *
		 * @return array|null The filtered Place object or null to disable location.
		 */
		return \apply_filters( 'activitypub_post_location', $place, $this->item, $post_id );
	}

	/**
	 * Helper function to extract the @-Mentions from the post content.
	 *
	 * @return array The list of @-Mentions.
	 */
	protected function get_mentions() {
		if ( false !== $this->mentions ) {
			return $this->mentions;
		}

		/**
		 * Filter the mentions in the post content.
		 *
		 * @param array    $mentions The mentions.
		 * @param string   $content  The post content.
		 * @param \WP_Post $post     The post object.
		 *
		 * @return array The filtered mentions.
		 */
		$this->mentions = \apply_filters(
			'activitypub_extract_mentions',
			array(),
			$this->item->post_content . ' ' . $this->item->post_excerpt,
			$this->item
		);

		return $this->mentions;
	}

	/**
	 * Whether the post should be redacted from ActivityPub representations.
	 *
	 * Redaction is fail-closed at a single boundary: `to_object()` returns a
	 * Tombstone instead of transforming the post, so no body-derived field
	 * (content, summary, name, preview, attachments, image/icon, tags, mentions,
	 * in-reply-to, location) is ever read — not even one added to the transformer
	 * later. This is the only caller of this gate.
	 *
	 * A post is redacted exactly when it is not publicly queryable — the same
	 * predicate the scheduler uses to decide a federated post should emit a
	 * Delete (`is_post_publicly_queryable()`), so the two never disagree. That
	 * covers non-public status, password protection, the `local`/`private`
	 * content-visibility meta, and a post type that no longer supports
	 * ActivityPub. The Fediverse Preview keeps working because
	 * `is_post_publicly_queryable()` itself treats a draft/pending/scheduled
	 * post as queryable during a `?preview=true` request from a user who can
	 * edit it.
	 *
	 * Note: we deliberately rely on `is_post_publicly_queryable()` rather than
	 * `post_password_required()`. Federation output is per-instance, never
	 * per-request, and `post_password_required()` returns false when a valid
	 * `wp-postpass` cookie is on the current request (e.g. an editor who unlocked
	 * the post), which would leak the protected body into an outbox snapshot.
	 *
	 * @return boolean True if the post must be redacted, false otherwise.
	 */
	protected function is_redacted() {
		return ! is_post_publicly_queryable( $this->item );
	}

	/**
	 * Get enclosures for a post.
	 *
	 * @param array $media The media array grouped by type.
	 *
	 * @return array The media array extended with enclosures.
	 */
	protected function get_enclosures( $media ) {
		$enclosures = get_enclosures( $this->item->ID );

		if ( ! $enclosures ) {
			return $media;
		}

		foreach ( $enclosures as $enclosure ) {
			// Check if URL is an attachment.
			$attachment_id = \attachment_url_to_postid( $enclosure['url'] );

			if ( $attachment_id ) {
				$enclosure['id']        = $attachment_id;
				$enclosure['url']       = \wp_get_attachment_url( $attachment_id );
				$enclosure['mediaType'] = \get_post_mime_type( $attachment_id );
			}

			$mime_type         = $enclosure['mediaType'];
			$media_type        = \strtok( $mime_type, '/' );
			$enclosure['type'] = \ucfirst( $media_type );

			switch ( $media_type ) {
				case 'image':
					$media['image'][] = $enclosure;
					break;
				case 'audio':
					$media['audio'][] = $enclosure;
					break;
				case 'video':
					$media['video'][] = $enclosure;
					break;
			}
		}

		return $media;
	}

	/**
	 * Get media attachments from blocks. They will be formatted as ActivityPub attachments, not as WP attachments.
	 *
	 * The media is read from the saved blocks, and only kept when a logged-out visitor sees it.
	 * For that the content is rendered: this runs inside transform_object_properties(), where the
	 * visitor is logged out and is_activitypub_request() is true. While rendering, a block keeps
	 * its delimiters when its own markup is in its output. A block that a membership plugin or
	 * the block's own visibility setting removes, or replaces with a notice, has none. The media
	 * of the rendered blocks is read the same way, and only what is in both is attached.
	 *
	 * The rendered content only says what is visible. It can hold block markup the author did
	 * not write, from an embed for example, so no media is taken from it.
	 *
	 * @param array $media     The media array grouped by type.
	 * @param int   $max_media The maximum number of attachments to return.
	 *
	 * @return array The attachments.
	 */
	protected function get_block_attachments( $media, $max_media ) {
		// Max media can't be negative or zero.
		if ( $max_media <= 0 ) {
			return array();
		}

		// Media that does not come from a block, like the featured image, was collected before and stays.
		$collected = \array_map( 'count', $media );
		$media     = $this->get_media_from_blocks( \parse_blocks( $this->item->post_content ), $media );

		// Without media in the blocks there is nothing to check.
		if ( \array_map( 'count', $media ) === $collected ) {
			return $media;
		}

		global $post;

		$keep_delimiters = static function ( $html, $block ) {
			if ( empty( $block['blockName'] ) ) {
				return $html;
			}

			/**
			 * Filters the class that tells that a block's own markup is in its output.
			 *
			 * @since 9.5.0
			 *
			 * @param string $class      The class, by default the one WordPress generates for the block.
			 * @param string $block_name The block name.
			 */
			$class = \apply_filters( 'activitypub_block_class', \wp_get_block_default_classname( $block['blockName'] ), $block['blockName'] );

			// A plugin that shows a notice in place of a block leaves the attributes, so the block's own markup has to be there.
			if ( ! \str_contains( $html, (string) $class ) ) {
				return $html;
			}

			return \get_comment_delimited_block_content( $block['blockName'], $block['attrs'] ?? array(), $html );
		};

		// Membership plugins read the post from the loop, as get_content() sets it up.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$post = $this->item;
		\setup_postdata( $post );
		\add_filter( 'render_block', $keep_delimiters, PHP_INT_MAX, 2 );

		/** This filter is documented in wp-includes/post-template.php */
		$content = \apply_filters( 'the_content', $this->item->post_content );

		\remove_filter( 'render_block', $keep_delimiters, PHP_INT_MAX );
		\wp_reset_postdata();

		// The media of the blocks a logged-out visitor sees. Only its IDs are used.
		$visible = $this->get_media_from_blocks( \parse_blocks( $content ), \array_fill_keys( \array_keys( $media ), array() ) );

		foreach ( $media as $type => $items ) {
			$visible_ids = \wp_list_pluck( $visible[ $type ] ?? array(), 'id' );

			foreach ( $items as $index => $item ) {
				if ( $index >= ( $collected[ $type ] ?? 0 ) && ! \in_array( $item['id'] ?? null, $visible_ids, true ) ) {
					unset( $media[ $type ][ $index ] );
				}
			}

			$media[ $type ] = \array_values( $media[ $type ] );
		}

		return $media;
	}

	/**
	 * Recursively get media IDs from blocks.
	 *
	 * @param array $blocks The blocks to search for media IDs.
	 * @param array $media  The media IDs to append new IDs to.
	 *
	 * @return array The image IDs.
	 */
	protected function get_media_from_blocks( $blocks, $media ) {
		foreach ( $blocks as $block ) {
			// Recurse into inner blocks.
			if ( ! empty( $block['innerBlocks'] ) ) {
				$media = $this->get_media_from_blocks( $block['innerBlocks'], $media );
			}

			// The text between two blocks has no name and no media.
			if ( empty( $block['blockName'] ) ) {
				continue;
			}

			/**
			 * Filters the media of a block, so that a plugin can add the media of its own blocks.
			 *
			 * The filter runs for the saved blocks and for the blocks a logged-out visitor sees,
			 * and media is attached when both runs return it. A block whose markup does not have
			 * the class WordPress generates for it has to name its class with the
			 * `activitypub_block_class` filter, or it never counts as visible.
			 *
			 * @since 9.5.0
			 *
			 * @param array $media The media array grouped by type (`image`, `audio`, `video`), each item with an `id`.
			 * @param array $block The parsed block. It always has a name.
			 */
			$filtered = \apply_filters( 'activitypub_block_media', $media, $block );
			$media    = \is_array( $filtered ) ? $filtered : $media;

			switch ( $block['blockName'] ) {
				case 'core/image':
				case 'core/cover':
					if ( ! empty( $block['attrs']['id'] ) ) {
						$alt       = '';
						$processor = new \WP_HTML_Tag_Processor( $block['innerHTML'] );
						if ( $processor->next_tag( array( 'tag_name' => 'img' ) ) ) {
							$alt = $processor->get_attribute( 'alt' ) ?? '';
						}

						$found = false;
						foreach ( $media['image'] as $i => $image ) {
							if ( isset( $image['id'] ) && $image['id'] === $block['attrs']['id'] ) {
								$media['image'][ $i ]['alt'] = $alt;
								$found                       = true;
								break;
							}
						}

						if ( ! $found ) {
							$media['image'][] = array(
								'id'  => $block['attrs']['id'],
								'alt' => $alt,
							);
						}
					}
					break;
				case 'core/media-text':
					if ( ! empty( $block['attrs']['mediaId'] ) ) {
						$media_id = $block['attrs']['mediaId'];

						// Media & Text holds either an image or a video; the default is image.
						if ( 'video' === ( $block['attrs']['mediaType'] ?? 'image' ) ) {
							$video = array( 'id' => $media_id );

							// The poster is stored as an HTML attribute on the <video> tag, not in block attrs.
							$processor = new \WP_HTML_Tag_Processor( $block['innerHTML'] );
							if ( $processor->next_tag( array( 'tag_name' => 'video' ) ) ) {
								$poster = $processor->get_attribute( 'poster' );
								if ( ! empty( $poster ) ) {
									$video['icon'] = \esc_url_raw( $poster );
								}
							}

							$media['video'][] = $video;
						} else {
							$alt       = '';
							$processor = new \WP_HTML_Tag_Processor( $block['innerHTML'] );
							if ( $processor->next_tag( array( 'tag_name' => 'img' ) ) ) {
								$alt = $processor->get_attribute( 'alt' ) ?? '';
							}

							// Update alt in place if the image was already collected, so a
							// duplicate ID does not get dropped (and its alt lost) later.
							$found = false;
							foreach ( $media['image'] as $i => $image ) {
								if ( isset( $image['id'] ) && $image['id'] === $media_id ) {
									$media['image'][ $i ]['alt'] = $alt;
									$found                       = true;
									break;
								}
							}

							if ( ! $found ) {
								$media['image'][] = array(
									'id'  => $media_id,
									'alt' => $alt,
								);
							}
						}
					}
					break;
				case 'core/audio':
					if ( ! empty( $block['attrs']['id'] ) ) {
						$media['audio'][] = array( 'id' => $block['attrs']['id'] );
					}
					break;
				case 'core/video':
					if ( ! empty( $block['attrs']['id'] ) ) {
						$video = array( 'id' => $block['attrs']['id'] );

						// The poster is stored as an HTML attribute on the <video> tag, not in block attrs.
						$processor = new \WP_HTML_Tag_Processor( $block['innerHTML'] );
						if ( $processor->next_tag( array( 'tag_name' => 'video' ) ) ) {
							$poster = $processor->get_attribute( 'poster' );
							if ( ! empty( $poster ) ) {
								$video['icon'] = \esc_url_raw( $poster );
							}
						}

						$media['video'][] = $video;
					}
					break;
			}
		}

		return $media;
	}

	/**
	 * Filter media IDs by object type.
	 *
	 * @param array    $media The media array grouped by type.
	 * @param string   $type  The object type.
	 * @param \WP_Post $item  The post object.
	 *
	 * @return array The filtered media IDs.
	 */
	protected function filter_media_by_object_type( $media, $type, $item ) {
		/**
		 * Filter the object type for media attachments.
		 *
		 * @param string   $type      The object type.
		 * @param \WP_Post $item The post object.
		 *
		 * @return string The filtered object type.
		 */
		$type = \apply_filters( 'filter_media_by_object_type', \strtolower( $type ), $item );

		if ( ! empty( $media[ $type ] ) ) {
			return $media[ $type ];
		}

		return \array_filter( \array_merge( ...\array_values( $media ) ) );
	}

	/**
	 * Get the context of the post.
	 *
	 * @see https://www.w3.org/TR/activitystreams-vocabulary/#dfn-context
	 *
	 * @return string The context of the post.
	 */
	protected function get_context() {
		return get_rest_url_by_path( \sprintf( 'posts/%d/context', $this->item->ID ) );
	}

	/**
	 * Gets the template to use to generate the content of the activitypub item.
	 *
	 * @return string The Template.
	 */
	protected function get_post_content_template() {
		$content  = \get_option( 'activitypub_custom_post_content', ACTIVITYPUB_CUSTOM_POST_CONTENT );
		$template = $content ?: ACTIVITYPUB_CUSTOM_POST_CONTENT;

		$post_format_setting = \get_option( 'activitypub_object_type', ACTIVITYPUB_DEFAULT_OBJECT_TYPE );
		$type                = $this->get_type();

		if ( 'wordpress-post-format' === $post_format_setting ) {
			$template = '';

			/*
			 * If the post is a note, not a reply, and does not have mentions
			 * force the inclusion of the post title.
			 */
			if (
				'Note' === $type
				&& empty( $this->get_in_reply_to() )
				&& empty( $this->get_mentions() )
			) {
				$template .= '[ap_title type="html"]';
			}

			$template .= '[ap_content]';
		}

		/**
		 * Filters the template used to generate ActivityPub object content.
		 *
		 * This filter allows developers to modify the template that determines how post
		 * content is formatted in ActivityPub objects. The template can include special
		 * shortcodes like [ap_title] and [ap_content] that are processed during content
		 * generation.
		 *
		 * @since 7.6.0 Added the $type parameter.
		 *
		 * @param string   $template  The template string containing shortcodes.
		 * @param \WP_Post $item The WordPress post object being transformed.
		 * @param string   $type ActivityStreams 2.0 Object-Type for the post.
		 */
		return \apply_filters( 'activitypub_object_content_template', $template, $this->item, $type );
	}

	/**
	 * Get the replies Collection.
	 *
	 * @return array|null The replies collection on success or null on failure.
	 */
	public function get_replies() {
		return Replies::get_collection( $this->item );
	}

	/**
	 * Get the likes Collection.
	 *
	 * @return array The likes collection.
	 */
	public function get_likes() {
		return array(
			'id'         => get_rest_url_by_path( \sprintf( 'posts/%d/likes', $this->item->ID ) ),
			'type'       => 'Collection',
			'totalItems' => Interactions::count_by_type( $this->item->ID, 'like' ),
		);
	}

	/**
	 * Get the shares Collection.
	 *
	 * @return array The Shares collection.
	 */
	public function get_shares() {
		return array(
			'id'         => get_rest_url_by_path( \sprintf( 'posts/%d/shares', $this->item->ID ) ),
			'type'       => 'Collection',
			'totalItems' => Interactions::count_by_type( $this->item->ID, 'repost' ) + Interactions::count_by_type( $this->item->ID, 'quote' ),
		);
	}

	/**
	 * Get the preview of the post.
	 *
	 * @return array|null The preview of the post or null if the post is not an Article.
	 */
	public function get_preview() {
		if ( 'Article' !== $this->get_type() ) {
			return null;
		}

		return array(
			'type'    => 'Note',
			'content' => $this->get_summary(),
		);
	}

	/**
	 * Get the quote policy.
	 *
	 * @return array The quote policy.
	 */
	private function get_quote_policy() {
		$policy = \get_post_meta( $this->item->ID, 'activitypub_interaction_policy_quote', true );

		// Fall back to global default if not set.
		if ( ! $policy ) {
			$policy = \get_option( 'activitypub_default_quote_policy', ACTIVITYPUB_INTERACTION_POLICY_ANYONE );
		}

		switch ( $policy ) {
			case ACTIVITYPUB_INTERACTION_POLICY_FOLLOWERS:
				return array( 'automaticApproval' => get_rest_url_by_path( \sprintf( 'actors/%d/followers', $this->item->post_author ) ) );

			case ACTIVITYPUB_INTERACTION_POLICY_ME:
				return array( 'automaticApproval' => $this->get_self_interaction_policy() );

			default:
				return $this->get_public_interaction_policy();
		}
	}

	/**
	 * Get the public interaction policy.
	 *
	 * @return array The public interaction policy.
	 */
	private function get_public_interaction_policy() {
		return array(
			'automaticApproval' => 'https://www.w3.org/ns/activitystreams#Public',
			'always'            => 'https://www.w3.org/ns/activitystreams#Public',
		);
	}

	/**
	 * Get the actor ID(s) for the `me` audience for use in interaction policies.
	 *
	 * @return string|array The actor ID(s).
	 */
	private function get_self_interaction_policy() {
		switch ( \get_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE ) ) {
			case ACTIVITYPUB_BLOG_MODE:
				return ( new Blog() )->get_id();

			case ACTIVITYPUB_ACTOR_AND_BLOG_MODE:
				return array(
					$this->get_actor_object()->get_id(),
					( new Blog() )->get_id(),
				);

			default:
				return $this->get_actor_object()->get_id();
		}
	}
}
