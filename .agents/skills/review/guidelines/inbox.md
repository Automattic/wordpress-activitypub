# Inbox and handlers

Inbound activities: binding every reference to the signing actor, relayed activities, ownership checks.

Applies to: `includes/handler/**`, `includes/collection/**`, `includes/rest/class-inbox-controller.php`, `includes/rest/class-actors-inbox-controller.php`, `includes/functions-activity.php`, `includes/class-moderation.php`, `includes/class-comment.php`

## Identity is the confirmed id

A decision that links two actors or trusts a remote author (an alias, a Move, auto-approval, an allow list) compares the `id` the fetch or the signature confirmed. Never `url`, `webfinger`, `preferredUsername`, a display name or a handle: an actor declares them about itself, anyone can type them into a form, and a server can give a handle to another account.

- Comment approval for Fediverse replies matches the earlier reply of the same actor (`Comment::check_previous_comment_approval()`; today through the remote actor post ID, see the `@todo`; the actor URI once actor posts are removed), and a comment from another source whose email matches a Fediverse commenter's handle is held. Such a rule can only hold a comment, never approve one that core would hold.
- It queries directly: `pre_get_comments` filters, this plugin's included, change `get_comments()` by context. A reply has the type `comment`, or `''` where core does not set that default (WordPress.com).

## Owner blocks

Read the "owner's block" pitfall in `AGENTS.md`. `Moderation::activity_is_blocked()` checks the owner of the content an activity targets, resolved with `get_target_post_id()`, before any handler runs.

- A block check inside one handler or in `Interactions` is a finding: every other handler and plugin bypasses it.

## Recipients of the shared inbox

Read the "names no recipient" pitfall in `AGENTS.md`. `Inbox_Controller::get_local_recipients()` decides who an activity is for, and a handler on `activitypub_inbox_{type}` does not run without a recipient.

- A change to `get_local_recipients()`, `extract_recipients_from_activity()` or `is_activity_public()` is checked against an activity without `to` and `cc` (Pixelfed sends a `Like`, a `Follow` and the `Undo` of each that way): a reaction still reaches the owner of the post or comment it targets, and an `Undo` still reaches whoever received what it takes back, whether it carries that activity or names its id.
- The owner is the last resort, and only for a reaction (`Like`, `Dislike`, `Announce`). A type that is answered automatically (`Follow`, `QuoteRequest`, `FeatureRequest`, any new `*Request`) getting its recipient from the owner lookup is a finding. The actor lookup before it is not: a `Follow` and a `FeatureRequest` name the actor they ask in `object`.
- A change that adds the owner to named recipients, makes an activity without addressing public, or sends a public activity to users who do not follow the actor is a finding.
- A new handler on an `activitypub_inbox_{type}` hook without an entry in `RECIPIENT_WITHOUT_ADDRESSING` (inbox controller tests) is a finding.
- A test that calls a handler or `Inbox::add()` with the recipient handed in does not cover the inbox. For a fix of an incoming activity, ask for a test that sends it through the route.

## Every reference is bound to the signing actor

The signature binds only the top-level `actor`. Everything else a handler reads, stores or acts on (`object`, `attributedTo`, any field specific to the activity) must be on the actor's host: `host(ref) === host(actor)`. This includes create paths: `Remote_Posts::add()` requires `actor === object.attributedTo`, like `Remote_Posts::update()`.

- Compare hosts with `is_same_host()`. It normalizes through `object_to_id()` and fails closed when a side has no host (handles and identifiers that are not `http(s)` parse to none). A hand-written `wp_parse_url` comparison that passes on an empty side fails open.
- Fold both sides of a host gate with `fold_host()`/`fold_authority()`, and make sure the folded host is the one the plugin connects to (see "Canonicalization" in `signatures.md`).
- A binding is worthless when one side is derived from the other, for example an `actor` filled in from the signing key. Pin whatever the handler still trusts on its own.
- The signature's `keyId` belongs to the `actor`, not only to its host: the key's owner (the stored actor the keyId resolves to, or the key as its host serves it through `Proxy::get()`) has to be the actor. On a server where users hold their own keys, a same-host check lets one user sign for another (see "Verification" in `signatures.md`).

## Relayed and wrapped activities

Any path that takes an activity out of another one and dispatches it (today `Handler\Announce::handle_announce()` through `do_action( "activitypub_inbox_{$type}", $object, … )`) treats the inner activity as attacker-controlled, embedded or named by URL. An inner `Undo`/`Delete`/`Remove`/`Block` can name a victim.

- The inner activity is authentic only if it is fetched from its own `id` and `host( id ) === host( actor )`. `Http::get_remote_object()` does not check that the returned `id` matches the URL, so the caller does.
- That fetch uses `redirection => 0` and `$cached = false`. `Http::get()` follows redirects, and its cache is keyed by URL and read before the args apply, so an earlier cached redirect would undo `redirection => 0`. (Same as the CIMD fetch in `includes/oauth/class-client.php`.)
- `Inbox::undo()` and the Delete handler act on the inner activity's `actor`. If that actor can arrive unverified through a wrapper, it is critical.
- `handle_announce()`, and any new relay path, authenticates before dispatch.

## Ownership checks

- **A fallback is a gate of its own.** "No owner recorded, let it through" for old rows still binds the actor, at least `is_same_host( actor, <the identifier the record was found by> )`. Missing never means anyone.
- **A recorded reference that no longer resolves fails closed.** `if ( $owner instanceof WP_Post && … )` skips the check exactly when the owner is gone. Every path that deletes or merges a record an authorization depends on (actor Delete, Move, scheduled cleanup) repoints or removes the references in the same step.
- **Check the value you look up by.** Identify an object or an actor with `object_to_id()`, and use the same value for lookup, check and stored key, as `add_comment()` does. `object_to_uri()` returns the file (`url`) for `Image`, `Audio`, `Video` and `Document` and otherwise falls back to `url`; it is only for links (icons, avatars, attachments, `source_url`). A gate on one and a lookup on the other gets two different identifiers.

## Other inbox checks

Files: `includes/rest/class-inbox-controller.php`, `includes/rest/class-actors-inbox-controller.php`, `includes/handler/`.

- `type` is sanitized; it becomes part of a hook name (`do_action('activitypub_inbox_' . $type)`).
- `to`/`cc`/`bcc` do not cause SSRF through `get_local_recipients()`.
- `object` cannot inject stored content; the Create handler is checked for stored XSS.
- Remote content is sanitized before storage (`wp_kses_post()` or equivalent).
