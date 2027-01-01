<?php
/**
 * Reference schemas shared by ActivityStreams documents.
 *
 * @package Activitypub
 */

namespace Activitypub\Schema;

/**
 * The wire representations accepted by object_to_id().
 *
 * @since unreleased
 */
final class Reference {
	const URI = array(
		'type'    => 'string',
		'format'  => 'uri',
		'pattern' => '^[Hh][Tt][Tt][Pp][Ss]?://[^/?#\s]+',
	);

	// An embedded object may name an ActivityStreams type alongside extension types.
	const OBJECT_TYPE = array(
		'type'     => array( 'string', 'array' ),
		'minItems' => 1,
		'items'    => array( 'type' => 'string' ),
	);

	const IDENTIFIED = array(
		'type'       => 'object',
		'required'   => array( 'id' ),
		'properties' => array(
			'id'   => self::URI,
			'type' => self::OBJECT_TYPE,
		),
	);

	const LINK = array(
		'type'       => 'object',
		'required'   => array( 'type', 'href' ),
		'properties' => array(
			'type' => array(
				'type' => 'string',
				'enum' => array( 'Link', 'Mention' ),
			),
			'href' => self::URI,
		),
	);

	// Link and Mention identify their target by href even when they also carry an id.
	const OBJECT_ID = array(
		'properties' => array(
			'id'   => self::URI,
			'type' => array( 'pattern' => '^(?!(?:Link|Mention)$)' ) + self::OBJECT_TYPE,
		),
	) + self::IDENTIFIED;

	const SINGLE = array( 'anyOf' => array( self::URI, self::LINK, self::OBJECT_ID ) );

	const MULTIPLE = array(
		'anyOf' => array(
			self::URI,
			self::LINK,
			self::OBJECT_ID,
			array(
				'type'     => 'array',
				'minItems' => 1,
				'items'    => self::SINGLE,
			),
		),
	);

	const RECIPIENT = array(
		'anyOf' => array(
			self::URI,
			array(
				'type' => 'string',
				'enum' => ACTIVITYPUB_PUBLIC_AUDIENCE_IDENTIFIERS,
			),
			self::LINK,
			self::OBJECT_ID,
		),
	);
}
