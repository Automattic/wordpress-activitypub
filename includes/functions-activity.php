<?php
/**
 * Activity functions.
 *
 * Functions for working with ActivityPub activities, objects, and actors.
 *
 * @package Activitypub
 */

namespace Activitypub;

use Activitypub\Activity\Activity;
use Activitypub\Activity\Actor;
use Activitypub\Activity\Base_Object;

/**
 * Returns the ActivityPub default JSON-context.
 *
 * @return array The activitypub context.
 *
 * @deprecated 7.6.0 Use the respective context function instead.
 */
function get_context() {
	\_deprecated_function( __FUNCTION__, '7.6.0', 'Use the respective context function instead.' );

	$context = Activity::JSON_LD_CONTEXT;

	/**
	 * Filters the ActivityPub JSON-LD context.
	 *
	 * This filter allows developers to modify or extend the JSON-LD context used
	 * in ActivityPub responses. The context defines the vocabulary and terms used
	 * in the ActivityPub JSON objects.
	 *
	 * @param array $context The default ActivityPub JSON-LD context array.
	 */
	return \apply_filters( 'activitypub_json_context', $context );
}

/**
 * Extract recipient URLs from Activity object.
 *
 * @param array $data The Activity object as array.
 *
 * @return array The list of user URLs.
 */
function extract_recipients_from_activity( $data ) {
	$recipient_items = array();

	foreach ( array( 'to', 'bto', 'cc', 'bcc', 'audience' ) as $i ) {
		$recipient_items = \array_merge( $recipient_items, extract_recipients_from_activity_property( $i, $data ) );
	}

	// An Accept/Reject that wraps a Follow is addressed only through the embedded Follow's actor.
	if (
		\in_array( $data['type'], array( 'Accept', 'Reject' ), true ) &&
		! empty( $data['object'] ) &&
		\is_array( $data['object'] ) &&
		! empty( $data['object']['actor'] )
	) {
		$recipient_items[] = object_to_id( $data['object']['actor'] );
	}

	return \array_unique( \array_filter( $recipient_items ) );
}

/**
 * Extract recipient URLs from a specific property of an Activity object.
 *
 * Checks the activity level first, then falls back to the object property,
 * and finally checks the instrument property (used by QuoteRequest activities).
 *
 * @param string $property The property to extract recipients from (e.g., 'to', 'cc').
 * @param array  $data     The Activity object as array.
 *
 * @return array The list of user URLs.
 */
function extract_recipients_from_activity_property( $property, $data ) {
	$recipients = array();

	if ( ! empty( $data[ $property ] ) ) {
		$recipients = $data[ $property ];
	} elseif ( ! empty( $data['object'][ $property ] ) ) {
		$recipients = $data['object'][ $property ];
	} elseif ( ! empty( $data['instrument'][ $property ] ) ) {
		// QuoteRequest activities have addressing in the instrument (the quoting Note).
		$recipients = $data['instrument'][ $property ];
	}

	$recipients = \array_map( '\Activitypub\object_to_uri', (array) $recipients );

	return \array_unique( \array_filter( $recipients ) );
}

/**
 * Determine the visibility of the activity based on its recipients.
 *
 * @param array $activity The activity data.
 *
 * @return string One of ACTIVITYPUB_CONTENT_VISIBILITY_PUBLIC,
 *                ACTIVITYPUB_CONTENT_VISIBILITY_QUIET_PUBLIC, or
 *                ACTIVITYPUB_CONTENT_VISIBILITY_PRIVATE.
 */
function get_activity_visibility( $activity ) {
	// Set default visibility for specific activity types.
	if ( ! empty( $activity['type'] ) && \in_array( $activity['type'], array( 'Accept', 'Delete', 'Follow', 'Reject', 'Undo' ), true ) ) {
		return ACTIVITYPUB_CONTENT_VISIBILITY_PRIVATE;
	}

	// Check 'to' field for public visibility.
	$to = extract_recipients_from_activity_property( 'to', $activity );
	if ( ! empty( \array_intersect( $to, ACTIVITYPUB_PUBLIC_AUDIENCE_IDENTIFIERS ) ) ) {
		return ACTIVITYPUB_CONTENT_VISIBILITY_PUBLIC;
	}

	// Check 'cc' field for quiet public visibility.
	$cc = extract_recipients_from_activity_property( 'cc', $activity );
	if ( ! empty( \array_intersect( $cc, ACTIVITYPUB_PUBLIC_AUDIENCE_IDENTIFIERS ) ) ) {
		return ACTIVITYPUB_CONTENT_VISIBILITY_QUIET_PUBLIC;
	}

	return ACTIVITYPUB_CONTENT_VISIBILITY_PRIVATE;
}

/**
 * Check if passed Activity is Public.
 *
 * @see https://github.com/w3c/activitypub/issues/404#issuecomment-2926310561
 * @see https://www.w3.org/TR/activitypub/#delivery (Section 7.1, "Silent and private activities")
 *
 * @param Base_Object|array $data The Activity object as Base_Object or array.
 *
 * @return boolean True if public, false if not.
 */
function is_activity_public( $data ) {
	if ( $data instanceof Base_Object ) {
		$data = $data->to_array();
	}

	$recipients = extract_recipients_from_activity( $data );

	if ( empty( $recipients ) ) {
		return false;
	}

	return ! empty( \array_intersect( $recipients, ACTIVITYPUB_PUBLIC_AUDIENCE_IDENTIFIERS ) );
}

/**
 * Check if passed Activity is a reply.
 *
 * @param array $data The Activity object as array.
 *
 * @return boolean True if a reply, false if not.
 */
function is_activity_reply( $data ) {
	return ! empty( $data['object']['inReplyTo'] );
}

/**
 * Check if passed Activity is a quote.
 *
 * Checks for quote properties: quote, quoteUrl, quoteUri, or _misskey_quote.
 *
 * @param array $data The Activity object as array.
 *
 * @return boolean True if a quote, false if not.
 */
function is_quote_activity( $data ) {
	return ! empty( $data['object']['quote'] ) ||
		! empty( $data['object']['quoteUrl'] ) ||
		! empty( $data['object']['quoteUri'] ) ||
		! empty( $data['object']['_misskey_quote'] );
}

/**
 * Get the URL a quote activity quotes.
 *
 * Checks the quote properties in priority order: quote, quoteUrl, quoteUri, _misskey_quote.
 *
 * @since 9.4.0
 *
 * @param array $activity The activity array.
 *
 * @return string|false The quote URL or false if not found.
 */
function get_quote_url( $activity ) {
	foreach ( array( 'quote', 'quoteUrl', 'quoteUri', '_misskey_quote' ) as $key ) {
		if ( ! empty( $activity['object'][ $key ] ) ) {
			return object_to_id( $activity['object'][ $key ] );
		}
	}

	return false;
}

/**
 * Get the URI of an ActivityPub object.
 *
 * @param mixed $data The ActivityPub object.
 *
 * @return string|null The URI of the ActivityPub object.
 */
function object_to_uri( $data ) {
	// Check whether it is already simple.
	if ( \is_string( $data ) ) {
		return $data;
	}

	if ( \is_object( $data ) ) {
		if ( ! \is_callable( array( $data, 'to_array' ) ) ) {
			return null;
		}
		$data = $data->to_array();
	}
	if ( ! \is_array( $data ) || empty( $data ) ) {
		return null;
	}

	/*
	 * Check if it is a list, then take first item.
	 * This plugin does not support collections.
	 */
	if ( \array_is_list( $data ) ) {
		return object_to_uri( $data[0] );
	}

	$type = 'Object';
	if ( isset( $data['type'] ) ) {
		$type = $data['type'];
	}

	// Return part of Object that makes most sense.
	switch ( $type ) {
		case 'Audio':    // See https://www.w3.org/TR/activitystreams-vocabulary/#dfn-audio.
		case 'Document': // See https://www.w3.org/TR/activitystreams-vocabulary/#dfn-document.
		case 'Image':    // See https://www.w3.org/TR/activitystreams-vocabulary/#dfn-image.
		case 'Video':    // See https://www.w3.org/TR/activitystreams-vocabulary/#dfn-video.
			$data = object_to_uri( $data['url'] ?? null );
			break;

		case 'Link':     // See https://www.w3.org/TR/activitystreams-vocabulary/#dfn-link.
		case 'Mention':  // See https://www.w3.org/TR/activitystreams-vocabulary/#dfn-mention.
			$data = $data['href'] ?? null;
			break;

		case 'FeaturedItem': // See https://github.com/mastodon/featured_collections/pull/1.
			$data = object_to_uri( $data['featuredObject'] ?? null );
			break;

		default:
			if ( isset( $data['id'] ) ) {
				$data = $data['id'];
			} elseif ( isset( $data['url'] ) ) {
				$data = object_to_uri( $data['url'] );
			} elseif ( isset( $data['href'] ) ) {
				$data = $data['href'];
			} else {
				$data = null;
			}
			break;
	}

	return \is_string( $data ) ? $data : null;
}

/**
 * Get the ID of an ActivityPub object.
 *
 * Unlike object_to_uri(), which returns the file of a media object or falls back to `url`,
 * this returns only the `id`, so an object is stored, looked up and compared by its identity.
 * A string is already an ID, and a Link or Mention refers to an object by its `href`.
 *
 * @since 9.5.0
 *
 * @param mixed $data The ActivityPub object, an array of it, or its ID.
 *
 * @return string|null The ID of the ActivityPub object.
 */
function object_to_id( $data ) {
	if ( \is_object( $data ) && \is_callable( array( $data, 'to_array' ) ) ) {
		$data = $data->to_array();
	}

	// This plugin does not support collections, so a list stands for its first item.
	if ( \is_array( $data ) && $data && \array_is_list( $data ) ) {
		return object_to_id( $data[0] );
	}

	if ( ! \is_array( $data ) || \in_array( $data['type'] ?? '', array( 'Link', 'Mention' ), true ) ) {
		return object_to_uri( $data );
	}

	return \is_string( $data['id'] ?? null ) ? $data['id'] : null;
}

/**
 * Get a text value.
 *
 * Other servers decide the types in their documents, so only a string is read as text.
 *
 * @since 9.6.0
 *
 * @param mixed $value The value, as other servers send it.
 *
 * @return string The value, or an empty string when it is not a string.
 */
function string_or_empty( $value ) {
	return \is_string( $value ) ? $value : '';
}

/**
 * Get the Unix timestamp of a date.
 *
 * Other servers decide the types in their documents, so only a string is read as a date.
 *
 * @since 9.6.0
 *
 * @param mixed $date The date, as other servers send it.
 *
 * @return int|false The timestamp, or false when the date is not a string, cannot be read or is not after 1970.
 */
function date_to_timestamp( $date ) {
	$timestamp = \is_string( $date ) ? \strtotime( $date ) : false;

	// A date before 1970 is no post date, and one before year 0 is not a date WordPress accepts.
	return 0 < $timestamp ? $timestamp : false;
}

/**
 * Get the hash of an ID, to look the ID up by.
 *
 * A lookup by the ID itself is not exact: the database collation also matches IDs that
 * differ in case or accents. A lookup by its hash is exact and can use an index. The ID is
 * hashed as it is stored, sanitized by `esc_url_raw()`, and not normalized like the Tombstone key.
 *
 * @since 9.4.4
 *
 * @param string $id The ID.
 *
 * @return string The hash, or an empty string if the ID is not a valid URL.
 */
function get_id_hash( $id ) {
	$id = \esc_url_raw( (string) $id );

	return '' === $id ? '' : \hash( 'sha256', $id );
}

/**
 * Get every spelling an ID can be stored in.
 *
 * On insert, core's `pre_post_guid` filters store `&` as `&amp;` in a `guid`. An update keeps that
 * spelling, see {@see Post_Types::keep_guid()}. Rows updated before that were rewritten by core:
 * every `wp_update_post()` wrote the stored `guid` back in its `esc_url()` form (`&#038;`, `&#039;`).
 * In wp-admin, core also ran `wp_kses_data()` on that form, which since WordPress 7.2 parses with
 * the HTML API and wrote `&#38;` and `&#39;` instead. Meta values and rows written directly keep
 * the raw ID. So a lookup by a stored ID matches all four. They are the same for an ID without `&` or `'`.
 *
 * @since 9.4.4
 * @since 9.6.0 Adds the form an update in wp-admin writes since WordPress 7.2.
 *
 * @param string $id The ID.
 *
 * @return string[] The insert form, the update form, the raw ID and the form of an update in wp-admin.
 */
function get_stored_id_forms( $id ) {
	$id      = (string) $id;
	$updated = \esc_url( $id );

	return array(
		// prepare() handles the SQL escaping.
		\wp_unslash( \sanitize_post_field( 'guid', \esc_url_raw( $id ), 0, 'db' ) ),
		$updated,
		$id,
		// Spelled out rather than run through wp_kses_data(): rows written in wp-admin on
		// WordPress 7.2 keep this spelling even if the site switches back to the legacy parser.
		\strtr(
			$updated,
			array(
				'&#038;' => '&#38;',
				'&#039;' => '&#39;',
			)
		),
	);
}

/**
 * Undo the escaping core applies to a post `guid`, to get the ID back.
 *
 * Reverses only the escapes core adds to a `guid` (`&#038;` and `&#039;` on update, `&#38;` and
 * `&#39;` on an update in wp-admin since WordPress 7.2, `&amp;` on insert). Decoding the full entity
 * set would also rewrite a `&lt;` or `&quot;` that an ID contains as literal text, which escaping
 * never put there.
 *
 * @since 9.4.4
 * @since 9.6.0 Reverses the escapes of an update in wp-admin since WordPress 7.2.
 *
 * @param string $guid The stored `guid`.
 *
 * @return string The ID.
 */
function unescape_guid( $guid ) {
	// One pass, so a decoded `&` never starts another escape.
	return \strtr(
		(string) $guid,
		array(
			'&#038;' => '&',
			'&#38;'  => '&',
			'&amp;'  => '&',
			'&#039;' => "'",
			'&#39;'  => "'",
		)
	);
}

/**
 * Check whether two references point at the same actor.
 *
 * Both values are resolved to their ID via object_to_id() before
 * comparison. Empty references never match, so a missing actor can never be
 * mistaken for a match.
 *
 * @param array|object|string $a The first actor reference.
 * @param array|object|string $b The second actor reference.
 *
 * @return bool True when both resolve to the same non-empty URI.
 */
function is_same_actor( $a, $b ) {
	$a = object_to_id( $a );
	$b = object_to_id( $b );

	return ! empty( $a ) && ! empty( $b ) && $a === $b;
}

/**
 * Check whether two references live on the same host.
 *
 * Both values are resolved to their ID via object_to_id(), then
 * their hosts are compared case-insensitively. Empty references, or references
 * without a host, never match.
 *
 * @param array|object|string $a The first reference.
 * @param array|object|string $b The second reference.
 *
 * @return bool True when both resolve to a URI on the same host.
 */
function is_same_host( $a, $b ) {
	$host_a = \wp_parse_url( (string) object_to_id( $a ), PHP_URL_HOST );
	$host_b = \wp_parse_url( (string) object_to_id( $b ), PHP_URL_HOST );

	return ! empty( $host_a ) && ! empty( $host_b ) && \strtolower( $host_a ) === \strtolower( $host_b );
}

/**
 * Whether an object is served under its own canonical id.
 *
 * An object is only trustworthy to cache when its own `id` is the URL it was
 * actually served from: otherwise one host could serve a document — and its
 * public key — under another host's id. Reads the raw `id` attribute only
 * (never the `url`/`href` fallback that object_to_uri() applies), because the
 * cache is keyed on `id`, so "is this canonical?" must ask the same field the
 * write uses. The comparison ignores the URL fragment and a trailing slash;
 * everything else (scheme, host, port, path, query) must match exactly.
 * Host-level equality is deliberately NOT enough — any different id on the same
 * host is still a distinct cache entry that a document served elsewhere must not write.
 *
 * @param array|string $item The fetched object, or its id.
 * @param string       $url  The URL the object was served from.
 *
 * @return bool True when the object's id is the canonical URL it was served from.
 */
function id_matches_url( $item, $url ) {
	if ( \is_array( $item ) ) {
		$id = isset( $item['id'] ) && \is_string( $item['id'] ) ? $item['id'] : '';
	} elseif ( \is_string( $item ) ) {
		$id = $item;
	} else {
		$id = '';
	}

	$id  = \strip_fragment_from_url( $id );
	$url = \strip_fragment_from_url( (string) $url );

	if ( '' === $id || '' === $url ) {
		return false;
	}

	return \untrailingslashit( $id ) === \untrailingslashit( $url );
}

/**
 * Normalize an actor URI so two spellings of the same identity compare equal.
 *
 * Folds only what RFC 3986 calls case-insensitive, the scheme and host, plus a default port
 * and a trailing slash, and drops the fragment. Path and query keep their case, and `http`
 * stays distinct from `https`. Userinfo is dropped, so a few technically distinct URIs compare
 * equal, which errs towards matching a block rather than missing one.
 *
 * Deliberately not used by `id_matches_url()`, which guards a cache write keyed on the exact
 * id: folding there would confirm a document under one spelling and store it under another.
 * A mismatch there is not a rejection, {@see \Activitypub\Proxy::get()} re-fetches
 * the declared id and requires that to self-confirm, so the strictness costs one request rather
 * than refusing a document that spells its own host differently.
 *
 * @since 9.3.0
 *
 * @param string $uri The actor URI.
 *
 * @return string The normalized URI, or an empty string when there is nothing to compare.
 */
function normalize_actor_uri( $uri ) {
	$uri = \is_string( $uri ) ? \trim( $uri ) : '';

	if ( '' === $uri ) {
		return '';
	}

	/*
	 * Cut at the first `#`, which is the only place a fragment can start, rather than through
	 * `strip_fragment_from_url()`, which rebuilds from parsed parts and so leaves a hostless
	 * identifier alone. Without this a fragment on a handle survives normalization and
	 * `acct:user@example.com#x` slips past a block on `acct:user@example.com`. The host branch
	 * never re-appends one either way.
	 */
	$fragment = \strpos( $uri, '#' );

	if ( false !== $fragment ) {
		$uri = \substr( $uri, 0, $fragment );
	}

	$parts = \wp_parse_url( $uri );

	/*
	 * A handle has no parsable host, so its own host half is folded on its own. Anything else
	 * without one is malformed and is compared as it came in.
	 */
	if ( empty( $parts['host'] ) ) {
		// `acct:` and a leading `@` are spellings of the same handle, so they are dropped before
		// comparing. The local part keeps its case; only the host half is folded.
		$handle = \preg_replace( '/^acct:/i', '', $uri );
		$handle = \ltrim( $handle, '@' );

		if ( \preg_match( '/^(.*@)([^@]+)$/', $handle, $parsed ) ) {
			return $parsed[1] . fold_host( $parsed[2] );
		}

		return \untrailingslashit( $uri );
	}

	static $default = array(
		'http'  => 80,
		'https' => 443,
	);

	$scheme = \strtolower( $parts['scheme'] ?? '' );

	// A port that is the scheme's default is the same address written two ways.
	$is_default = isset( $parts['port'] ) && \array_key_exists( $scheme, $default ) && $default[ $scheme ] === (int) $parts['port'];
	$port       = isset( $parts['port'] ) && ! $is_default ? ':' . (int) $parts['port'] : '';

	// The trailing slash is folded on the path rather than the whole URI so a query cannot hide it.
	// A scheme-relative reference keeps its `//`; emitting `://` would match nothing.
	$authority  = ( '' === $scheme ? '//' : $scheme . '://' ) . fold_host( $parts['host'] );
	$normalized = $authority . $port . \untrailingslashit( $parts['path'] ?? '' );

	return isset( $parts['query'] ) ? $normalized . '?' . $parts['query'] : $normalized;
}

/**
 * Check if an `$data` is an Activity.
 *
 * @see https://www.w3.org/ns/activitystreams#activities
 *
 * @param array|object|string $data The data to check.
 *
 * @return boolean True if the `$data` is an Activity, false otherwise.
 */
function is_activity( $data ) {
	/**
	 * Filters the activity types.
	 *
	 * @param array $types The activity types.
	 */
	$types = \apply_filters( 'activitypub_activity_types', Activity::TYPES );

	return _is_type_of( $data, $types );
}

/**
 * Get the activity types that are reactions to a post or a comment.
 *
 * A reaction that names no recipient is given to the owner of the content it targets, see
 * `Rest\Inbox_Controller::get_local_recipients()`.
 *
 * @since unreleased
 *
 * @return string[] The activity types.
 */
function get_reaction_activity_types() {
	/**
	 * Filters the activity types that are reactions to a post or a comment.
	 *
	 * Only add a type that nothing is sent back for. A type that is answered, like a request,
	 * has to name who it asks. The list is separate from the comment types: a reaction that is
	 * registered with `register_comment_type()` is not in it until its activity type is added here.
	 *
	 * @since unreleased
	 *
	 * @param string[] $types The activity types.
	 */
	return (array) \apply_filters( 'activitypub_reaction_activity_types', array( 'Like', 'Dislike', 'Announce' ) );
}

/**
 * Check if an `$data` is an Activity Object.
 *
 * @see https://www.w3.org/TR/activitystreams-vocabulary/#object-types
 *
 * @param array|object|string $data The data to check.
 *
 * @return boolean True if the `$data` is an Activity Object, false otherwise.
 */
function is_activity_object( $data ) {
	/**
	 * Filters the activity object types.
	 *
	 * @param array $types The activity object types.
	 */
	$types = \apply_filters( 'activitypub_activity_object_types', Base_Object::TYPES );

	return _is_type_of( $data, $types );
}

/**
 * Check if an `$data` is an Actor.
 *
 * @see https://www.w3.org/ns/activitystreams#actor
 *
 * @param array|object|string $data The data to check.
 *
 * @return boolean True if the `$data` is an Actor, false otherwise.
 */
function is_actor( $data ) {
	/**
	 * Filters the actor types.
	 *
	 * @param array $types The actor types.
	 */
	$types = \apply_filters( 'activitypub_actor_types', Actor::TYPES );

	return _is_type_of( $data, $types );
}

/**
 * Check whether an actor's preferredUsername can be used as the local part of a handle.
 *
 * @since 9.5.0
 *
 * @param mixed $username The actor's preferredUsername.
 * @return bool Whether the entire value matches the username pattern.
 */
function is_valid_preferred_username( $username ) {
	// Percent escapes belong to acct: URIs. An actor supplies its username as plain text.
	return \is_string( $username ) && ! \str_contains( $username, '%' ) && \preg_match( '/\A' . ACTIVITYPUB_USERNAME_LOCAL_PART_REGEXP . '\z/u', $username );
}

/**
 * Check if an `$data` is a Collection.
 *
 * @see https://www.w3.org/ns/activitystreams#collections
 *
 * @param array|object|string $data The data to check.
 *
 * @return boolean True if the `$data` is a Collection, false otherwise.
 */
function is_collection( $data ) {
	/**
	 * Filters the collection types.
	 *
	 * @param array $types The collection types.
	 */
	$types = \apply_filters( 'activitypub_collection_types', array( 'Collection', 'OrderedCollection', 'CollectionPage', 'OrderedCollectionPage' ) );

	return _is_type_of( $data, $types );
}

/**
 * Private helper to check if $data is of a given type set.
 *
 * @param array|object|string $data  The data to check.
 * @param array               $types The types to check against.
 *
 * @return boolean True if $data is of one of the types, false otherwise.
 */
function _is_type_of( $data, $types ) {
	if ( \is_string( $data ) ) {
		return \in_array( $data, $types, true );
	}

	if ( \is_array( $data ) && isset( $data['type'] ) ) {
		return \in_array( $data['type'], $types, true );
	}

	if ( $data instanceof Base_Object ) {
		return \in_array( $data->get_type(), $types, true );
	}

	return false;
}
