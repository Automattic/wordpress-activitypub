# Advanced Settings

The ActivityPub plugin has an Advanced Settings tab that is hidden by default. It contains technical options, such as how posts are delivered and how content negotiation works, and lets you turn on experimental features like the Reader and the ActivityPub API.

## Enabling the Advanced tab

1. Go to **Settings > ActivityPub**.
2. Click **Screen Options** in the top-right corner of the page.
3. Check **Advanced Settings**.
4. Click **Apply**.

An **Advanced** tab will now appear alongside the other tabs on the ActivityPub settings page. This preference is stored per user, so each administrator enables it independently.

You can also reach the Advanced tab directly by navigating to `Settings > ActivityPub > Advanced` or by appending `&tab=advanced` to the settings URL. Visiting the tab directly will make it visible even if you have not enabled it in Screen Options.

## Available settings

The Advanced tab includes the following options, in the order they appear:

- **Distribution Mode** — Controls how quickly new posts are sent to your followers: **Default**, **Balanced**, **Eco Mode**, or **Custom** with your own batch size and pause between batches. Slower modes reduce server load but delay delivery. Hidden when the `ACTIVITYPUB_DISTRIBUTION_MODE` constant sets a mode.
- **Vary Header** — Sends a `Vary: Accept` HTTP header to help caches distinguish between HTML and JSON responses. Enabled by default. Hidden when the `ACTIVITYPUB_SEND_VARY_HEADER` constant is defined. See the [Caching guide](caching.md) for details.
- **Content Negotiation** — Controls whether the same URL can serve both HTML and ActivityPub JSON based on the `Accept` header. Enabled by default. See the [Caching guide](caching.md) for when and why to disable this.
- **Authorized Fetch** — Requires remote servers to sign their requests with HTTP Signatures before the plugin serves ActivityPub data. Disabled by default. Hidden when the `ACTIVITYPUB_AUTHORIZED_FETCH` constant is defined.
- **Modern Signature Format** — Signs outgoing requests with the newer HTTP Message Signatures standard ([RFC 9421](https://www.rfc-editor.org/rfc/rfc9421)). Enabled by default. Turn it off if you have connection problems with certain Fediverse servers.
- **Following User Interface** — Adds a **Following** menu and tab, so you can follow other Fediverse accounts from your site. Disabled by default.
- **Reader** — Adds a **Social Web** screen to the dashboard where you can read posts and shares from the accounts you follow. Also turns on the Following feature. Disabled by default and experimental. Only shown on WordPress 7.0 or later.
- **ActivityPub API** — Lets third-party ActivityPub clients connect to your site with OAuth to read your timeline and post on your behalf. Disabled by default and experimental. See [Client to Server](client-to-server.md).
- **Activity-Object-Type** — Sends every post as a `Note` built from Template Tags, instead of letting the plugin pick the best format for each post. When enabled, a **Post content** field for the template appears under **Activities** on the Settings tab. Disabled by default and only meant for backwards compatibility.
