# HTTP signatures

Both signature verifiers, the keyId binding, and how hosts are compared.

Applies to: `includes/class-signature.php`, `includes/signature/**`, `includes/rest/trait-verification.php`, `includes/functions-url.php`, `includes/class-webfinger.php`

## Verification

Files: `includes/class-signature.php`, `includes/signature/class-http-signature-draft.php`, `includes/signature/class-http-message-signature.php`.

- Every rule holds for both verifiers. A binding is only in place when both enforce it.
- Code outside the verifiers reads signature parameters only through them: `Signature::get_key_ids()` picks the verifier the way `verify_http_signature()` does and asks it for its keyIds, never with a regex of its own. A parser that finds nothing fails closed: no match is a rejection, never a pass.
- The key's owner is the activity actor; sharing its host is not enough (Mastodon's `different_actor?`). Take the owner from where the key was resolved: the stored actor the keyId points to, else the key as its host serves it (`Proxy::get()`). Compare the owner, not the keyId string, so key aliases on the same host keep working.
- The actor that is bound is read with `object_to_id()`, and every handler reads it the same way. An actor sent as an object is its `id`, never its `url`; a check on one form and a use of the other binds a value the handler does not act on.
- Each verifier requires a signed component that names this site (draft: `host`; RFC 9421: `@target-uri`, `@authority` or `host`; each checked by `is_signature_host()`) and, with a body, a signed `digest` / `content-digest` whose header is present. A signed but absent header enters the signed data empty and vouches for any body.
- POST requests without `date` or the digest are rejected. The clock skew window is minutes, not hours.
- Weak algorithms are not accepted.
- Fetching the key (the actor's `publicKey`) does not allow SSRF (see `remote-fetch.md`).
- The signature deferral in `includes/handler/class-delete.php` is intentional: the key may be gone before the Delete arrives, and a Tombstone check covers it. Not a finding.

## Canonicalization

When two identifiers are compared, or one is decoded before a lookup, the canonical form is the gate.

- **The folded host must be the host that is contacted.** `fold_host()`/`fold_authority()` run IDNA UTS #46, which maps code points: soft hyphen and zero-width characters vanish, fullwidth letters become ASCII (`exam<U+00AD>ple.com` folds to `example.com`). WordPress' HTTP layer punycodes the unmapped string instead (`WpOrg\Requests\IdnaEncoder`). Today `wp_http_validate_url()` refuses non-ASCII hosts (`gethostbyname()` fails), so these URLs are never fetched; a path that A-labels first or fetches outside the WP HTTP API changes that. Fold both sides of a gate, never one, and flag a neighbouring gate that compares raw hosts.
- **IDNA output can contain characters the input did not.** Fullwidth `／`, `＠`, `：`, `？`, `＃` become their ASCII forms, so check that a folded host is a bare host before putting it into a URL.
- **A validating regex is only as strict as its modifiers.** `\p{L}`/`\p{M}`/`\p{N}` without `u` match single bytes. With `u`, `preg_*` returns `false`/`NULL` on invalid UTF-8, so callers need a fail-closed branch and never append a `NULL` result to content. `ACTIVITYPUB_USERNAME_REGEXP` states its modifiers, and every caller uses them.
- **A second decode widens a lookup.** REST decodes query parameters once; after another `rawurldecode()`, values like `*`, `_` and the empty string, and encoded spellings of stored identifiers, are reachable. Decode the identifier, never a host a gate already compared, and reject an empty host explicitly so it never matches an unset stored host.
