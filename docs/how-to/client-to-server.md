# Connecting an ActivityPub client to your site

The plugin supports the ActivityPub Client-to-Server (C2S) protocol, allowing third-party apps to read your timeline and to create, edit, and delete posts on your behalf.

## Enable C2S

Go to **Settings > ActivityPub > Advanced** and enable **ActivityPub API**.

The **Advanced** tab is hidden by default. Turn it on under **Screen Options** on the ActivityPub settings page, or open the settings with `&tab=advanced` appended to the URL. See [Advanced Settings](advanced-settings.md) for details.

## Connect a client

1. Open an ActivityPub C2S client (e.g. [box](https://git.sr.ht/~mariusor/box)).
2. Point it at your site's actor URL (e.g. `https://example.com/author/yourname`).
3. The client will discover the OAuth endpoints from your actor profile and start the authorization flow.
4. Log in to WordPress when prompted and approve the request.
5. The client receives an access token and can now read your inbox and post to your outbox.

## Register a client manually

If your client does not support dynamic registration, you can register it from your WordPress profile:

1. Go to **Users > Profile** and scroll to **OAuth Applications**.
2. Enter the application name and redirect URI, then click **Register Application**.
3. Copy the client ID shown in the notice and configure it in your client.

## Manage connected apps

The **OAuth Applications** section on your profile page lists all active OAuth tokens under **Active Tokens**. You can revoke individual tokens or all of them at once.

## Discovery

A client finds everything it needs from the actor profile or the site's domain:

- The actor's `endpoints` list `oauthAuthorizationEndpoint`, `oauthTokenEndpoint`, `oauthRegistrationEndpoint`, `proxyUrl`, `proxyEventStream`, and `actorAutocomplete`.
- `/.well-known/oauth-authorization-server` returns the OAuth server metadata ([RFC 8414](https://www.rfc-editor.org/rfc/rfc8414)), including the supported scopes and grant types.
- `/.well-known/activitypub-client-config` returns the client configuration ([FEP-65ca](https://codeberg.org/fediverse/fep/src/branch/main/fep/65ca/fep-65ca.md)).

## Authorization

- Clients use the authorization code flow with PKCE. Only the `S256` challenge method is supported, and PKCE is required by default.
- Access tokens expire after one hour. Clients renew them with the refresh token they receive along with the access token.
- The scopes are `read`, `write`, and `push`. Reading, including the event streams, only needs `read`; no endpoint asks for `push` on its own. The canonical scope names of the [ActivityPub API](https://github.com/swicg/activitypub-api), such as `activitypub:read:all`, are accepted as well.
- An access token only works for the plugin's own endpoints under `/wp-json/activitypub/1.0/`. Other REST API routes of your site reject it.

## Reading

With the `read` scope, a client can read what arrives for you and fetch remote content through your site.

### Inbox

`GET /wp-json/activitypub/1.0/actors/{id}/inbox` returns the activities your actor received, for example the posts of the accounts you follow. The response is an `OrderedCollection`. Use the `page` and `per_page` parameters to page through it. By default, received activities are kept for 180 days.

### Live updates

The inbox lists its event stream in the `eventStream` property. `GET /wp-json/activitypub/1.0/actors/{id}/inbox/stream` sends new items as [Server-Sent Events](https://html.spec.whatwg.org/multipage/server-sent-events.html). Every item arrives as an `Add` event, whatever the type of the activity, for example a `Create`, `Announce`, or `Like`.

Every event carries an `id`. A client that reconnects with the `Last-Event-ID` header continues after the last event it received.

### Remote content

Clients do not need to contact other servers themselves:

- `proxyUrl` (`POST /wp-json/activitypub/1.0/proxy`) fetches a remote object or actor through your site, as described in the [ActivityPub specification](https://www.w3.org/TR/activitypub/#actor-objects). Pass its HTTPS URL or a handle such as `user@example.com` as `id`.
- `proxyEventStream` (`GET /wp-json/activitypub/1.0/proxy/stream`) relays the event stream of a remote actor. Pass the actor's URL or handle as `id`.
- `actorAutocomplete` (`GET /wp-json/activitypub/1.0/actors/autocomplete?q=…`) suggests actors while the user types a handle.

## Supported activities

Clients with the `write` scope can POST these activities to your outbox:

- **Create** (Note or Article) — creates a WordPress post; a reply to a post or comment on your site becomes a comment
- **Update** — updates an existing post
- **Delete** — trashes a post or a comment
- **Follow** — follow a remote actor
- **Like** — like a remote object
- **Announce** — boost/reblog a remote object
- **Block** — block a remote actor
- **Undo** — takes back an earlier activity, for example a Follow, Like, Announce, or Block
- **Add** / **Remove** — add a post to your featured collection or remove it; the post becomes sticky or stops being sticky
- **Arrive** — a check-in; creates a post with the location

Notes are created with the "status" post format. Articles use the `name` field as the post title and `summary` as the excerpt. Hashtags in content are saved as WordPress tags when the **Hashtags** setting is enabled.
