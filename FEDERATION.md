# Federation in WordPress

The WordPress plugin largely follows ActivityPub's server-to-server specification, but makes use of some non-standard extensions, some of which are required to interact with the plugin. Most of these extensions are for the purpose of compatibility with other, sometimes very restrictive networks, such as Mastodon.

## Supported federation protocols and standards

- [ActivityPub](https://www.w3.org/TR/activitypub/) (Server-to-Server)
- [ActivityPub API: Actor Autocomplete](https://swicg.github.io/activitypub-api/autocomplete) (typeahead search over local and cached remote actors; requires the ActivityPub API to be enabled)
- [ActivityPub API: Basic Profile](https://swicg.github.io/activitypub-api/basicprofile) (Client-to-Server, partial; see [OAuth 2.0 for Client-to-Server](#oauth-20-for-client-to-server))
- [ActivityPub API: Seek Item](https://swicg.github.io/activitypub-api/seekitem) (followers, following, outbox, inbox, and liked collections)
- [ActivityPub API: Server-Sent Events](https://swicg.github.io/activitypub-api/sse) (partial, see below)
- [WebFinger](https://www.w3.org/community/reports/socialcg/CG-FINAL-apwf-20240608/)
- [HTTP Signatures](https://swicg.github.io/activitypub-http-signature/)
- [NodeInfo](https://nodeinfo.diaspora.software/)
- [Interaction Policy/Interaction Controls](https://docs.gotosocial.org/en/latest/federation/interaction_controls/)
- [ActivityPub Miscellaneous Terms](https://swicg.github.io/miscellany/) (`Hashtag`, `manuallyApprovesFollowers`, `movedTo`, `sensitive`)

## Supported FEPs

- [FEP-0151: NodeInfo in Fediverse Software (2025 edition)](https://codeberg.org/fediverse/fep/src/branch/main/fep/0151/fep-0151.md)
- [FEP-044f: Consent-respecting quote posts](https://codeberg.org/fediverse/fep/src/branch/main/fep/044f/fep-044f.md)
- [FEP-2677: Identifying the Application Actor](https://codeberg.org/fediverse/fep/src/branch/main/fep/2677/fep-2677.md)
- [FEP-2c59: Discovery of a Webfinger address from an ActivityPub actor](https://codeberg.org/fediverse/fep/src/branch/main/fep/2c59/fep-2c59.md)
- [FEP-3b86: Activity Intents](https://codeberg.org/fediverse/fep/src/branch/main/fep/3b86/fep-3b86.md)
- [FEP-4f05: Soft Delete](https://codeberg.org/fediverse/fep/src/branch/main/fep/4f05/fep-4f05.md)
- [FEP-5feb: Search indexing consent for actors](https://codeberg.org/fediverse/fep/src/branch/main/fep/5feb/fep-5feb.md)
- [FEP-67ff: FEDERATION.md](https://codeberg.org/fediverse/fep/src/branch/main/fep/67ff/fep-67ff.md)
- [FEP-7628: Move Actor](https://codeberg.org/fediverse/fep/src/branch/main/fep/7628/fep-7628.md)
- [FEP-7888: Demystifying the context property](https://codeberg.org/fediverse/fep/src/branch/main/fep/7888/fep-7888.md)
- [FEP-844e: Capability discovery](https://codeberg.org/fediverse/fep/src/branch/main/fep/844e/fep-844e.md)
- [FEP-8fcf: Followers collection synchronization across servers](https://codeberg.org/fediverse/fep/src/branch/main/fep/8fcf/fep-8fcf.md)
- [FEP-9098: Custom Emojis](https://codeberg.org/fediverse/fep/src/branch/main/fep/9098/fep-9098.md)
- [FEP-b2b8: Long-form Text](https://codeberg.org/fediverse/fep/src/branch/main/fep/b2b8/fep-b2b8.md)
- [FEP-c180: Problem Details for ActivityPub](https://codeberg.org/fediverse/fep/src/branch/main/fep/c180/fep-c180.md)
- [FEP-ee3a: Exif metadata support](https://codeberg.org/fediverse/fep/src/branch/main/fep/ee3a/fep-ee3a.md)
- [FEP-f1d5: NodeInfo in Fediverse Software](https://codeberg.org/fediverse/fep/src/branch/main/fep/f1d5/fep-f1d5.md)
- [FEP-fb2a: Actor metadata](https://codeberg.org/fediverse/fep/src/branch/main/fep/fb2a/fep-fb2a.md)

### Partially supported FEPs

- [FEP-07d7: A Custom URL Scheme and Web-Based Protocol Handlers for Linking to ActivityPub Resources](https://codeberg.org/fediverse/fep/src/branch/main/fep/07d7/fep-07d7.md) (withdrawn; the site can be registered as handler of `web+activitypub:` links, an intent in the link is removed and not acted on, and the plugin does not add such links to its own pages)
- [FEP-1b12: Group federation](https://codeberg.org/fediverse/fep/src/branch/main/fep/1b12/fep-1b12.md)
- [FEP-2fa1: Federated Categories](https://codeberg.org/fediverse/fep/src/branch/main/fep/2fa1/fep-2fa1.md) (mapping to remote categories is not yet implemented)
- [FEP-65ca: Common Client Configuration](https://codeberg.org/fediverse/fep/src/branch/main/fep/65ca/fep-65ca.md)
- [FEP-7aa9: Featuring recommendations using a dedicated collection](https://codeberg.org/fediverse/fep/src/branch/main/fep/7aa9/fep-7aa9.md) (answers `FeatureRequest` with a `FeatureAuthorization`; the plugin does not publish featured collections of its own)
- [FEP-ae0c: Fediverse Relay Protocols](https://codeberg.org/fediverse/fep/src/branch/main/fep/ae0c/fep-ae0c.md)
- [FEP-dc88: MathML in ActivityPub](https://codeberg.org/fediverse/fep/src/branch/main/fep/dc88/fep-dc88.md)
- [FEP-fe34: Origin-based security model](https://codeberg.org/fediverse/fep/src/branch/main/fep/fe34/fep-fe34.md) (checks that activities, objects and keys are on the same host as their actor, and only trusts a fetched object served under its own `id`; compares hosts, not full origins, and does not accept other objects of the same origin)

## ActivityPub

### Actor Types

The plugin supports the following actor types:

- `Person` - Individual WordPress users
- `Group` - The WordPress blog as a whole
- `Application` - Server-level actor for system operations

### Supported Activities

**Outgoing activities:**

- `Create` - Publishing posts and comments
- `Update` - Editing posts and comments
- `Delete` - Removing posts and comments
- `Announce` - Sharing/boosting content
- `QuoteRequest` - Asking a remote author for permission to quote their post (see FEP-044f)
- `Like` - Liking content
- `Follow` - Following remote actors
- `Move` - Actor migration (see FEP-7628)
- `Undo` - Reversing previous activities (unfollow, unlike, etc.)
- `Block` - Blocking a remote actor. The `Block` is sent to the blocked actor only, although ActivityPub §6.9 says a server should not deliver it to its object
- `Accept` / `Reject` - Responding to follow, quote and feature requests

**Incoming activities:**

- `Create` - Receiving replies and mentions
- `Update` - Updates to remote content
- `Delete` - Deletion notifications
- `Announce` - Boost notifications
- `Like` - Like notifications
- `Follow` - Follow requests
- `Move` - Actor migration notifications (see FEP-7628)
- `QuoteRequest` - Requests to quote a local post (see FEP-044f)
- `FeatureRequest` - Requests to feature a local actor in a remote collection (see FEP-7aa9)
- `Undo` - Reversal of activities
- `Accept` / `Reject` - Responses to follow and quote requests

### Object Types

- `Note` - Short-form content (default for posts)
- `Article` - Long-form content (for standard posts without a specific post format)
- `Image`, `Audio`, `Video`, `Document` - Media attachments

### HTTP Signatures

The plugin signs all outgoing `POST` requests and supports signed `GET` requests for fetching remote actors and objects.

Two signature methods are supported for maximum compatibility:

- **RFC-9421** (modern standard) - Used by default
- **Draft Cavage** (legacy) - Automatic fallback for older implementations

More information on HTTP Signatures: <https://swicg.github.io/activitypub-http-signature/>

### Relays

The plugin supports basic relay functionality for distributing public content across the Fediverse (see FEP-ae0c):

**As relay client:**

- Public activities can be sent to configured relay inboxes via settings
- LitePub-style subscription: Follow a relay actor, receive reciprocal follow, relay becomes a follower and receives activities

**As relay server:**

- When relay mode is enabled, incoming public activities are wrapped in `Announce` and forwarded to followers
- Blog actor type changes to `Service` in relay mode

**Limitations:**

- Mastodon-style relay subscription (Follow to `#Public`) is not supported
- LD Signatures for forwarded activity attribution are not implemented

### WebFinger

The plugin provides WebFinger discovery at `/.well-known/webfinger` for all enabled actors. Supported resource formats:

- `acct:username@domain`
- `https://domain/@username`
- `https://domain/author/username`

### Mastodon Extensions

For compatibility with Mastodon, the plugin supports several extensions from the `toot:` namespace:

- `toot:featured` - Pinned/featured posts collection
- `toot:featuredTags` - Featured hashtags
- `toot:discoverable` - Actor discovery preference
- `toot:indexable` - Search indexing consent (see FEP-5feb)
- `toot:attributionDomains` - Domain attribution for verification links

### Other Extensions

**[ActivityPub Miscellaneous Terms](https://swicg.github.io/miscellany/)**

The context is included as `https://purl.archive.org/miscellany`.

- `Actor` - `manuallyApprovesFollowers`, `movedTo`
- `Object` - `sensitive`, `Hashtag` tags

**[Dublin Core](http://purl.org/dc/terms/)**

- `dcterms:subject` - Content warnings (see FEP-b2b8)

**[FEP-044f](https://codeberg.org/fediverse/fep/src/branch/main/fep/044f/fep-044f.md)**

- `Note` - `quote` and `quoteUri` for quote posts, `quoteAuthorization` once the quoted author accepted

When a quoted author revokes a `QuoteAuthorization` by deleting the stamp, the plugin clears the stamp
and sends an `Update` of the quote post, but does not forward the `Delete` to the post's audience.

**[FEP-2fa1](https://codeberg.org/fediverse/fep/src/branch/main/fep/2fa1/fep-2fa1.md)**

- `Object` - `Category` tags for WordPress categories, with `broader` for the parent category

**[GoToSocial](https://gotosocial.org/ns)**

- `gts:interactionPolicy` - Interaction policies for objects

**[iCalendar](http://www.w3.org/2002/12/cal/ical)**

- `Event` - `ical:status` for event status

**[Lemmy](https://join-lemmy.org/ns)**

- `Actor` - `lemmy:matrixUserId`, `lemmy:chatMessage`

**[LitePub](https://litepub.social/spec/)**

- `Actor` - `litepub:invisible` visibility flag

**[Misskey](https://misskey-hub.net/ns/)**

- `Note` - `_misskey_quote` for quote posts

**[Mobilizon](https://docs.mobilizon.org/5.%20Interoperability/1.activity_pub/#extensions)**

- `Event` - `mz:externalParticipationUrl`, `mz:joinMode`, `mz:participantCount`

**[PeerTube](https://joinpeertube.org/ns)**

- `Event` - `pt:commentsEnabled`, `pt:isOnline`

**[schema.org](https://schema.org/)**

- `Actor`, `Group` - `PropertyValue` for metadata fields (see FEP-fb2a)
- `Event` - `category`, `inLanguage`, `maximumAttendeeCapacity`
- `Place` - Location objects with `PostalAddress` support

### Server-Sent Events (SSE)

The plugin provides real-time streaming of collection changes via [Server-Sent Events](https://swicg.github.io/activitypub-api/sse). Requires OAuth authentication with the `read` scope.

**Supported features:**

- `eventStream` property advertised on outbox and inbox collections
- `proxyEventStream` advertised in actor `endpoints`
- Access token read from the `Authorization` header only, not from the URL (the browser `EventSource` API cannot send one, so a browser client reads the stream with `fetch()`)
- SSE event types: `Add`, `Update`, `Remove`, `Delete` mapped from ActivityPub activities
- `Last-Event-ID` header honored on reconnect to replay missed events
- Event payload contains the full ActivityStreams Activity object
- SSE `event:` and `id:` fields set per event
- `proxyEventStream` relays remote eventStreams through the local server

**Known limitations:**

- No `retry:` field sent to hint reconnect interval

### Endpoints

All REST API endpoints use the `activitypub/1.0` namespace.

**Well-Known:**

- `/.well-known/webfinger` - Actor discovery
- `/.well-known/nodeinfo` - Server capability discovery
- `/.well-known/oauth-authorization-server` - OAuth server metadata (when the ActivityPub API option is enabled)

**Actor endpoints:**

- `/activitypub/1.0/actors/{user_id}` - Actor profile
- `/activitypub/1.0/actors/{user_id}/inbox` - User inbox (`POST` for deliveries, `GET` for the owner)
- `/activitypub/1.0/actors/{user_id}/inbox/stream` - Inbox event stream
- `/activitypub/1.0/actors/{user_id}/outbox` - Published activities (`POST` for Client-to-Server)
- `/activitypub/1.0/actors/{user_id}/outbox/stream` - Outbox event stream
- `/activitypub/1.0/actors/{user_id}/followers` - Followers collection
- `/activitypub/1.0/actors/{user_id}/followers/sync` - Partial followers collection (see FEP-8fcf)
- `/activitypub/1.0/actors/{user_id}/following` - Following collection
- `/activitypub/1.0/actors/{user_id}/liked` - Liked collection
- `/activitypub/1.0/actors/{user_id}/collections/{type}` - Featured posts or tags
- `/activitypub/1.0/actors/{user_id}/remote-follow` - Follow an actor from another server
- `/activitypub/1.0/actors/autocomplete` - Actor autocomplete (when the ActivityPub API option is enabled)

**Server endpoints:**

- `/activitypub/1.0/inbox` - Shared inbox (`POST` only)
- `/activitypub/1.0/application` - Application actor
- `/activitypub/1.0/application/outbox` - Application actor outbox
- `/activitypub/1.0/collections/moderators` - Moderators collection
- `/activitypub/1.0/interactions` - Interaction intents (see FEP-3b86), also the handler of `web+activitypub:` links (see FEP-07d7)
- `/activitypub/1.0/seek` - Seek an item in any of the plugin's collections (see Seek Item)
- `/activitypub/1.0/proxy` - Proxy endpoint for fetching remote objects
- `/activitypub/1.0/proxy/stream` - Proxy for remote event streams

**Object endpoints:**

- `/activitypub/1.0/posts/{id}/replies` - Replies collection
- `/activitypub/1.0/posts/{id}/likes` - Likes collection
- `/activitypub/1.0/posts/{id}/shares` - Shares collection
- `/activitypub/1.0/posts/{id}/context` - Conversation context (see FEP-7888)

**Rate limits:**

Endpoints that fetch a resource the caller names, or that create something, answer a limited number of requests per minute from the same caller: `/interactions`, `/actors/{user_id}/remote-follow`, `/proxy` and the OAuth endpoints. Their answers carry the [IETF RateLimit header fields](https://datatracker.ietf.org/doc/html/draft-ietf-httpapi-ratelimit-headers) (`RateLimit-Limit`, `RateLimit-Remaining`, `RateLimit-Reset`), a refusal adds `Retry-After`, and because those numbers describe one caller the answers are not stored by shared caches. A site can change an allowance with the `activitypub_rate_limit` filter.

The event streams are limited by how many an account has open at once (10 by default, the `stream` bucket of the same filter), not by requests per minute. A stream beyond that is refused with `429` and the `rate-limit-exceeded` problem type; a new attempt succeeds once another stream of the account has ended. A callback for `activitypub_rate_limit` that does not check the bucket changes this limit too.

Notification mails for new followers, direct messages and mentions share one allowance per recipient address and hour (30 by default), which the same filter changes for the `mail` bucket. The mails WordPress sends about replies and reactions from the Fediverse have their own allowance, the `comment_mail` bucket. When an allowance is used up, the recipient gets one notice that further mails will not be sent until the next hour. A callback for `activitypub_rate_limit` that does not check the bucket changes these limits too.

**Content negotiation:**

Posts and author pages serve ActivityPub JSON-LD when the request includes an appropriate `Accept` header (`application/activity+json` or `application/ld+json`).

A document fetched from another server is only taken when it is served as `application/activity+json`, or as `application/ld+json` with the `https://www.w3.org/ns/activitystreams` profile.

**Errors:**

Errors are sent as [RFC 9457](https://www.rfc-editor.org/rfc/rfc9457) problem details with the `application/problem+json` media type (see FEP-c180). These FEP-c180 problem types are used: `unsupported-type`, `object-does-not-exist`, `principal-actor-mismatch`, `actor-not-authorized`, `principal-not-authorized`, `client-not-authorized` and `rate-limit-exceeded`. Other errors use `about:blank` with the error code as `title`. The OAuth endpoints answer with RFC 6749 errors instead.

Inbox deliveries are answered with an empty `202 Accepted`, also when a filter or a block stopped the activity. With `ACTIVITYPUB_DISABLE_INCOMING_INTERACTIONS`, incoming `Create`, `Like` and `Announce` activities are refused with a `202` that says so.

### OAuth 2.0 for Client-to-Server

When the ActivityPub API option is enabled, the plugin exposes OAuth 2.0 endpoints under the `activitypub/1.0/oauth/` namespace for third-party clients (Mastodon-compatible apps, native apps, browser apps).

**Supported standards:**

- [SWICG ActivityPub API: Basic Profile](https://swicg.github.io/activitypub-api/basicprofile) - C2S baseline. The token response includes `activitypub_actor_id` alongside the IndieAuth `me` URI. Two generations of Basic Profile scope identifiers are accepted and advertised in `scopes_supported`: the `activitypub:read:*` / `activitypub:write:*` aliases the draft used before 2026-08-04, and the `https://swicg.github.io/activitypub-api/scopes#…` identifiers that replaced them. Each is mapped to the scope the plugin grants, so the per-collection read identifiers resolve to `read` and the per-action write identifiers to `write`. There is no per-activity access control, so `follow` and `updateprofile` resolve to `write` like every other write identifier. Seven identifiers are not offered: `readown` and `reactown` describe data on the client's own server, `uploadfiles` needs a MediaUpload endpoint the plugin does not implement, and the four `address*` identifiers restrict who an activity may be addressed to rather than granting anything.
- [RFC 8252](https://datatracker.ietf.org/doc/html/rfc8252) - OAuth 2.0 for Native Apps. Loopback redirect URIs (`http://127.0.0.1:{port}` and `http://[::1]:{port}`) are accepted with port flexibility per §7.3/§8.3. `localhost` is also accepted for compatibility; §8.3 marks this "NOT RECOMMENDED" but it remains common practice.
- [RFC 7591](https://datatracker.ietf.org/doc/html/rfc7591) - Dynamic Client Registration.
- [RFC 7009](https://datatracker.ietf.org/doc/html/rfc7009) - Token Revocation at `oauth/revoke`.
- [RFC 7662](https://datatracker.ietf.org/doc/html/rfc7662) - Token Introspection at `oauth/introspect`.
- [RFC 8414](https://datatracker.ietf.org/doc/html/rfc8414) - Authorization Server Metadata at `/.well-known/oauth-authorization-server`.
- [RFC 7636](https://datatracker.ietf.org/doc/html/rfc7636) - PKCE. Required by default for public clients; only `S256` is accepted.
- [RFC 6585](https://datatracker.ietf.org/doc/html/rfc6585) - Additional HTTP Status Codes. OAuth rate-limit responses use `429 Too Many Requests` and include a `Retry-After` header.
- [`draft-ietf-oauth-client-id-metadata-document`](https://datatracker.ietf.org/doc/html/draft-ietf-oauth-client-id-metadata-document) - Client Identifier Metadata Document (CIMD). When `client_id` is an `https://` URL, the plugin fetches the metadata document and auto-registers the client. Cleartext (`http://`) `client_id` URLs are rejected.

**Client-to-Server activities:**

A `POST` to the outbox accepts ActivityStreams activities; a bare object is wrapped in a `Create`. These activities also change the site:

- `Create` and `Update` of `Note` and `Article` objects create or edit a post or comment
- `Delete` removes the actor's own post or comment
- `Follow` follows the remote actor, `Block` blocks it
- `Arrive` creates a check-in post when it is public
- `Undo` reverses the actor's own activities, including unfollowing and unblocking
- `Add` and `Remove` on the actor's featured collection pin or unpin a post

Other activities are stored in the outbox and delivered as sent. `Create` and `Update` are only accepted for public `Note` and `Article` objects; private and direct messages, other object types and quote posts are refused with `400` and the `unsupported-type` problem. Media uploads are not supported.

**Loopback scope:**

The loopback allowance from RFC 8252 applies *only* to redirect URI matching. Reserved-but-not-loopback addresses (`0.0.0.0`, link-local `169.254.0.0/16`, RFC1918 private ranges, etc.) are not treated as loopback. CIMD metadata URLs must use `https://`, and the metadata host is resolved and validated against private/reserved ranges before any fetch. Loopback CIMD origins are not supported, even on dev installs.

## Additional documentation

- Plugin Documentation: [docs/readme.md](docs/readme.md)
- Changelog: <https://github.com/Automattic/wordpress-activitypub/blob/trunk/CHANGELOG.md>
