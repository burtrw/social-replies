<?php
/**
 * Networks: how to recognize a link, find the author's handle and profile, and
 * read what the network shares publicly about a post.
 *
 * Add or change networks with the social_replies_platforms filter. Each entry:
 *   label    Name shown on cards ("via reddit") and in menus.
 *   hosts    Domains of the network; subdomains match too.
 *   prefix   Shown before the handle: "@" (default), "u/" for Reddit, "" for none.
 *   profile  sprintf pattern for a profile link from the handle, or a callable
 *            ( $handle ) => URL.
 *   handle   Regexes run on "host/path" (host without www., m. or mobile.); the
 *            first capture is the handle. Or a callable ( $url ) => handle.
 *   fetch    Callable ( $url ) => array of any of name, handle, text, date
 *            (site time, Y-m-d\TH:i) and avatar. Leave out when the network
 *            shares nothing public.
 *   fills    What fetch fills in, for help text.
 */

defined( 'ABSPATH' ) || exit;

function social_replies_platforms() {
	$platforms = array(
		'bluesky'    => array(
			'label'   => 'Bluesky',
			'hosts'   => array( 'bsky.app' ),
			'profile' => 'https://bsky.app/profile/%s',
			'handle'  => array( '#^[^/]+/profile/([^/]+)#' ),
			'fetch'   => 'social_replies_fetch_bluesky',
			'fills'   => __( 'name, handle, text, date and photo', 'social-replies' ),
		),
		'facebook'   => array(
			'label'  => 'Facebook',
			'hosts'  => array( 'facebook.com', 'fb.com', 'fb.watch' ),
			'prefix' => '',
		),
		'hackernews' => array(
			'label'   => 'Hacker News',
			'hosts'   => array( 'news.ycombinator.com' ),
			'prefix'  => '',
			'profile' => 'https://news.ycombinator.com/user?id=%s',
			'fetch'   => 'social_replies_fetch_hackernews',
			'fills'   => __( 'name, text and date', 'social-replies' ),
		),
		'instagram'  => array(
			'label'   => 'Instagram',
			'hosts'   => array( 'instagram.com' ),
			'profile' => 'https://www.instagram.com/%s/',
			'handle'  => array( '#^[^/]+/([A-Za-z0-9._]+)/(?:p|reel)/#' ),
		),
		'linkedin'   => array(
			'label'   => 'LinkedIn',
			'hosts'   => array( 'linkedin.com', 'lnkd.in' ),
			'prefix'  => '',
			'profile' => 'https://www.linkedin.com/in/%s',
			'handle'  => array( '#^linkedin\.com/(?:in|posts)/([^/_?]+)#' ),
		),
		'mastodon'   => array(
			'label'   => 'Mastodon',
			'hosts'   => array(), // Any server; recognized by the shape of the link.
			'profile' => 'social_replies_mastodon_profile',
			'handle'  => 'social_replies_mastodon_handle',
			'fetch'   => 'social_replies_fetch_mastodon',
			'fills'   => __( 'name, handle, text, date and photo', 'social-replies' ),
		),
		'reddit'     => array(
			'label'   => 'Reddit',
			'hosts'   => array( 'reddit.com', 'redd.it' ),
			'prefix'  => 'u/',
			'profile' => 'https://www.reddit.com/user/%s',
			'handle'  => array( '#/(?:u|user)/([A-Za-z0-9_-]+)#' ),
			'fetch'   => 'social_replies_fetch_reddit',
			'fills'   => __( 'name, text, date and photo, for posts and comments', 'social-replies' ),
		),
		'threads'    => array(
			'label'   => 'Threads',
			'hosts'   => array( 'threads.com', 'threads.net' ),
			'profile' => 'https://www.threads.com/@%s',
			'handle'  => array( '#^[^/]+/@([^/]+)#' ),
			'fetch'   => 'social_replies_fetch_threads',
			'fills'   => __( 'name, handle, text and photo (no date)', 'social-replies' ),
		),
		'tumblr'     => array(
			'label'   => 'Tumblr',
			'hosts'   => array( 'tumblr.com' ),
			'prefix'  => '',
			'profile' => 'https://www.tumblr.com/%s',
			'handle'  => array( '#^(?!www\.)([a-z0-9-]+)\.tumblr\.com/#i', '#^tumblr\.com/(?!blog/|post/)([a-z0-9-]+)/\d#i' ),
		),
		'x'          => array(
			'label'   => 'X',
			'hosts'   => array( 'x.com', 'twitter.com' ),
			'profile' => 'https://x.com/%s',
			'handle'  => array( '#^[^/]+/([A-Za-z0-9_]+)/status/#' ),
			'fetch'   => 'social_replies_fetch_x',
			'fills'   => __( 'name, handle, text and date', 'social-replies' ),
		),
		'youtube'    => array(
			'label'   => 'YouTube',
			'hosts'   => array( 'youtube.com', 'youtu.be' ),
			'profile' => 'https://www.youtube.com/@%s',
			'handle'  => array( '#^[^/]+/@([^/]+)#' ),
			'fetch'   => 'social_replies_fetch_youtube',
			'fills'   => __( 'channel name, handle and video title (comments: nothing)', 'social-replies' ),
		),
	);
	$platforms = (array) apply_filters( 'social_replies_platforms', $platforms );

	// "Other" is always there, and always last.
	unset( $platforms['other'] );
	$platforms['other'] = array(
		'label'  => __( 'the web', 'social-replies' ),
		'prefix' => '',
	);
	foreach ( $platforms as $key => $platform ) {
		$platforms[ $key ] += array(
			'hosts'   => array(),
			'prefix'  => '@',
			'profile' => '',
			'handle'  => array(),
			'fetch'   => null,
			'fills'   => '',
		);
	}
	return $platforms;
}

function social_replies_platform_label( $platform ) {
	$platforms = social_replies_platforms();
	return isset( $platforms[ $platform ] ) ? $platforms[ $platform ]['label'] : $platforms['other']['label'];
}

/**
 * Label for menus: the network's name, or "Other".
 */
function social_replies_platform_option_label( $key, $platform ) {
	return 'other' === $key ? __( 'Other', 'social-replies' ) : $platform['label'];
}

/**
 * One line per network on what Fetch fills in, for help text.
 */
function social_replies_fetch_summary() {
	$lines = array();
	foreach ( social_replies_platforms() as $platform ) {
		if ( '' !== $platform['fills'] ) {
			$lines[] = $platform['label'] . ': ' . $platform['fills'] . '.';
		}
	}
	$lines[] = __( 'Others: the network and any handle in the link.', 'social-replies' );
	return implode( ' ', $lines );
}

/**
 * A link's host, lowercased, without www., m. or mobile.
 */
function social_replies_url_host( $url ) {
	$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	return preg_replace( '/^(?:www\.|m\.|mobile\.)/', '', $host );
}

/**
 * Does this look like a post on Mastodon (or another server that uses the
 * same links)? https://server/@name/123 or https://server/users/name/statuses/123
 */
function social_replies_is_mastodon_path( $url ) {
	return (bool) preg_match( '#^/(?:@[^/]+/\d+|users/[^/]+/statuses/\d+)/?$#', (string) wp_parse_url( $url, PHP_URL_PATH ) );
}

function social_replies_detect_platform( $url ) {
	$host = social_replies_url_host( $url );
	if ( '' === $host ) {
		return 'other';
	}
	foreach ( social_replies_platforms() as $key => $platform ) {
		foreach ( $platform['hosts'] as $domain ) {
			if ( $host === $domain || substr( $host, -strlen( '.' . $domain ) ) === '.' . $domain ) {
				return $key;
			}
		}
	}
	if ( social_replies_is_mastodon_path( $url ) ) {
		return 'mastodon';
	}
	return 'other';
}

function social_replies_handle_from_url( $url, $platform ) {
	$platforms = social_replies_platforms();
	if ( ! isset( $platforms[ $platform ] ) ) {
		return '';
	}
	$rule = $platforms[ $platform ]['handle'];
	if ( is_array( $rule ) ) {
		$subject = social_replies_url_host( $url ) . (string) wp_parse_url( $url, PHP_URL_PATH );
		foreach ( $rule as $pattern ) {
			if ( preg_match( $pattern, $subject, $m ) ) {
				return $m[1];
			}
		}
		return '';
	}
	return is_callable( $rule ) ? (string) call_user_func( $rule, $url ) : '';
}

function social_replies_profile_url( $platform, $handle ) {
	$platforms = social_replies_platforms();
	if ( '' === $handle || empty( $platforms[ $platform ]['profile'] ) ) {
		return '';
	}
	$profile = $platforms[ $platform ]['profile'];
	if ( is_callable( $profile ) ) {
		return (string) call_user_func( $profile, $handle );
	}
	return sprintf( $profile, rawurlencode( $handle ) );
}

/**
 * The handle as the network writes it: @name, u/name, or just name.
 */
function social_replies_display_handle( $platform, $handle ) {
	if ( '' === $handle ) {
		return '';
	}
	$platforms = social_replies_platforms();
	$prefix    = isset( $platforms[ $platform ] ) ? $platforms[ $platform ]['prefix'] : '';
	return $prefix . $handle;
}

/* -------------------------------------------------------------------------
 * Fetching
 * ---------------------------------------------------------------------- */

/**
 * Read what the network shares publicly about a post. Anything missing is left
 * blank for the author to fill in.
 */
function social_replies_fetch( $url ) {
	$platform  = social_replies_detect_platform( $url );
	$platforms = social_replies_platforms();
	$data      = array(
		'platform' => $platform,
		'url'      => $url,
		'name'     => '',
		'handle'   => '',
		'text'     => '',
		'date'     => '',
		'avatar'   => '',
	);

	$fetch = $platforms[ $platform ]['fetch'];
	if ( $fetch && is_callable( $fetch ) ) {
		$found = call_user_func( $fetch, $url );
		if ( is_array( $found ) ) {
			foreach ( array( 'name', 'handle', 'text', 'date', 'avatar' ) as $key ) {
				if ( isset( $found[ $key ] ) && '' !== trim( (string) $found[ $key ] ) ) {
					$data[ $key ] = trim( (string) $found[ $key ] );
				}
			}
		}
	}

	if ( '' === $data['handle'] ) {
		$data['handle'] = social_replies_handle_from_url( $url, $platform );
	}

	return $data;
}

function social_replies_user_agent() {
	return 'SocialReplies/' . SOCIAL_REPLIES_VERSION . ' (WordPress plugin; +' . home_url( '/' ) . ')';
}

/**
 * GET a URL and decode its JSON, or null.
 */
function social_replies_get_json( $url ) {
	$response = wp_remote_get(
		$url,
		array(
			'timeout'    => 10,
			'user-agent' => social_replies_user_agent(),
			'headers'    => array( 'Accept' => 'application/json' ),
		)
	);
	if ( 200 !== wp_remote_retrieve_response_code( $response ) ) {
		return null;
	}
	$json = json_decode( wp_remote_retrieve_body( $response ), true );
	return is_array( $json ) ? $json : null;
}

/**
 * A timestamp (or date string) as site time, in the form the date field takes.
 */
function social_replies_local_date( $time ) {
	$time = is_numeric( $time ) ? (int) $time : strtotime( (string) $time );
	return $time ? wp_date( 'Y-m-d\TH:i', $time ) : '';
}

/**
 * Post HTML as plain text, keeping paragraph and line breaks.
 */
function social_replies_html_to_text( $html ) {
	$text = preg_replace( '#<br\s*/?>#i', "\n", (string) $html );
	$text = preg_replace( '#</p>\s*<p[^>]*>|<p[^>]*>#i', "\n\n", $text );
	$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	return trim( preg_replace( "/\n{3,}/", "\n\n", $text ) );
}

function social_replies_og_tags( $html ) {
	$tags = array();
	if ( preg_match_all( '#<meta\s+(?:property|name)="([^"]+)"\s+content="([^"]*)"#i', $html, $m, PREG_SET_ORDER ) ) {
		foreach ( $m as $match ) {
			$key = strtolower( $match[1] );
			if ( ! isset( $tags[ $key ] ) ) {
				$tags[ $key ] = html_entity_decode( $match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
		}
	}
	return $tags;
}

/**
 * X: the public oEmbed endpoint gives name, handle, text and date (no photo).
 */
function social_replies_fetch_x( $url ) {
	$json = social_replies_get_json(
		add_query_arg(
			array(
				'url'         => rawurlencode( $url ),
				'omit_script' => 1,
				'dnt'         => 1,
			),
			'https://publish.x.com/oembed'
		)
	);
	if ( ! $json ) {
		return array();
	}
	$html = isset( $json['html'] ) ? $json['html'] : '';
	$data = array( 'name' => isset( $json['author_name'] ) ? $json['author_name'] : '' );
	if ( preg_match( '#<p[^>]*>(.*?)</p>#s', $html, $m ) ) {
		$text = social_replies_html_to_text( $m[1] );
		// Posts end with shortened links (usually back to the blog post itself)
		// and pic.twitter.com image links; drop them from the end.
		$data['text'] = trim( preg_replace( '#(?:\s*(?:https?://t\.co/\S+|pic\.(?:twitter|x)\.com/\S+))+\s*$#u', '', $text ) );
	}
	if ( preg_match( '#\(@([A-Za-z0-9_]+)\)#', $html, $m ) ) {
		$data['handle'] = $m[1];
	}
	if ( preg_match_all( '#<a[^>]*>([^<]+)</a>\s*</blockquote>#', $html, $m ) && ! empty( $m[1] ) ) {
		$time = strtotime( end( $m[1] ) );
		if ( $time ) {
			// Only the day is shared.
			$data['date'] = gmdate( 'Y-m-d', $time ) . 'T12:00';
		}
	}
	return $data;
}

/**
 * Threads: the page's Open Graph tags give name, handle, text and, for text
 * posts, the profile photo. No date.
 */
function social_replies_fetch_threads( $url ) {
	$response = wp_remote_get(
		$url,
		array(
			'timeout'    => 10,
			'user-agent' => 'Mozilla/5.0 (compatible; ' . social_replies_user_agent() . ')',
		)
	);
	if ( 200 !== wp_remote_retrieve_response_code( $response ) ) {
		return array();
	}
	$meta = social_replies_og_tags( wp_remote_retrieve_body( $response ) );
	$data = array();
	// og:title looks like "Name (@handle) on Threads".
	if ( ! empty( $meta['og:title'] ) && preg_match( '#^(.*?)\s*\(@([^)]+)\)#u', $meta['og:title'], $m ) ) {
		$data['name']   = $m[1];
		$data['handle'] = $m[2];
	}
	if ( ! empty( $meta['og:description'] ) ) {
		$data['text'] = $meta['og:description'];
	}
	// For text posts og:image is the profile photo; Instagram's CDN marks
	// profile photos with "-19/" in the path. Media posts show the media.
	if ( ! empty( $meta['og:image'] ) && false !== strpos( $meta['og:image'], '-19/' ) ) {
		$data['avatar'] = $meta['og:image'];
	}
	return $data;
}

/**
 * Bluesky: the public AppView API gives everything.
 * https://bsky.app/profile/{handle or did}/post/{id}
 */
function social_replies_fetch_bluesky( $url ) {
	if ( ! preg_match( '#^/profile/([^/]+)/post/([a-z0-9]+)#i', (string) wp_parse_url( $url, PHP_URL_PATH ), $m ) ) {
		return array();
	}
	$api   = 'https://public.api.bsky.app/xrpc/';
	$actor = rawurldecode( $m[1] );
	if ( 0 !== strpos( $actor, 'did:' ) ) {
		$resolved = social_replies_get_json( $api . 'com.atproto.identity.resolveHandle?handle=' . rawurlencode( $actor ) );
		if ( empty( $resolved['did'] ) ) {
			return array();
		}
		$actor = $resolved['did'];
	}
	$json = social_replies_get_json( $api . 'app.bsky.feed.getPosts?uris=' . rawurlencode( 'at://' . $actor . '/app.bsky.feed.post/' . $m[2] ) );
	if ( empty( $json['posts'][0] ) ) {
		return array();
	}
	$post   = $json['posts'][0];
	$author = isset( $post['author'] ) ? $post['author'] : array();
	return array(
		'name'   => isset( $author['displayName'] ) ? $author['displayName'] : '',
		'handle' => isset( $author['handle'] ) ? $author['handle'] : '',
		'text'   => isset( $post['record']['text'] ) ? $post['record']['text'] : '',
		'date'   => social_replies_local_date( isset( $post['record']['createdAt'] ) ? $post['record']['createdAt'] : ( isset( $post['indexedAt'] ) ? $post['indexedAt'] : '' ) ),
		'avatar' => isset( $author['avatar'] ) ? $author['avatar'] : '',
	);
}

/**
 * Mastodon handles include the server: name@server.
 */
function social_replies_mastodon_handle( $url ) {
	$host = social_replies_url_host( $url );
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	if ( preg_match( '#^/@([^/@]+)(?:@([^/]+))?#', $path, $m ) || preg_match( '#^/users/([^/]+)/#', $path, $m ) ) {
		return $m[1] . '@' . ( ! empty( $m[2] ) ? $m[2] : $host );
	}
	return '';
}

function social_replies_mastodon_profile( $handle ) {
	$parts = explode( '@', ltrim( $handle, '@' ) );
	return 2 === count( $parts ) && '' !== $parts[0] && '' !== $parts[1] ? 'https://' . $parts[1] . '/@' . rawurlencode( $parts[0] ) : '';
}

/**
 * Mastodon: the server's public status API gives everything, unless the server
 * only shows posts to signed-in users.
 */
function social_replies_fetch_mastodon( $url ) {
	$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	if ( '' === $host || ! preg_match( '#/(\d+)/?$#', (string) wp_parse_url( $url, PHP_URL_PATH ), $m ) ) {
		return array();
	}
	$json = social_replies_get_json( 'https://' . $host . '/api/v1/statuses/' . $m[1] );
	if ( empty( $json['account'] ) ) {
		return array();
	}
	$account = $json['account'];
	$acct    = isset( $account['acct'] ) ? $account['acct'] : '';
	if ( '' !== $acct && false === strpos( $acct, '@' ) ) {
		$acct .= '@' . preg_replace( '/^www\./', '', $host );
	}
	$text = social_replies_html_to_text( isset( $json['content'] ) ? $json['content'] : '' );
	if ( ! empty( $json['spoiler_text'] ) ) {
		$text = $json['spoiler_text'] . "\n\n" . $text;
	}
	$avatar = isset( $account['avatar'] ) ? $account['avatar'] : '';
	return array(
		'name'   => ! empty( $account['display_name'] ) ? $account['display_name'] : ( isset( $account['username'] ) ? $account['username'] : '' ),
		'handle' => $acct,
		'text'   => $text,
		'date'   => social_replies_local_date( isset( $json['created_at'] ) ? $json['created_at'] : '' ),
		// Servers use a placeholder image for accounts without a photo.
		'avatar' => false === strpos( $avatar, 'missing.png' ) ? $avatar : '',
	);
}

/**
 * Follow a short or share link (redd.it/…, reddit.com/r/…/s/…) to the full one.
 */
function social_replies_resolve_redirects( $url, $max = 3 ) {
	for ( $i = 0; $i < $max; $i++ ) {
		$response = wp_remote_head(
			$url,
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'user-agent'  => social_replies_user_agent(),
			)
		);
		$code     = (int) wp_remote_retrieve_response_code( $response );
		$location = (string) wp_remote_retrieve_header( $response, 'location' );
		if ( $code < 300 || $code >= 400 || '' === $location ) {
			break;
		}
		$url = 0 === strpos( $location, '/' ) ? 'https://' . wp_parse_url( $url, PHP_URL_HOST ) . $location : $location;
	}
	return $url;
}

/**
 * Reddit: adding .json to a post or comment link gives its public data. Works
 * for posts (title and body) and comments. Reddit has no display names, so the
 * name is u/username.
 */
function social_replies_fetch_reddit( $url ) {
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	if ( 'redd.it' === social_replies_url_host( $url ) || preg_match( '#^/r/[^/]+/s/#', $path ) ) {
		$url  = social_replies_resolve_redirects( $url );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	}
	if ( ! preg_match( '#/comments/[a-z0-9]+#i', $path ) ) {
		return array();
	}
	$json = social_replies_get_json( 'https://www.reddit.com' . untrailingslashit( $path ) . '/.json?raw_json=1&limit=1' );
	if ( empty( $json[0]['data']['children'][0]['data'] ) ) {
		// Reddit refuses .json from some hosts; its oEmbed still names the author.
		$embed  = social_replies_get_json( 'https://www.reddit.com/oembed?url=' . rawurlencode( 'https://www.reddit.com' . $path ) );
		$author = isset( $embed['author_name'] ) ? preg_replace( '#^/?u/#', '', $embed['author_name'] ) : '';
		return '' === $author || '[deleted]' === $author ? array() : array(
			'name'   => 'u/' . $author,
			'handle' => $author,
		);
	}

	// A comment link ends with the comment's ID; it comes first in the replies.
	$item     = $json[0]['data']['children'][0]['data'];
	$last     = basename( untrailingslashit( $path ) );
	$first    = isset( $json[1]['data']['children'][0] ) ? $json[1]['data']['children'][0] : array();
	$is_reply = isset( $first['kind'], $first['data']['id'] ) && 't1' === $first['kind'] && $first['data']['id'] === $last;
	if ( $is_reply ) {
		$item = $first['data'];
		$text = isset( $item['body'] ) ? $item['body'] : '';
	} else {
		$text = trim( ( isset( $item['title'] ) ? $item['title'] : '' ) . "\n\n" . ( isset( $item['selftext'] ) ? $item['selftext'] : '' ) );
	}

	$author = isset( $item['author'] ) ? $item['author'] : '';
	if ( '[deleted]' === $author ) {
		$author = '';
	}
	$data = array(
		'name'   => '' !== $author ? 'u/' . $author : '',
		'handle' => $author,
		'text'   => in_array( $text, array( '[deleted]', '[removed]' ), true ) ? '' : $text,
		'date'   => isset( $item['created_utc'] ) ? social_replies_local_date( $item['created_utc'] ) : '',
	);

	if ( '' !== $author ) {
		$about = social_replies_get_json( 'https://www.reddit.com/user/' . rawurlencode( $author ) . '/about.json?raw_json=1' );
		$icon  = '';
		if ( ! empty( $about['data']['snoovatar_img'] ) ) {
			$icon = $about['data']['snoovatar_img'];
		} elseif ( ! empty( $about['data']['icon_img'] ) ) {
			$icon = $about['data']['icon_img'];
		}
		// Skip Reddit's stock avatars so the network logo shows instead.
		if ( '' !== $icon && false === strpos( $icon, '/avatars/defaults/' ) ) {
			$data['avatar'] = $icon;
		}
	}
	return $data;
}

/**
 * Hacker News: the official API gives the author, text and date.
 * https://news.ycombinator.com/item?id=123
 */
function social_replies_fetch_hackernews( $url ) {
	parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
	if ( empty( $query['id'] ) || ! ctype_digit( (string) $query['id'] ) ) {
		return array();
	}
	$item = social_replies_get_json( 'https://hacker-news.firebaseio.com/v0/item/' . $query['id'] . '.json' );
	if ( ! $item || ! empty( $item['deleted'] ) ) {
		return array();
	}
	$text = social_replies_html_to_text( isset( $item['text'] ) ? $item['text'] : '' );
	if ( ! empty( $item['title'] ) ) {
		$text = trim( $item['title'] . "\n\n" . $text );
	}
	$by = isset( $item['by'] ) ? $item['by'] : '';
	return array(
		'name'   => $by,
		'handle' => $by,
		'text'   => $text,
		'date'   => isset( $item['time'] ) ? social_replies_local_date( $item['time'] ) : '',
	);
}

/**
 * YouTube: oEmbed gives the channel and title of a video. Comment links
 * (…&lc=…) share nothing about the comment, so nothing is filled in for them.
 */
function social_replies_fetch_youtube( $url ) {
	parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
	if ( ! empty( $query['lc'] ) ) {
		return array();
	}
	$json = social_replies_get_json( 'https://www.youtube.com/oembed?format=json&url=' . rawurlencode( $url ) );
	if ( ! $json ) {
		return array();
	}
	$handle = '';
	if ( ! empty( $json['author_url'] ) && preg_match( '#/@([^/?]+)#', $json['author_url'], $m ) ) {
		$handle = rawurldecode( $m[1] );
	}
	return array(
		'name'   => isset( $json['author_name'] ) ? $json['author_name'] : '',
		'handle' => $handle,
		'text'   => isset( $json['title'] ) ? $json['title'] : '',
	);
}
