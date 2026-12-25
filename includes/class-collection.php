<?php
/**
 * Collection file.
 *
 * @package Activitypub
 */

namespace Activitypub;

/**
 * Reads the items of an ActivityStreams collection on another server.
 *
 * A collection may be split across pages, so reading it means following `first` and `next`.
 * `Proxy::get()` fetches one document, this reads what a collection lists.
 *
 * @since unreleased
 */
class Collection {

	/**
	 * How many documents one read may traverse, including embedded pages.
	 *
	 * Nothing obliges a remote server to end a collection: a chain of pages that are all
	 * different goes on for as long as it is followed. A caller that reads several collections
	 * is expected to bound that as well.
	 *
	 * @var int
	 */
	const MAX_REQUESTS = 50;

	/**
	 * How many items one read may collect.
	 *
	 * Page size is the remote server's choice, so one response can list as many objects as it
	 * likes. Without this the whole list is built in memory before a caller ever sees it.
	 *
	 * @var int
	 */
	const MAX_ITEMS = 500;

	/**
	 * Read the items of a collection.
	 *
	 * @param string|array $collection The collection, or its URI.
	 * @param int          $limit      Optional. How many items to read at most, no further page is
	 *                                 requested once they are read. Never more than `MAX_ITEMS`.
	 * @param int          $pages      Optional. How many documents to read at most, the collection
	 *                                 and its pages, embedded ones too. Never more than `MAX_REQUESTS`.
	 *
	 * @return array The items, in the order the collection listed them.
	 */
	public static function read( $collection, $limit = self::MAX_ITEMS, $pages = self::MAX_REQUESTS ) {
		$limit = \min( (int) $limit, self::MAX_ITEMS );
		$pages = \min( (int) $pages, self::MAX_REQUESTS );
		if ( $limit < 1 ) {
			return array();
		}

		$items    = array();
		$seen     = array();
		$next     = $collection;
		$requests = 0;

		while ( $requests < $pages ) {
			/*
			 * A repeat means a cycle. The request cap alone would stop it, but only after paying
			 * for the whole budget, and it cannot tell a short loop from a long collection.
			 */
			$next_id = object_to_id( $next );
			if ( $next_id && isset( $seen[ $next_id ] ) ) {
				break;
			}

			$page = self::fetch( $next );
			++$requests;
			if ( ! $page ) {
				break;
			}

			// A fetched document can have a different id than the reference used to reach it.
			$id = $page['id'] ?? null;
			if ( \is_string( $id ) && isset( $seen[ $id ] ) ) {
				break;
			}
			if ( $next_id ) {
				$seen[ $next_id ] = true;
			}
			if ( \is_string( $id ) && $id ) {
				$seen[ $id ] = true;
			}

			$page_items = $page['orderedItems'] ?? $page['items'] ?? array();
			// JSON-LD may unwrap a single object or URI instead of returning a list.
			if ( \is_string( $page_items ) || ( \is_array( $page_items ) && ! \array_is_list( $page_items ) ) ) {
				$page_items = array( $page_items );
			} elseif ( ! \is_array( $page_items ) ) {
				$page_items = array();
			}

			foreach ( $page_items as $item ) {
				$items[] = $item;
				if ( \count( $items ) >= $limit ) {
					return $items;
				}
			}

			/*
			 * `next` continues a page. `first` is how a collection defers its items to pages, so
			 * it is only worth following when this document listed none of its own: a collection
			 * that carries both would otherwise hand back the same objects a second time.
			 */
			$next = $page['next'] ?? ( $page_items ? null : ( $page['first'] ?? null ) );
			if ( ! \is_string( $next ) && ! \is_array( $next ) ) {
				break;
			}
		}

		return $items;
	}

	/**
	 * Fetch one document of a collection.
	 *
	 * @param string|array $document The document, or its URI.
	 *
	 * @return array|null The document, or null when it could not be read.
	 */
	private static function fetch( $document ) {
		// Embedded collections are already available; object and Link references need a fetch.
		if ( \is_array( $document ) && is_collection( $document ) && \array_intersect_key(
			$document,
			array(
				'items'        => true,
				'orderedItems' => true,
				'first'        => true,
				'next'         => true,
			)
		) ) {
			return $document;
		}

		// A collection of the site itself is not requested: what it lists is already here.
		$uri = object_to_id( $document );
		if ( ! $uri || is_local_url( $uri ) ) {
			return null;
		}
		$document = Proxy::get( $uri );

		if ( ! \is_array( $document ) || ! is_collection( $document ) ) {
			return null;
		}

		return $document;
	}
}
