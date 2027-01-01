=== ActivityPub ===
Contributors: automattic, pfefferle, mattwiebe, obenland, akirk, jeherve, mediaformat, nuriapena, cavalierlife, andremenrath
Tags: fediverse, activitypub, indieweb, activitystream, social web
Requires at least: 6.5
Tested up to: 7.2
Stable tag: 9.6.0
Requires PHP: 7.4
License: MIT
License URI: http://opensource.org/licenses/MIT

Connect your site to the Open Social Web and let millions of users follow, share, and interact with your content from Mastodon, Pixelfed, and more.

== Description ==

Enter the fediverse with **ActivityPub**, broadcasting your blog to a wider audience! Attract followers, deliver updates, and receive comments from a diverse user base of **ActivityPub**\-compliant platforms.

https://www.youtube.com/watch?v=QzYozbNneVc

With the ActivityPub plugin installed, your WordPress blog itself functions as a federated profile, along with profiles for each author. For instance, if your website is `example.com`, then the blog-wide profile can be found at `@example.com@example.com`, and authors like Jane and Bob would have their individual profiles at `@jane@example.com` and `@bob@example.com`, respectively.

An example: I give you my Mastodon profile name: `@pfefferle@mastodon.social`. You search, see my profile, and hit follow. Now, any post I make appears in your Home feed. Similarly, with the ActivityPub plugin, you can find and follow Jane's profile at `@jane@example.com`.

Once you follow Jane's `@jane@example.com` profile, any blog post she crafts on `example.com` will land in your Home feed. Simultaneously, by following the blog-wide profile `@example.com@example.com`, you'll receive updates from all authors.

**Note**: If no one follows your author or blog instance, your posts remain unseen. The simplest method to verify the plugin's operation is by following your profile. If you possess a Mastodon profile, initiate by following your new one.

The plugin works with the following tested federated platforms, but there may be more that it works with as well:

* [Mastodon](https://joinmastodon.org/)
* [Pleroma](https://pleroma.social/)/[Akkoma](https://akkoma.social/)
* [friendica](https://friendi.ca/)
* [Hubzilla](https://hubzilla.org/)
* [Pixelfed](https://pixelfed.org/)
* [Socialhome](https://socialhome.network/)
* [Misskey](https://join.misskey.page/)

Some things to note:

1. The blog-wide profile is only compatible with sites with rewrite rules enabled. If your site does not have rewrite rules enabled, the author-specific profiles may still work.
1. Many single-author blogs have chosen to turn off or redirect their author profile pages, usually via an SEO plugin like Yoast or Rank Math. This is usually done to avoid duplicate content with your blog’s home page. If your author page has been deactivated in this way, then ActivityPub author profiles won’t work for you. Instead, you can turn your author profile page back on, and then use the option in your SEO plugin to noindex the author page. This will still resolve duplicate content issues with search engines and will enable ActivityPub author profiles to work.
1. Once ActivityPub is installed, *only new posts going forward* will be available in the fediverse. Likewise, even if you’ve been using ActivityPub for a while, anyone who follows your site will only see new posts you publish from that moment on. They will never see previously-published posts in their Home feed. This process is very similar to subscribing to a newsletter. If you subscribe to a newsletter, you will only receive future emails, but not the old archived ones. With ActivityPub, if someone follows your site, they will only receive new blog posts you publish from then on.

So what’s the process?

1. Install the ActivityPub plugin.
1. Go to the plugin’s settings page and adjust the settings to your liking. Click the Save button when ready.
1. Make sure your blog’s author profile page is active if you are using author profiles.
1. Go to Mastodon or any other federated platform, and search for your profile, and follow it. Your new profile will be in the form of either `@your_username@example.com` or `@example.com@example.com`, so that is what you’ll search for.
1. On your blog, publish a new post.
1. From Mastodon, check to see if the new post appears in your Home feed.

**Note**: It may take up to 15 minutes or so for the new post to show up in your federated feed. This is because the messages are sent to the federated platforms using a delayed cron. This avoids breaking the publishing process for those cases where users might have lots of followers. So please don’t assume that just because you didn’t see it show up right away that something is broken. Give it some time. In most cases, it will show up within a few minutes, and you’ll know everything is working as expected.

== Frequently Asked Questions ==

= tl;dr =

This plugin connects your WordPress blog to popular social platforms like Mastodon, making your posts more accessible to a wider audience. Once installed, your blog can be followed by users on these platforms, allowing them to receive your new posts in their feeds.

= What is "ActivityPub for WordPress" =

*ActivityPub for WordPress* adds Fediverse features to WordPress, but it is not a replacement for platforms like Friendica or Mastodon. If you're looking to host a decentralized social network, consider using [Mastodon](https://joinmastodon.org/) or [Friendica](https://friendi.ca/).

= Is this a Mastodon crossposter? Can it post to my existing Mastodon account? =

No. A crossposter pushes copies of your posts to a *separate* account you already have on someone else's server. *ActivityPub for WordPress* does the opposite: it makes your own site a first-class Fediverse account (`@you@example.com`), so people follow your site directly and replies come back as WordPress comments, with no second account required.

The plugin will not add crossposting to an existing account; that is a deliberate choice, not a missing feature. If you would rather mirror articles to an established Mastodon account, that is a job for a dedicated crossposter plugin.

= Why "ActivityPub"? =

The name ActivityPub comes from the two core ideas behind the protocol:

* Activity: It is based on the concept of activities, like "Create", "Like", "Follow", "Announce", etc. These are structured messages (usually in [ActivityStreams](https://www.w3.org/TR/activitystreams-core/) format) that describe what users do on the network.
* Pub: Short for publish or publication. It refers to the fact that this is a publish-subscribe (pub-sub) protocol — one user can "follow" another, and receive their published activities.

Put together, ActivityPub is a protocol for publishing and subscribing to activities, which enables decentralized social networking — where different servers can interact and users can follow each other across the Fediverse.

= How do I solve… =

We have an **FAQ** section in the [docs](https://github.com/Automattic/wordpress-activitypub/tree/trunk/docs/faq) directory with checklists for the most common problems — for example [follow requests stuck on "pending"](https://github.com/Automattic/wordpress-activitypub/blob/trunk/docs/faq/pending-follow-requests.md) and [comments from the Fediverse not showing up](https://github.com/Automattic/wordpress-activitypub/blob/trunk/docs/faq/missing-comments.md) — and a **How-To** section in the [docs](https://github.com/Automattic/wordpress-activitypub/tree/trunk/docs/how-to) directory for configuring specific setups.

= Constants =

The plugin uses PHP Constants to enable, disable or change its default behaviour. Please use them with caution and only if you know what you are doing.

* `ACTIVITYPUB_REST_NAMESPACE` - Change the default Namespace of the REST endpoint. Default: `activitypub/1.0`.
* `ACTIVITYPUB_EXCERPT_LENGTH` - Change the length of the Excerpt. Default: `400`.
* `ACTIVITYPUB_MAX_IMAGE_ATTACHMENTS` - Change the number of attachments, that should be federated. Default: `4`.
* `ACTIVITYPUB_MAX_IMAGE_PIXELS` - Change the largest image from other servers that is cached or imported, in pixels (width × height). Default: `33177600` (7680×4320).
* `ACTIVITYPUB_MAX_GIF_PIXELS` - Change the largest GIF from other servers that is cached or imported, in pixels (width × height). Default: `921600` (1280×720).
* `ACTIVITYPUB_HASHTAGS_REGEXP` - Change the default regex to detect hashtext in a text. Default: `(?:(?<=\s)|(?<=<p>)|(?<=<br>)|^)#([A-Za-z0-9_]+)(?:(?=\s|[[:punct:]]|$))`.
* `ACTIVITYPUB_URL_REGEXP` - Change the default regex to detect urls in a text. Default: `(www.|http:|https:)+[^\s]+[\w\/]`.
* `ACTIVITYPUB_CUSTOM_POST_CONTENT` - Change the default template for Activities. Default: `<strong>[ap_title]</strong>\n\n[ap_content]\n\n[ap_hashtags]\n\n[ap_shortlink]`.
* `ACTIVITYPUB_AUTHORIZED_FETCH` - Enable AUTHORIZED_FETCH.
* `ACTIVITYPUB_DISABLE_REWRITES` - Disable auto generation of `mod_rewrite` rules. Default: `false`.
* `ACTIVITYPUB_DISABLE_INCOMING_INTERACTIONS` - Block incoming replies/comments/likes. Default: `false`.
* `ACTIVITYPUB_DISABLE_OUTGOING_INTERACTIONS` - Disable outgoing replies/comments/likes. Default: `false`.
* `ACTIVITYPUB_DISABLE_REMOTE_CACHE` - Disable remote media caching (avatars, media, emoji). Default: `false`. Replaces `ACTIVITYPUB_DISABLE_SIDELOADING` from 7.9.1.
* `ACTIVITYPUB_SHARED_INBOX_FEATURE` - Enable the shared inbox. Default: `false`.
* `ACTIVITYPUB_SEND_VARY_HEADER` - Enable to send the `Vary: Accept` header. Default: `false`.

= Where can you manage your followers? =

If you have activated the blog user, you will find the list of his followers in the settings under `/wp-admin/options-general.php?page=activitypub&tab=followers`.

The followers of a user can be found in the menu under "Users" -> "Followers" or under `wp-admin/users.php?page=activitypub-followers-list`.

For reasons of data protection, it is not possible to see the followers of other users.

== Screenshots ==

1. The "Follow me"-Block in the Block-Editor
2. The "Followers"-Block in the Block-Editor
3. The "Federated Reply"-Block in the Block-Editor
4. A "Federated Reply" in a Post
5. A Blog-Profile on Mastodon

== Changelog ==

### 9.6.0 - 2026-12-17
#### Security
- An account can now have a limited number of live update streams open at a time, and a stream relayed from another server has a time limit for its start.
- Apps connected through the ActivityPub API can only use their access on ActivityPub endpoints, also through embedded links.
- Background batch jobs now only run registered tasks.
- Boosted activities from other servers are now only processed for posts, edits, deletions and votes.
- Enabling or removing users for the Fediverse from the Users screen only applies to members of the site.
- Follower synchronization with another server now only lists followers that are on that server's host.
- Looking up a profile to follow or interact from now shows a short message when the lookup fails.
- Mastodon apps only change the blog profile or show a hidden follower list for users who may do so, and get cleaned content from other servers.
- Names of other accounts in the Followers, Following and Reactions blocks are now escaped the same way as other text from other servers.
- On multisite networks, an approval to be featured in a collection now only counts on the site that gave it. Existing approvals on networks are removed and can be requested again.
- Posts from other servers saved by versions before 9.3.0 are now escaped the same way as newer ones.
- Posts from other servers store at most 30 hashtags as tags, and posts and replies dated in the future are stored with the current date.
- Profiles, emoji, embedded posts, replies, boosts, notification emails, imported Mastodon archives and posts from other servers with unexpected values no longer cause errors.
- Replies, likes and boosts from other servers can no longer change or remove comments that were imported or written on this site.
- Replies, quotes, likes and reposts from the Fediverse are no longer stored when incoming interactions are turned off for the site.
- Replies, quotes and reactions from other servers are found by their own ID, not by a link they send along.
- Replies to follow, quote and feature requests are now sent only to the account that asked.
- Requests to the plugin's API are checked the same way, however the address is written.
- Signed requests for profiles and posts outside the REST API are checked only against the headers the request actually sent.
- Text from other servers in embedded Fediverse posts and in the Stats block is now escaped the same way as the content of their posts.
- Text from other servers in replies, quotes and media is now escaped the same way as the content of their posts.
- Text in profile fields that looks like HTML is now shown as text, instead of being turned into HTML.
- The Follow Me block now only applies colors from its color settings to its buttons.
- The Mastodon importer now unpacks archives in a private folder, removes it when done, and only reads media from that archive.
- Tighten who can manage the extra profile fields and the data the Reader keeps from other servers.
- Visitors can no longer leave comments on posts from other servers.

#### Added
- Developers can stop an activity right before it is sent, retries included, with the new `activitypub_delivery_inboxes` filter.
- Let your desktop browser open Fediverse links (web+activitypub:, web+follow:, web+reply: and web+share:) with your blog, to follow a profile or to reply to a post. You can register your blog for them on the Tools page.
- Share a Fediverse link from the share sheet of your phone to your blog to follow a profile or reply to a post: with an Apple Shortcut, or on Android by installing your site with a PWA plugin. The steps are on the Tools page.
- The Follow, Like, Repost, Quote and Reply buttons are marked as IndieWeb web actions, so browser extensions and other tools can recognize them.
- The home page and the blog page now link to the blog profile, so apps and browser extensions can find the actor of the site.

#### Changed
- Deletions reported by other servers are confirmed for content your site has stored.
- Event streams only accept the access token in the Authorization header, no longer in the URL.
- Pages with many images and emoji from other servers now load faster on their first view.
- Replies to and quotes of your own posts now find their author on your site directly, without an extra request to it.
- Sending a reply to a comment from the Fediverse no longer asks the other server again for the handle of every person in the thread.
- The profile options in the settings have shorter names and descriptions.
- The steps on the Welcome page use consistent wording, and the site health step says when your site passed the ActivityPub checks.

#### Fixed
- Accounts, posts and activities keep their stored address when they are updated, so they are found reliably on every WordPress version.
- Accounts you follow from the WordPress admin no longer stay "Pending" on WordPress 7.2 after they accept.
- A failed copy is now announced to screen readers, and the text is selected so it can be copied by hand.
- A failed copy message in the dialogs is now cleared after a second instead of staying until the next click.
- Fixed a rare error on admin screens that build the menu late, caused by a leftover settings hook.
- Fix the notification emails showing HTML codes instead of apostrophes and ampersands in the subject, and the new follower email losing its layout in Gmail.
- Fix the post in the direct message and mention emails losing its layout in Gmail, and show the author's address with its leading @.
- Fix the statistics storing an entry for every month without activity, hundreds of them when an interaction arrived with a very old date, and remove the entries already stored.
- Follow links from other sites now open the right Following screen when only the blog profile or only author profiles are enabled.
- Mastodon apps no longer show the blog profile as the author of visitor comments on multisite networks.
- Mentions of the blog profile open the profile again in Mastodon 5, not the website.
- Prevent Comment Reply Email Notification from sending emails to Fediverse handles when remote comments receive replies.
- The prompt to share your yearly Fediverse stats only opens for the first new post on your site in December and January, not for every new post.
- The Reader no longer shows an empty feed to users who cannot edit the posts of others, like Authors.

### 9.5.0 - 2026-11-30
#### Security
- Add security checks to the bulk actions on the Users screen and to a few settings links in the admin.
- Answers from other servers that the plugin keeps for a while, like account lookups, are limited in size.
- Audio and video from other servers can no longer add other blocks to replies and posts shown in the Reader.
- Comments in the trash, marked as spam or waiting for approval are no longer shown to other servers, whatever address they are requested with.
- Connected apps can now only look up content from other sites when you have allowed them to read.
- Data the plugin keeps for itself, like the outbox, can no longer be changed through the WordPress editor or its APIs, and your site only accepts activities from its own outbox in the name of the account that sends them.
- Documents from other servers are only accepted when they are served as ActivityPub.
- Email notifications about activity from the Fediverse are limited to 30 per hour for each recipient, and one more email tells you when further ones will not be sent.
- Handle shared and edited posts from other servers only once, so they can no longer keep your site busy.
- Images, audio and video that visitors cannot see on your site, for example in content for paying members or in hidden blocks, are no longer attached to posts in the Fediverse.
- Images from other servers that would take too much memory to process are no longer imported or cached.
- Improve the reliability of remote account handles.
- Incoming activities without a valid sender are now rejected.
- Only published profile fields are shared with the Fediverse; drafts, private and password-protected fields stay on your site.
- Quote requests for drafts, private or password-protected posts are now declined, like requests for posts that do not exist.
- Searching for a reply URL no longer imports it by itself. On the comments screen, a reply that is not stored yet is imported with an extra click, and blocked accounts, domains and keywords are respected.
- With signed requests required, servers you blocked for the whole site no longer get your posts and profiles either.

#### Added
- Before publishing, the tag and post format suggestions now explain what tags and formats do on the Fediverse.
- Other plugins can now add the media of their own blocks to posts in the Fediverse.
- Posts now share their categories with other Fediverse platforms, so platforms that support categories can show them.
- Site Health now warns when another plugin or the web server takes over the addresses that apps use to find the ActivityPub API.
- The "Welcome to the Fediverse" page now shows your Fediverse address, with a button to copy it.
- Third-party apps can now find your site's account pages and posting options, like login, password reset and content warnings, when the ActivityPub API is enabled.
- You can now cancel a move with `wp activitypub move <url> --cancel`, so your profile no longer points at the other account.
- Your monthly and annual Fediverse stats emails now include a link that takes you straight to the Fediverse Stats widget on your dashboard.

#### Changed
- Cached profile pictures of remote accounts are stored by account address, so they no longer depend on internal IDs. For these pictures, the `activitypub_remote_media_url` filter now passes the address of the account in place of a post ID.
- Error responses now tell apps and other Fediverse servers more precisely what went wrong, so they can handle refused requests better.

#### Fixed
- Adding or removing a blocked domain or keyword is now announced to screen readers, and removing one keeps keyboard focus in the form instead of losing it.
- Avatars, emoji and other images from the Fediverse show again on hosts where they could not be loaded.
- Avoid redundant filter parameters in Posts & Replies tab links.
- Copying a handle or link in the Follow, Reactions and Reply dialogs is now announced to screen readers.
- Copying a link in the admin and removing a blocklist subscription are now announced to screen readers.
- Embedded posts in the Reply and Quote blocks no longer stick out of the page on small screens.
- Handles in comments are only turned into mention links when the comment is sent to the Fediverse.
- Handles in posts from other servers are no longer looked up when the post is shown.
- Images in replies no longer break the layout of the comments list on sites that allow images in comments.
- Remote posts with non-media attachments no longer fail to load in Mastodon apps.
- Removing users from the Fediverse after disabling them now only affects the selected users that are no longer enabled.
- Replies and posts deleted on another server are now also removed when that server still shows a cached copy.
- Row checkboxes in the Followers, Following and Blocked accounts lists now have labels, so screen readers announce which account each one selects.
- Shared activities from other servers now reach the same handlers as activities sent to your site directly, and shared requests are no longer answered.
- The "Follow back" link in the Followers list now has an accessible name that starts with its visible text, so voice control users can activate it by saying what they see.
- The fields for adding blocked domains, blocked keywords and blocklist subscriptions now have labels, so screen readers announce what each field is for instead of only its example text.
- The Follow, Reply and Reactions dialogs are now named by their heading, so screen readers announce what each dialog is for when it opens.
- The information an app provides about itself when it connects to the site is limited in size.
- The labels in the Blog Profile box on the dashboard now point to the blog's own fields instead of the author fields.
- The summary of a post no longer repeats its text when the "more" tag is placed inside another block.
- Unfollowing now also works for accounts that followed a long time ago.
- When someone you follow moves their account, you now follow the new account, and your blocks carry over.
- When the ActivityPub API is turned off, the plugin no longer blocks the OAuth discovery address for other plugins, and profiles no longer list sign-in addresses that do not work.
- With threaded comments, replies to a quote are no longer stored while quotes are only shown as reactions, so posts no longer count comments that are never shown.

### 9.4.4 - 2026-11-18
#### Security
- Connected apps now only have access to the site they were connected on. On multisite networks, apps have to be connected again after the update.
- Improve how content from other servers is matched by its address.
- Improve how custom emoji from other servers are shown in content and names.
- Improve how emoji and images from other servers are handled.
- Improve how incoming activities and profiles are read.
- Improve how signatures of incoming requests are read.
- Improve how the follow, reply and reaction buttons look up Fediverse profiles.
- Only remove a profile or post when a deleted ID matches it exactly.

#### Fixed
- Fix remote profiles with special characters in their address showing up twice after they were updated.
- Fix the post sidebar on the Social Web screen running into the window edges on WordPress 7.2, and a console error when the screen loads.
- Fixed a fatal error when Stream 4.5.0 or newer is active.
- Live updates in apps connected through the ActivityPub API now reach every open app or browser tab, not only the first one.
- Mentions, hashtags and links are now linked the same way in every language version of a post or profile.
- Rate limit new follower notification emails to prevent repeated notifications when an actor cycles follow and unfollow.
- The blog profile can be found by its Fediverse handle again when an author uses the same name in the WebFinger plugin.
- The page for connecting apps is no longer shown while the ActivityPub API is turned off.
- WooCommerce order notes and other comments of single items show in the admin again while ActivityPub is active.

### 9.4.3 - 2026-11-05
#### Security
- Improve how custom emoji are shown in names and replies.
- Improve the check for commenters with a previously approved comment.

#### Fixed
- Fix two small wording mistakes: notification emails said "You are receiving this emails", and the dashboard widget said "can not" instead of "cannot".

### 9.4.2 - 2026-11-04
#### Security
- The app authorization screen only shows apps that are already known to your site and no longer fetches unknown ones.
- The check for previously approved commenters now also works on sites that save comments without a comment type, such as WordPress.com.

### 9.4.1 - 2026-11-04
#### Security
- Only earlier comments of the same verified account count as previously approved: replies from the Fediverse follow your moderation settings, and a Fediverse name and handle typed into the comment form are no longer approved automatically.

#### Fixed
- Imported posts are no longer shared to the Fediverse when they are saved again after the import.
- Mentions in excerpts link to the profile again.
- Old posts that were never shared to the Fediverse are no longer shared when a tool, for example a link checker, saves them again.
- The Federated Quote block now also warns about posts that do not allow quotes on sites with a custom REST API path, such as WordPress.com.

### 9.4.0 - 2026-10-29
#### Security
- Accounts you blocked can no longer reply to, like, repost or quote your posts and comments.
- Improve the safety of imported Fediverse posts and comments.
- Improve verification of signing keys fetched from other servers.
- Incoming activities are now only accepted when they are signed with the sending account's own key.
- Signatures on incoming requests now have to cover the address they were sent to and the content they carry.

#### Added
- Add a Counts style to the Fediverse Reactions block that shows comments and reactions as a line of simple links, for example to replace the comments link in a query loop.
- Add an option to show images attached to Fediverse replies in comments, with local caching and image descriptions.
- Added a custom name and avatar for the blog profile. Your Fediverse blog account can now use its own display name and profile picture, independent of the WordPress site title and site icon.
- Added a Federated Quote block to quote posts from the Fediverse. The author of the quoted post is asked for permission, and the quote is marked as verified once they agree.
- Added a filter that lets plugins decide which comment types are shared with the Fediverse, so custom comment types can be kept local or sent out as replies.
- Added a Source column to the Comments screen that links incoming replies and quote posts to the post they came from.
- Fediverse apps can now jump directly to the page of a collection that contains a specific item, instead of paging through from the start.
- Posts and comments on sites using Polylang are now federated with the language Polylang assigned to them.
- Posts published from a Mastodon app are now federated with the language the app set, and on sites using Polylang or WPML that language is stored with the multilingual plugin.
- Profiles and posts now point at the shared Fediverse definitions for content warnings, hashtags, manual follower approval and account moves.
- Support handles with non-Latin characters and domains with special characters, like @renée@café.example, in mentions, search and profile lookups.
- The Counts style of the Fediverse Reactions block now uses your theme's link color, adds a link color setting, and underlines links on hover.
- The Fediverse Reactions block now has margin and padding settings.
- The Social Web feed can be filtered by date, to show only posts from before or after a day you pick.
- You can now log in as a different WordPress user while authorizing an ActivityPub app without losing the authorization request.

#### Changed
- Endpoints that other sites and apps call now answer a limited number of requests per minute from the same caller, and say so in the `RateLimit-Limit`, `RateLimit-Remaining` and `RateLimit-Reset` response headers.
- Only accounts that are enabled for ActivityPub can authorize apps to act for them.
- Posts and profiles fetched from other servers are now cached through the WordPress object cache when the site has one. Updates and confirmed deletions clear the cached copy.
- The Fediverse Reactions block now lines up its buttons with the same width and shows a lighter label for reactions you can't answer from the block.

#### Removed
- The option to turn off content filters in the post template was removed. Federated posts now always use the regular content filters.

#### Fixed
- Account moves are only accepted when the new account lists the old one by its ActivityPub ID, as Mastodon does.
- Accounts on other servers that change their signing key are no longer rejected until their profile is refreshed.
- Activities between accounts on the same site are now delivered on sites installed in a subdirectory or using plain permalinks.
- Activities delivered to accounts on the same site now only reach ActivityPub inboxes.
- Activities read through the ActivityPub API now fall back to the date your site recorded when the activity itself carries none, so client apps show consistent timestamps.
- Apps connected to your account now only see what you granted them access to.
- Apps that post on behalf of the blog can now only change or delete content that the connected user is allowed to change or delete.
- A queued activity that cannot be read no longer stops the ones queued behind it from being sent.
- Blocking a remote account now removes it from your followers and following lists, whichever form of its address you used.
- Connection problems with other servers now explain what went wrong instead of failing without a reason.
- Descriptions of remote accounts with quotes or links in them are no longer saved with stray backslashes.
- Domain blocks now also apply to handles that have a path after the domain, like @user@example.com/x.
- Duplicate copies of cached profile pictures and images that earlier versions left behind are removed on update, and `wp activitypub cache cleanup` removes them on demand.
- Emoji in the blog profile ID are now dropped instead of being turned into a string of codes that other servers could not resolve.
- Ensure that only account deletions delivered to your site can skip the usual sender verification.
- Feature requests are now only approved for collections that belong to the account asking.
- Federated posts and comments now always show what a logged-out visitor sees, not the version shown to the logged-in author.
- Fewer duplicate email notifications when another server delivers the same message more than once, and a reply that mentions you no longer also sends a separate mention email.
- Fixed a fatal error on sites using the Photon snippet, which now also serves images in Fediverse replies through the CDN.
- Fixed a possible error when preparing an activity in the outbox whose object is not a full object.
- Fixed deprecation notices on PHP 8.5.
- Fixed followers, remote profiles and received activities not being found again when their address contains an ampersand, including on WordPress 7.2.
- Fixed LiteSpeed Cache possibly showing visitors the technical ActivityPub version of a page instead of the normal page.
- Fixed math formulas, and everything after them, disappearing from posts on WordPress 7.2 when the formula includes an HTML annotation.
- Fixed normal replies from distant accounts sometimes being auto-approved just because that account had previously liked or reposted a post.
- Fixed oversized images in email notifications from remote users. Avatars and inline post images now resize to fit the email width instead of overflowing the screen.
- Fixed profile pictures being downloaded again on every page view, leaving a copy behind each time and filling up the uploads folder.
- Fixed requests to servers on a non-standard port being rejected because their signature did not include the port.
- Fixed signed requests from other servers being rejected on sites behind a proxy that changes the host name.
- Fixed the ActivityPub API, relay mode, and OpenGraph metadata silently staying off on some multisite hosts that select the site after plugins have loaded.
- Fixed the plugin answering WebFinger, NodeInfo and OAuth server discovery requests meant for other plugins, such as IndieAuth.
- Fixed the reaction buttons using the browser font instead of the theme font, which made them smaller than the placeholder for reactions without an action.
- Fixed the search page and the posts page redirecting to a category or tag, or being served as one, on sites that filter content by language, such as Polylang.
- Fixed the user selection in the Follow Me and other ActivityPub blocks disappearing when the site has a user you are not allowed to edit.
- Fix Fediverse account migration being ignored by some servers when the new account is entered using an alternate address.
- Fix Fediverse account migration so a move is verified before it takes effect and reliably reaches your followers on other servers.
- Fix local account post counts in Mastodon apps when using Enable Mastodon Apps.
- Follow requests are now only accepted when they are meant for the account that received them, and profile links on other sites no longer count as accounts on your site.
- Handle incomplete Fediverse object references without errors.
- Hidden recipients of a received activity are no longer included when an app reads or streams your inbox.
- Improve handling of post URLs when changing publication status.
- Incoming requests and account lookups now only match the site address, not the WordPress address.
- Links in replies received from the Fediverse now display correctly on WordPress 7.1.
- Links to a comment now open the page it is actually on, instead of a later page, on posts with many likes or reposts.
- Links to the pages of a collection no longer pass on unknown query arguments, which could point them at the wrong address.
- Notifications in the Social Web screen no longer show up twice.
- Only image attachments are accepted for the blog avatar and the header images.
- Opening a post in the Social Web screen no longer distorts the panel corners or folds the list.
- Password-protected sticky posts are no longer listed in your featured posts on the Fediverse.
- People mentioned in a post written from a Mastodon app are notified about it again.
- Podcast episodes and other attached files hosted outside your media library are now included when a post is sent to the Fediverse.
- Posts no longer send a second, smaller copy of the featured image, or the site icon when there is no featured image, which some apps showed as an extra image under the post.
- Post summaries now respect plugins that change or hide parts of the post content.
- Post summaries now stop at the "Read more" tag everywhere and keep the title of Details blocks.
- Queued activities now record their publication and edit times correctly on sites that are not set to UTC.
- Quote and feature requests are now only answered when they were sent to the account they ask.
- Quote requests are now only approved for posts that belong to the account asking.
- Reaction types added by other plugins no longer cause PHP warnings and are now included in Jetpack.
- Replies and likes from the Fediverse can now only be changed or removed by the person who sent them, also for older ones.
- Replies found by searching for their address now follow your comment moderation settings instead of being approved right away.
- Replies sent through the ActivityPub API to posts on other servers are now delivered instead of being rejected.
- Replies to posts from accounts you follow no longer show up in your comments feed and comment widgets.
- Replies written through an ActivityPub app no longer mention the person you are replying to twice.
- Restore spam-protection checks for regular comments after a comment arrives from the fediverse.
- Searching for the address of a reply that cannot be imported now shows the normal search results instead of a broken link.
- Signed requests from other servers are now checked more strictly, and requests that are not meant for your site are rejected before the sender's key is fetched.
- Signed requests from other servers are now only accepted when they are addressed to your site's address. Sites reached under more than one domain can allow the others with the `activitypub_signature_original_hosts` filter.
- Sites that turned off comment flood protection no longer get it switched back on by an incoming comment from the Fediverse.
- Skip unusable attachments on posts from other servers instead of showing them as broken images.
- Stop ActivityPub Likes, Reposts, and Quotes from leaking into the front-end comment list on sites that also use other comment-filtering plugins.
- Tags with underscores, like veranda_vestli, now keep their underscores when shared to the fediverse instead of being changed to camelCase.
- The "Powered by WordPress" profile field no longer shows up twice, no longer comes back after you delete it, and no longer triggers a warning when the plugin is first activated.
- The browser tab title of the settings page now shows the name of the current tab.
- The Followers and Following blocks now take their colours and font from the theme, so they are readable on dark themes, and they offer the usual colour, font size and spacing controls in the editor.
- The Reactions block no longer requests reactions in the editor for drafts, pages, and other content that is not shared to the Fediverse, which caused failed requests on every editor load.
- Tightened the checks on the screen where you approve apps for your account.

### 9.3.1 - 2026-09-02
#### Security
- Links to remote profiles in the Followers and Following blocks are now limited to regular web addresses when paging through the list.
- Replies cached on posts in the blog profile's reader feed are no longer readable by logged-out visitors through the WordPress REST API.
- Signatures on incoming requests are now checked against the address the request was actually sent to.

See full Changelog on [GitHub](https://github.com/Automattic/wordpress-activitypub/blob/trunk/CHANGELOG.md).

== Upgrade Notice ==

= 9.4.0 =

When people answer your posts from the Fediverse with a photo, it can now show right below their comment. Turn on images in replies in the ActivityPub settings.

== Installation ==

Follow the normal instructions for [installing WordPress plugins](https://wordpress.org/support/article/managing-plugins/).

= Automatic Plugin Installation =

To add a WordPress Plugin using the [built-in plugin installer](https://codex.wordpress.org/Administration_Screens#Add_New_Plugins):

1. Go to [Plugins](https://codex.wordpress.org/Administration_Screens#Plugins) > [Add New](https://codex.wordpress.org/Plugins_Add_New_Screen).
1. Type "`activitypub`" into the **Search Plugins** box.
1. Find the WordPress Plugin you wish to install.
    1. Click **Details** for more information about the Plugin and instructions you may wish to print or save to help setup the Plugin.
    1. Click **Install Now** to install the WordPress Plugin.
1. The resulting installation screen will list the installation as successful or note any problems during the install.
1. If successful, click **Activate Plugin** to activate it, or **Return to Plugin Installer** for further actions.

= Manual Plugin Installation =

There are a few cases when manually installing a WordPress Plugin is appropriate.

* If you wish to control the placement and the process of installing a WordPress Plugin.
* If your server does not permit automatic installation of a WordPress Plugin.
* If you want to try the [latest development version](https://github.com/pfefferle/wordpress-activitypub).

Installation of a WordPress Plugin manually requires FTP familiarity and the awareness that you may put your site at risk if you install a WordPress Plugin incompatible with the current version or from an unreliable source.

Backup your site completely before proceeding.

To install a WordPress Plugin manually:

* Download your WordPress Plugin to your desktop.
    * Download from [the WordPress directory](https://wordpress.org/plugins/activitypub/)
    * Download from [GitHub](https://github.com/pfefferle/wordpress-activitypub/releases)
* If downloaded as a zip archive, extract the Plugin folder to your desktop.
* With your FTP program, upload the Plugin folder to the `wp-content/plugins` folder in your WordPress directory online.
* Go to [Plugins screen](https://codex.wordpress.org/Administration_Screens#Plugins) and find the newly uploaded Plugin in the list.
* Click **Activate** to activate it.
