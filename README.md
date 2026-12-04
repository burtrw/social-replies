# Social Replies

Show the conversation that happens *elsewhere* right on your WordPress posts.

<p align="center">
  <img src="docs/example.png" width="600" alt="Comments on a blog post: a summary line reading 26 mentions elsewhere, two replies from X with the X logo, @handles and view on x links, a share from X with no text, and two pingback cards from other websites with read on links.">
  <br>
  <sub>Real examples from <a href="https://ronnieburt.com/wordpress-is-my-open-claw-now/">ronnieburt.com</a>, styled by the site's own block theme.</sub>
</p>

When someone posts about, comments on or replies to one of your posts on Reddit, Bluesky, Mastodon, Hacker News or another network, paste the link and it shows up on your post as a labeled comment card. It shows their name and handle, says where it came from ("via reddit"), and links back to the original. Pingbacks from other blogs get the same treatment, and a short line above your comments sums it all up:

```
// 3 comments · 5 mentions elsewhere
```

Built for **block themes**. It works with the core Comments block and takes its look from your theme.

### Let an agent keep up with it

You don't have to paste links by hand. Social Replies gives AI agents tools to manage these replies for you, so you can ask Claude or another agent something like:

> *"Find where people are talking about my latest article and add those posts and comments as replies."*

The agent finds the posts with its own web search. Then it uses the plugin to:

- **preview** each link before adding it
- **check** what's already on the post, so nothing is added twice
- **add** each one, nested under the comment it answers
- **fix** names, text or dates, or **move** a reply under a different comment
- **remove** anything you don't want

It works through MCP clients, the WordPress.com connector, or plain REST, on WordPress 6.9+. Only logged-in users who can moderate comments can use it. Details are in [For agents and connectors](#for-agents-and-connectors-wordpress-69).

## What it does

- **Social replies as comments.** Each one is a real WordPress comment of type `social`. It counts toward your comment total, appears under **Comments**, and can be edited, unapproved or trashed like any other comment.
- **Fetch from a link.** Paste a link and click **Fetch**, and it fills in what the network shares publicly:
  | Network | Fills in |
  |---|---|
  | Bluesky | name, handle, text, date, photo |
  | Hacker News | name, text, date (stories and comments) |
  | Mastodon (any server) | name, handle, text, date, photo |
  | Reddit | u/name, text, date, photo, for posts and comments (share and `redd.it` links too) |
  | Threads | name, handle, text, photo (no date) |
  | X | name, handle, text, date (trailing `t.co` links removed) |
  | YouTube | channel, handle, video title (nothing for comment links) |
  | Facebook, Instagram, LinkedIn, Tumblr | the network and any handle in the link; you fill in the rest |
  | Any other site | nothing; you fill it in |
- **Photos.** Photo links from networks often expire, so the plugin saves a copy to your Media Library, attached to the post. Replies without a photo show the network's logo instead.
- **Pingbacks and trackbacks** from other sites become "elsewhere" cards: the page title, its domain, "· linked here", and **read on example.com →**.
- **Self-pingbacks** (your own posts linking to each other) show as "from this blog" with your site icon. They don't count as mentions elsewhere.
- **Nesting.** A social reply can sit under any comment on the post, including another social reply. Your theme's comment threading renders it.
- **No Reply link** on cards from elsewhere. Replying happens on the original network.

## Requirements

- WordPress 6.5+ (6.9+ for the abilities below)
- PHP 7.4+
- A block theme whose single-post template uses the **Comments** block (all current default themes do)

## Install

Download the latest release zip (or clone this repo into `wp-content/plugins/social-replies`), then activate **Social Replies** under **Plugins**.

## Adding a reply

1. Open a post in the editor and scroll to the **Social replies** box (in the "Meta Boxes" area under the content).
2. Paste the link to the post or reply and click **Fetch**.
3. Check the fields, then click **Add to this post**. It's live right away.

Leave **Text** empty for a share with no comment; the card then reads "Shared this on Bluesky." (or whichever network).

To change one later, use **Comments → Edit**. A "Social reply" panel there holds the network, original link, handle and photo.

## For agents and connectors (WordPress 6.9+)

The plugin registers abilities with the WordPress Abilities API, so AI agents and connectors can manage social replies. That includes MCP clients that read WordPress abilities, and the WordPress.com connector for sites connected through Jetpack.

| Ability | What it does |
|---|---|
| `social-replies/fetch-link` | Preview what a link fills in. Saves nothing. |
| `social-replies/list-replies` | List the social replies on a post (by `post_id` or `post_url`), with their `parent`. |
| `social-replies/add-reply` | Add a reply from a link. Details are fetched, and anything you pass overrides them. Optional `parent` nests it. Refuses duplicates. |
| `social-replies/update-reply` | Change any field, or move it with `parent` (0 = top level). Prevents loops. |
| `social-replies/remove-reply` | Move it to the trash. Anything nested under it moves up a level so it stays visible. |

All of them require a user who can moderate comments and edit the post. Each is also available over REST at:

```
POST /wp-json/wp-abilities/v1/abilities/social-replies/<name>/run
```

Use an application password from your WordPress profile to authenticate.

## Styling

The cards are your theme's own comment blocks, so they already match your theme. The plugin adds only a few neutral rules. Every one is wrapped in `:where()`, so any rule in your theme takes priority. Classes you can style:

| Class | What |
|---|---|
| `li.social-reply` | every card from elsewhere |
| `li.social-reply--reddit`, `--bluesky`, `--mastodon`, `--hackernews`, `--threads`, `--x`, `--youtube`, `--linkedin`, `--facebook`, `--instagram`, `--tumblr`, `--other` | social replies, by network |
| `li.social-reply--web` | pingbacks from other sites |
| `li.social-reply--self` | pingbacks from your own site |
| `li.social-reply--share` | a share with no text |
| `.social-reply__handle` | @handle, u/name or domain after the name |
| `.social-reply__via` | "· via reddit" after the date |
| `.social-reply__view` | the "view on reddit →" line |
| `.social-replies-summary` | the summary line under the comments title |

## Filters

```php
// Let other post types have social replies (default: posts only).
add_filter( 'social_replies_post_types', fn( $types ) => array_merge( $types, [ 'page' ] ) );

// Count pingbacks from an old address (staging copy, previous domain) as this blog.
add_filter( 'social_replies_own_hosts', function ( $hosts ) {
	$hosts[] = 'old-name.example.com';
	return $hosts;
} );

// Image for "from this blog" cards (default: the site icon, or a neutral tile).
add_filter( 'social_replies_self_avatar', fn() => get_theme_file_uri( 'assets/images/me.svg' ) );

// Add a network, or change one. See includes/platforms.php for every option,
// including a fetch callback that fills in details from a link.
add_filter( 'social_replies_platforms', function ( $platforms ) {
	$platforms['lemmy'] = [
		'label'   => 'Lemmy',
		'hosts'   => [ 'lemmy.world' ],
		'profile' => 'https://lemmy.world/u/%s',
	];
	return $platforms;
} );
```

## Good manners

Cards always say where the post came from and link to the original. Quote briefly, and if someone deletes their post, remove the card too.

## Uninstalling

By default, deleting the plugin leaves your data in place: social replies stay under **Comments** (shown as plain comments) and saved photos stay in the Media Library. To remove them as well, tick **Social replies → Delete social replies and their saved photos** under **Settings → Discussion** before deleting the plugin. Pingbacks are never deleted.

## Notes

- Fetch reads public pages and APIs from your server. Some networks (Reddit, X and Threads especially) may answer differently, or not at all, depending on where your site is hosted, and Mastodon servers that only show posts to signed-in users share nothing. When Fetch comes back empty, fill in the fields yourself.
- Classic (non-block) themes aren't supported.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
