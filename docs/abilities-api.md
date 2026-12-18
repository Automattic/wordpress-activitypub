# ActivityPub Abilities API

The ActivityPub plugin registers some of its features with the [WordPress Abilities API](https://make.wordpress.org/core/) (WordPress 6.9+). An ability is a named operation with a description, a schema for its input and output, and a permission check. Agents, other plugins and the REST API can find and run it by name.

## Contents

- [Quick start](#quick-start)
- [Who an ability acts as](#who-an-ability-acts-as)
- [Ability reference](#ability-reference)
- [REST API access](#rest-api-access)
- [Architecture](#architecture)
- [Adding an ability](#adding-an-ability)
- [Planned](#planned)

## Quick start

The API only exists on WordPress 6.9+ and while the plugin is active, so check before calling:

```php
if ( function_exists( 'wp_get_ability' ) && wp_get_ability( 'activitypub/follow' ) ) {
	// The ability is registered and can be run.
}
```

Run an ability with `execute()`. It validates the input, checks the permission and returns the result or a `WP_Error`:

```php
$result = wp_get_ability( 'activitypub/follow' )->execute(
	array( 'actor' => 'organizer@events.example.com' )
);

if ( ! is_wp_error( $result ) ) {
	// $result['outbox_item_id'], $result['status'] === 'pending'.
}
```

## Who an ability acts as

Every ability needs the `activitypub` capability. Every ability also takes an optional `user_id` that says which local actor it acts as:

| `user_id` | Acts as | Allowed for |
|-----------|---------|-------------|
| left out | The current user. When the current user has no profile of their own (for example in blog-only mode), the blog. | The user themselves; the blog only for users who may act as it. |
| the current user's ID | The current user. | The user themselves. |
| another user's ID | Nobody. | Refused, also for administrators. |
| `0` | The blog. | Users who may act as the blog (`activitypub_user_can_act_as_blog` filter, administrators by default). |

Errors:

| Code | Status | When |
|------|--------|------|
| `ability_invalid_permissions` | — | The current user does not have the `activitypub` capability. |
| `activitypub_forbidden` | 403 | The current user may not act as the given `user_id`. |
| `activitypub_invalid_user_id` | 400 | The `user_id` is allowed, but that actor is turned off on this site. |
| `activitypub_no_actor` | 403 | No `user_id` was given and the current user has no profile and may not act as the blog. |

Each ability also declares the annotations `readonly`, `destructive` and `idempotent`, so a client can decide whether to ask before running it.

## Ability reference

The abilities are in two categories: `activitypub-profile` and `activitypub-social`. Every input is an object and takes no properties other than the ones listed.

### `activitypub/get-profile`

Shows the Fediverse profile of the site or the current author. *Readonly · idempotent.* Category `activitypub-profile`.

| Input | Type | Required | Notes |
|-------|------|----------|-------|
| `user_id` | integer | no | The local actor, see above. |

**Returns:**

```jsonc
{
  "kind": "author",                      // "blog" or "author"
  "handle": "alice@example.com",          // what people search for to follow the profile
  "id": "https://example.com/?author=1",  // the address that identifies the profile
  "url": "https://example.com/author/alice/",
  "name": "Alice",
  "followers_count": 12,
  "following_count": 3                   // accepted follows only
}
```

An answer also means that the site is on the Fediverse. When the plugin is not active, the ability does not exist.

### `activitypub/get-following`

Lists the accounts a local actor follows, including follows the other server has not accepted yet. *Readonly · idempotent.*

| Input | Type | Required | Default | Notes |
|-------|------|----------|---------|-------|
| `user_id` | integer | no | see above | The local actor. |
| `page` | integer | no | `1` | The page of the list. |
| `per_page` | integer | no | `20` | Accounts per page, at most `100`. |

**Returns:** `{ "following": Actor[], "total": integer }`. Each account has `id` and `status` (`accepted` or `pending`), and `type`, `name`, `preferredUsername`, `followers`, `following` and `icon` (the address of the picture) when the account has them as a text or an address. Another server wrote the document of an account, so a value of another type is left out, and `name` is the cleaned name the site stores, at most 100 characters. `total` counts pending follows too.

### `activitypub/follow`

Follows a remote account. *Not readonly · not idempotent.* Needs the Following feature (`activitypub_following_ui` option).

| Input | Type | Required | Notes |
|-------|------|----------|-------|
| `actor` | string | yes | The address of the account, or its handle like `user@example.com`. |
| `user_id` | integer | no | The local actor. |

**Returns:** `{ "outbox_item_id": integer, "status": "pending", "actor": { "id": uri, "name": string } }`. `actor` is the account that is followed now. The follow stays pending until the other server accepts it. For an account that is already followed, it returns the existing outbox item and the current status, which can be `accepted`.

**Errors:** `403 activitypub_following_disabled`, `429 activitypub_rate_limited` (a caller follows at most 30 accounts a minute by default; the `activitypub_rate_limit` filter changes it for the `follow` bucket, and `retry_after` in the error data says in how many seconds to try again), `400 activitypub_invalid_actor_identifier` (not an address or a handle), or the error of the lookup of the account.

### `activitypub/unfollow`

Stops following a remote account. *Not readonly · not idempotent.* Needs the Following feature.

| Input | Type | Required | Notes |
|-------|------|----------|-------|
| `actor` | string | yes | The address of the account, or its handle. |
| `user_id` | integer | no | The local actor. |

**Returns:** `{ "success": true }`. **Errors:** `403 activitypub_following_disabled`, `404 activitypub_not_following` when the account is not followed, or the error of resolving a handle. An address is only looked up among the accounts the site already knows.

## REST API access

The abilities are reachable under `/wp-json/wp-abilities/v1/`. Readonly abilities run with `GET`, the others with `POST`.

```bash
# List the abilities of the plugin.
curl -u admin:PASSWORD 'http://localhost:8888/wp-json/wp-abilities/v1/abilities?category=activitypub-social'

# Run a readonly ability.
curl -u admin:PASSWORD 'http://localhost:8888/wp-json/wp-abilities/v1/abilities/activitypub/get-following/run'

# Run a write ability.
curl -u admin:PASSWORD -X POST -H 'Content-Type: application/json' \
  -d '{"input":{"actor":"alice@example.com"}}' \
  http://localhost:8888/wp-json/wp-abilities/v1/abilities/activitypub/follow/run
```

## Architecture

```
activitypub.php                      # Hooks Abilities::register_* into wp_abilities_api_*_init
includes/
├── class-abilities.php              # Registers the categories and lists the ability classes
└── ability/
    ├── class-base.php               # Registration, permission, and who an ability acts as
    ├── class-following.php          # activitypub/get-following, follow, unfollow
    └── class-profile.php            # activitypub/get-profile
```

- `activitypub.php` hooks `Abilities::register_categories()` into `wp_abilities_api_categories_init` and `Abilities::register_abilities()` into `wp_abilities_api_init`. Both actions only fire when the Abilities API exists, so there is no version check.
- An ability class stands for one domain and holds several abilities. It extends `Ability\Base` and returns its abilities from `get_abilities()`.
- `Ability\Base` registers them, sets the permission callback unless an ability brings its own, and decides which local actor an ability acts as (`get_actor_id()`). It marks every ability as `public`, which is what offers it to clients like agents and the REST API (WordPress 7.1+), and sets `show_in_rest` for older versions.
- The callbacks are closures that call private methods, so an ability can only be run through the Abilities API.

## Adding an ability

- Add it to the `get_abilities()` of the class of its domain, or add a class that extends `Ability\Base` and list it in `Abilities::register_abilities()`.
- Take `self::user_id_schema()` as the `user_id` input and get the actor from `self::get_actor_id( $input )`. Do not write an owner check of your own.
- Write the description for someone who does not know the plugin: say which question it answers or what it does, and when to use it.
- `Test_Abilities` checks every ability of the plugin: a closed input schema, the annotations, the capability, and that an author cannot act as someone else.

Other plugins register their own abilities on core's `wp_abilities_api_categories_init` and `wp_abilities_api_init` actions.

## Planned

- Statistics: posts, reactions and the most popular posts of a period.
- Account aliases, to prepare a move to this site.
- Following several accounts in one call.
