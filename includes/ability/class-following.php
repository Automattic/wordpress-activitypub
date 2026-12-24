<?php
/**
 * Following abilities.
 *
 * @package Activitypub
 * @since unreleased
 */

namespace Activitypub\Ability;

use Activitypub\Collection\Following as Following_Collection;
use Activitypub\Collection\Remote_Actors;
use Activitypub\Throttle;

use function Activitypub\follow;
use function Activitypub\object_to_uri;
use function Activitypub\unfollow;

/**
 * Following ability class.
 *
 * The accounts a local actor follows: list them, follow one, unfollow one.
 *
 * @since unreleased
 */
class Following extends Base {

	/**
	 * How many accounts a caller follows per minute, unless the `activitypub_rate_limit` filter says otherwise.
	 *
	 * @since unreleased
	 *
	 * @var int
	 */
	const FOLLOWS_PER_MINUTE = 30;

	/**
	 * The abilities of this class.
	 *
	 * @since unreleased
	 *
	 * @return array The arguments for `wp_register_ability()`, keyed by the name of the ability.
	 */
	protected static function get_abilities() {
		return array(
			'activitypub/get-following' => array(
				'label'            => \__( 'Get Following', 'activitypub' ),
				'description'      => \__( 'Lists the Fediverse accounts that this site or the current author follows, and how many there are. Includes follows the other server has not accepted yet.', 'activitypub' ),
				'category'         => 'activitypub-social',
				'execute_callback' => static function ( $input = array() ) {
					return self::get_following( (array) $input );
				},
				'input_schema'     => array(
					'type'                 => 'object',
					'properties'           => array(
						'user_id'  => self::user_id_schema(),
						'page'     => array(
							'type'        => 'integer',
							'description' => \__( 'The page of the list. Starts at 1.', 'activitypub' ),
							'minimum'     => 1,
						),
						'per_page' => array(
							'type'        => 'integer',
							'description' => \__( 'How many accounts a page holds. 20 when left out.', 'activitypub' ),
							'minimum'     => 1,
							'maximum'     => 100,
						),
					),
					'default'              => array(),
					'additionalProperties' => false,
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'following' => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'id'                => array(
										'type'        => 'string',
										'format'      => 'uri',
										'description' => \__( 'The address of the account. Use it to unfollow.', 'activitypub' ),
									),
									'type'              => array(
										'type' => 'string',
									),
									'name'              => array(
										'type' => 'string',
									),
									'preferredUsername' => array(
										'type' => 'string',
									),
									'followers'         => array(
										'type'   => 'string',
										'format' => 'uri',
									),
									'following'         => array(
										'type'   => 'string',
										'format' => 'uri',
									),
									'icon'              => array(
										'type'        => 'string',
										'format'      => 'uri',
										'description' => \__( 'The address of the profile picture.', 'activitypub' ),
									),
									'status'            => array(
										'type'        => 'string',
										'enum'        => array( Following_Collection::ACCEPTED, Following_Collection::PENDING ),
										'description' => \__( '`pending` until the other server accepts the follow.', 'activitypub' ),
									),
								),
							),
						),
						'total'     => array(
							'type'        => 'integer',
							'description' => \__( 'How many accounts are followed in total, over all pages, pending ones included.', 'activitypub' ),
						),
					),
				),
				'meta'             => array(
					'annotations' => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			),
			'activitypub/follow'        => array(
				'label'            => \__( 'Follow', 'activitypub' ),
				'description'      => \__( 'Follows a Fediverse account as this site or the current author. The follow stays pending until the other server accepts it. Only works when the Following feature is turned on. The number of follows per minute is limited.', 'activitypub' ),
				'category'         => 'activitypub-social',
				'execute_callback' => static function ( $input = array() ) {
					return self::follow( (array) $input );
				},
				'input_schema'     => self::remote_actor_input_schema( \__( 'The account to follow: its address, or its handle like `user@example.com`.', 'activitypub' ) ),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'outbox_item_id' => array(
							'type' => 'integer',
						),
						'status'         => array(
							'type'        => 'string',
							'enum'        => array( Following_Collection::ACCEPTED, Following_Collection::PENDING ),
							'description' => \__( '`pending` until the other server accepts the follow, `accepted` when the account was already followed.', 'activitypub' ),
						),
						'actor'          => array(
							'type'        => 'object',
							'description' => \__( 'The account that is followed now. Use it to tell the person who it is.', 'activitypub' ),
							'properties'  => array(
								'id'   => array(
									'type'   => 'string',
									'format' => 'uri',
								),
								'name' => array(
									'type' => 'string',
								),
							),
						),
					),
				),
				'meta'             => array(
					'annotations' => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
				),
			),
			'activitypub/unfollow'      => array(
				'label'            => \__( 'Unfollow', 'activitypub' ),
				'description'      => \__( 'Stops following a Fediverse account as this site or the current author. Fails when the account is not followed. Only works when the Following feature is turned on.', 'activitypub' ),
				'category'         => 'activitypub-social',
				'execute_callback' => static function ( $input = array() ) {
					return self::unfollow( (array) $input );
				},
				'input_schema'     => self::remote_actor_input_schema( \__( 'The account to unfollow: its address, or its handle like `user@example.com`.', 'activitypub' ) ),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'success' => array(
							'type' => 'boolean',
						),
					),
				),
				'meta'             => array(
					'annotations' => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
				),
			),
		);
	}

	/**
	 * The input schema of an ability that acts on one remote account.
	 *
	 * @since unreleased
	 *
	 * @param string $description What the account is used for.
	 *
	 * @return array The JSON schema.
	 */
	private static function remote_actor_input_schema( $description ) {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'actor'   => array(
					'type'        => 'string',
					'description' => $description,
				),
				'user_id' => self::user_id_schema(),
			),
			'required'             => array( 'actor' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * The properties of a remote account that an ability hands out.
	 *
	 * Another server wrote the document of the account and decides the types in it, and the
	 * output of an ability is refused as a whole when one value does not fit its schema. So
	 * only texts and addresses get through, and the name is the cleaned one the site stores.
	 *
	 * @since unreleased
	 *
	 * @param \WP_Post $post The post of the remote account.
	 *
	 * @return array The properties, or an empty array if the account can not be read.
	 */
	private static function get_account( $post ) {
		$actor = Remote_Actors::get_actor( $post );
		if ( \is_wp_error( $actor ) ) {
			return array();
		}

		$texts = array(
			'id'                => $actor->get_id(),
			'type'              => $actor->get_type(),
			'name'              => \mb_substr( $post->post_title, 0, 100 ),
			'preferredUsername' => $actor->get_preferred_username(),
		);

		$addresses = array(
			'followers' => $actor->get_followers(),
			'following' => $actor->get_following(),
			'icon'      => object_to_uri( $actor->get_icon() ),
		);

		$account = array();
		foreach ( $texts as $key => $value ) {
			if ( \is_string( $value ) && '' !== $value ) {
				$account[ $key ] = $value;
			}
		}

		foreach ( $addresses as $key => $value ) {
			if ( ! \is_string( $value ) ) {
				continue;
			}

			// The scheme is compared in lower case, so `HTTPS://` is an address too.
			$scheme = \strtolower( (string) \wp_parse_url( $value, PHP_URL_SCHEME ) );
			if ( \in_array( $scheme, array( 'http', 'https' ), true ) ) {
				$account[ $key ] = \sanitize_url( $value, array( 'http', 'https' ) );
			}
		}

		return $account;
	}

	/**
	 * Decide who follows or unfollows.
	 *
	 * @since unreleased
	 *
	 * @param array $input The input of the ability.
	 *
	 * @return int|\WP_Error The user ID of the local actor, or an error.
	 */
	private static function get_follower_id( $input ) {
		if ( '1' !== \get_option( 'activitypub_following_ui', '0' ) ) {
			return new \WP_Error(
				'activitypub_following_disabled',
				\__( 'Following feature is disabled.', 'activitypub' ),
				array( 'status' => 403 )
			);
		}

		return self::get_actor_id( $input );
	}

	/**
	 * List the accounts a local actor follows.
	 *
	 * @since unreleased
	 *
	 * @param array $input The input of the ability.
	 *
	 * @return array|\WP_Error The accounts and their total number, or an error.
	 */
	private static function get_following( $input ) {
		$user_id = self::get_actor_id( $input );
		if ( \is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$per_page = isset( $input['per_page'] ) ? \min( \absint( $input['per_page'] ), 100 ) : 20;
		$page     = isset( $input['page'] ) ? \max( 1, \absint( $input['page'] ) ) : 1;

		$data = Following_Collection::query_all( $user_id, $per_page, $page );

		$following = array();
		foreach ( $data['following'] as $post ) {
			$account = self::get_account( $post );
			if ( ! $account ) {
				continue;
			}

			$account['status'] = Following_Collection::check_status( $user_id, $post->ID );
			$following[]       = $account;
		}

		return array(
			'following' => $following,
			'total'     => $data['total'],
		);
	}

	/**
	 * Follow a remote account.
	 *
	 * @since unreleased
	 *
	 * @param array $input The input of the ability.
	 *
	 * @return array|\WP_Error The outbox item of the Follow, or an error.
	 */
	private static function follow( $input ) {
		$user_id = self::get_follower_id( $input );
		if ( \is_wp_error( $user_id ) ) {
			return $user_id;
		}

		// Counted per caller and before the lookup, so the limit also holds for the requests to other servers.
		$allowance = Throttle::count( 'follow', \sprintf( 'user-%d', \get_current_user_id() ), self::FOLLOWS_PER_MINUTE );
		if ( ! $allowance['allowed'] ) {
			$retry_after = \max( 1, $allowance['reset'] - \time() );

			return new \WP_Error(
				'activitypub_rate_limited',
				\sprintf(
					/* translators: %d: Number of seconds */
					\_n( 'Too many follows. Try again in %d second.', 'Too many follows. Try again in %d seconds.', $retry_after, 'activitypub' ),
					$retry_after
				),
				array(
					'status'      => 429,
					'retry_after' => $retry_after,
				)
			);
		}

		// Takes an address or a handle only, never the ID of a stored account.
		$post = Remote_Actors::fetch_by_various( \sanitize_text_field( $input['actor'] ?? '' ) );
		if ( \is_wp_error( $post ) ) {
			return $post;
		}

		$result = follow( $post->ID, $user_id );
		if ( \is_wp_error( $result ) ) {
			return $result;
		}

		$output = array(
			'outbox_item_id' => $result,
			'status'         => Following_Collection::check_status( $user_id, $post->ID ),
		);

		$account = self::get_account( $post );
		if ( $account ) {
			$output['actor'] = \array_intersect_key( $account, \array_flip( array( 'id', 'name' ) ) );
		}

		return $output;
	}

	/**
	 * Unfollow a remote account.
	 *
	 * @since unreleased
	 *
	 * @param array $input The input of the ability.
	 *
	 * @return array|\WP_Error Whether it worked, or an error.
	 */
	private static function unfollow( $input ) {
		$user_id = self::get_follower_id( $input );
		if ( \is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$actor = \sanitize_text_field( $input['actor'] ?? '' );

		/*
		 * An address is only looked up among the accounts the site knows: an unknown account is
		 * not followed. A handle is resolved, because not every stored account has its handle.
		 */
		if ( \filter_var( $actor, FILTER_VALIDATE_URL ) ) {
			$post = Remote_Actors::get_by_uri( $actor );
		} else {
			$post = Remote_Actors::fetch_by_various( $actor );
			if ( \is_wp_error( $post ) ) {
				return $post;
			}
		}

		if ( \is_wp_error( $post ) || ! Following_Collection::check_status( $user_id, $post->ID ) ) {
			return new \WP_Error(
				'activitypub_not_following',
				\__( 'This account is not followed.', 'activitypub' ),
				array( 'status' => 404 )
			);
		}

		$result = unfollow( $post->ID, $user_id );
		if ( \is_wp_error( $result ) ) {
			return $result;
		}

		return array(
			'success' => true,
		);
	}
}
