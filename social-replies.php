<?php
/**
 * Plugin Name:       Social Replies
 * Plugin URI:        https://github.com/burtrw/social-replies
 * Description:       Show posts and replies from X, Threads and other networks that link to a blog post, and pingbacks from other sites, as labeled comments that link back to the original. For block themes.
 * Version:           0.6.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            Ronnie Burt
 * Author URI:        https://ronnieburt.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       social-replies
 * Domain Path:       /languages
 * Update URI:        https://github.com/burtrw/social-replies
 *
 * Each social post is stored as a real comment with comment_type "social", so it
 * counts toward the comment total and can be moderated, edited or trashed under
 * Comments. Extra details live in comment meta:
 *   _social_reply_platform    x | threads | bluesky | mastodon | linkedin | other
 *   _social_reply_source_url  link to the original post
 *   _social_reply_handle      the author's @handle, without the @
 *   _social_reply_avatar      photo URL (copied into the Media Library)
 *   _social_reply_avatar_id   attachment ID of that copy
 */

defined( 'ABSPATH' ) || exit;

const SOCIAL_REPLIES_TYPE    = 'social';
const SOCIAL_REPLIES_VERSION = '0.6.0';
const SOCIAL_REPLIES_FILE    = __FILE__;

add_action(
	'init',
	function () {
		load_plugin_textdomain( 'social-replies', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	}
);

/**
 * One-time upgrade from the plugin's earlier name (RB Social Replies): rename
 * its stored fields so existing replies, photos and settings carry over.
 */
add_action(
	'init',
	function () {
		if ( (int) get_option( 'social_replies_schema', 0 ) >= 1 ) {
			return;
		}
		global $wpdb;
		foreach ( array( 'platform', 'source_url', 'handle', 'avatar', 'avatar_id' ) as $key ) {
			$wpdb->update( $wpdb->commentmeta, array( 'meta_key' => '_social_reply_' . $key ), array( 'meta_key' => '_rb_' . $key ) ); // phpcs:ignore WordPress.DB
		}
		$wpdb->update( $wpdb->postmeta, array( 'meta_key' => '_social_reply_photo' ), array( 'meta_key' => '_rb_social_photo' ) ); // phpcs:ignore WordPress.DB
		$old = get_option( 'rb_social_delete_on_uninstall', null );
		if ( null !== $old ) {
			update_option( 'social_replies_delete_on_uninstall', (bool) $old );
			delete_option( 'rb_social_delete_on_uninstall' );
		}
		wp_cache_flush_group( 'comment' );
		update_option( 'social_replies_schema', 1 );
	},
	1
);

/**
 * Post types that can have social replies. Filter with social_replies_post_types.
 */
function social_replies_post_types() {
	return (array) apply_filters( 'social_replies_post_types', array( 'post' ) );
}

// Abilities for agents and connectors (WordPress 6.9+).
if ( function_exists( 'wp_register_ability' ) ) {
	require_once __DIR__ . '/includes/abilities.php';
}

/* -------------------------------------------------------------------------
 * Platforms
 * ---------------------------------------------------------------------- */

function social_replies_platforms() {
	return array(
		'x'        => array( 'label' => 'X', 'profile' => 'https://x.com/%s' ),
		'threads'  => array( 'label' => 'Threads', 'profile' => 'https://www.threads.com/@%s' ),
		'bluesky'  => array( 'label' => 'Bluesky', 'profile' => 'https://bsky.app/profile/%s' ),
		'mastodon' => array( 'label' => 'Mastodon', 'profile' => '' ),
		'linkedin' => array( 'label' => 'LinkedIn', 'profile' => '' ),
		'other'    => array( 'label' => __( 'the web', 'social-replies' ), 'profile' => '' ),
	);
}

function social_replies_platform_label( $platform ) {
	$platforms = social_replies_platforms();
	return isset( $platforms[ $platform ] ) ? $platforms[ $platform ]['label'] : $platforms['other']['label'];
}

function social_replies_detect_platform( $url ) {
	$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	$host = preg_replace( '/^(www\.|mobile\.)/', '', $host );
	if ( in_array( $host, array( 'x.com', 'twitter.com' ), true ) ) {
		return 'x';
	}
	if ( in_array( $host, array( 'threads.com', 'threads.net' ), true ) ) {
		return 'threads';
	}
	if ( 'bsky.app' === $host ) {
		return 'bluesky';
	}
	if ( 'linkedin.com' === $host ) {
		return 'linkedin';
	}
	if ( preg_match( '#/@[^/]+/\d+#', (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) {
		return 'mastodon';
	}
	return 'other';
}

/* -------------------------------------------------------------------------
 * Fetching details from a link
 * ---------------------------------------------------------------------- */

/**
 * Read what the network shares publicly about a post. Anything missing is left
 * blank for the author to fill in. X gives name, handle, text and date; Threads
 * gives name, handle, text and profile photo (no date).
 */
function social_replies_fetch( $url ) {
	$platform = social_replies_detect_platform( $url );
	$data     = array(
		'platform' => $platform,
		'url'      => $url,
		'name'     => '',
		'handle'   => '',
		'text'     => '',
		'date'     => '',
		'avatar'   => '',
	);

	if ( 'x' === $platform ) {
		$response = wp_remote_get(
			add_query_arg(
				array(
					'url'          => rawurlencode( $url ),
					'omit_script'  => 1,
					'dnt'          => 1,
				),
				'https://publish.x.com/oembed'
			),
			array( 'timeout' => 10 )
		);
		if ( 200 === wp_remote_retrieve_response_code( $response ) ) {
			$json = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( is_array( $json ) ) {
				$html         = isset( $json['html'] ) ? $json['html'] : '';
				$data['name'] = isset( $json['author_name'] ) ? $json['author_name'] : '';
				if ( preg_match( '#<p[^>]*>(.*?)</p>#s', $html, $m ) ) {
					$text         = preg_replace( '#<br\s*/?>#i', "\n", $m[1] );
					$text = trim( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' ) );
					// X ends posts with shortened links (usually back to the blog post
					// itself) and pic.twitter.com image links; drop them from the end.
					$data['text'] = trim( preg_replace( '#(?:\s*(?:https?://t\.co/\S+|pic\.(?:twitter|x)\.com/\S+))+\s*$#u', '', $text ) );
				}
				if ( preg_match( '#\(@([A-Za-z0-9_]+)\)#', $html, $m ) ) {
					$data['handle'] = $m[1];
				}
				if ( preg_match_all( '#<a[^>]*>([^<]+)</a>\s*</blockquote>#', $html, $m ) && ! empty( $m[1] ) ) {
					$time = strtotime( end( $m[1] ) );
					if ( $time ) {
						$data['date'] = gmdate( 'Y-m-d', $time ) . 'T12:00';
					}
				}
			}
		}
	} elseif ( 'threads' === $platform ) {
		$response = wp_remote_get(
			$url,
			array(
				'timeout'    => 10,
				'user-agent' => 'Mozilla/5.0 (compatible; SocialReplies/' . SOCIAL_REPLIES_VERSION . '; +' . home_url( '/' ) . ')',
			)
		);
		if ( 200 === wp_remote_retrieve_response_code( $response ) ) {
			$meta = social_replies_og_tags( wp_remote_retrieve_body( $response ) );
			// og:title looks like "Name (@handle) on Threads".
			if ( ! empty( $meta['og:title'] ) && preg_match( '#^(.*?)\s*\(@([^)]+)\)#u', $meta['og:title'], $m ) ) {
				$data['name']   = trim( $m[1] );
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
		}
	}

	if ( '' === $data['handle'] ) {
		$data['handle'] = social_replies_handle_from_url( $url, $platform );
	}

	return $data;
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

function social_replies_handle_from_url( $url, $platform ) {
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	if ( 'x' === $platform && preg_match( '#^/([A-Za-z0-9_]+)/status/#', $path, $m ) ) {
		return $m[1];
	}
	if ( in_array( $platform, array( 'threads', 'mastodon' ), true ) && preg_match( '#^/@([^/]+)#', $path, $m ) ) {
		return $m[1];
	}
	if ( 'bluesky' === $platform && preg_match( '#^/profile/([^/]+)#', $path, $m ) ) {
		return $m[1];
	}
	return '';
}

/**
 * Threads photo links are signed and expire, so keep a copy in the Media
 * Library, attached to the post. Returns the copy's URL and attachment ID, or
 * the URL unchanged when it is already on this site (or empty when the copy fails).
 *
 * @return array{url:string,id:int}
 */
function social_replies_store_avatar( $remote_url, $post_id = 0, $title = '' ) {
	$none = array(
		'url' => '',
		'id'  => 0,
	);
	if ( '' === $remote_url ) {
		return $none;
	}
	$home_host = wp_parse_url( home_url(), PHP_URL_HOST );
	if ( wp_parse_url( $remote_url, PHP_URL_HOST ) === $home_host ) {
		return array(
			'url' => $remote_url,
			'id'  => (int) attachment_url_to_postid( $remote_url ),
		);
	}
	$response = wp_remote_get( $remote_url, array( 'timeout' => 10 ) );
	$type     = (string) wp_remote_retrieve_header( $response, 'content-type' );
	$body     = wp_remote_retrieve_body( $response );
	if ( 200 !== wp_remote_retrieve_response_code( $response ) || '' === $body || 0 !== strpos( $type, 'image/' ) || strlen( $body ) > 2 * MB_IN_BYTES ) {
		return $none;
	}

	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';

	$ext = ( false !== strpos( $type, 'png' ) ) ? 'png' : ( ( false !== strpos( $type, 'webp' ) ) ? 'webp' : 'jpg' );
	$tmp = wp_tempnam( 'social-replies' );
	if ( ! $tmp || false === file_put_contents( $tmp, $body ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
		return $none;
	}
	$id = media_handle_sideload(
		array(
			'name'     => 'social-photo-' . substr( md5( $remote_url ), 0, 12 ) . '.' . $ext,
			'tmp_name' => $tmp,
		),
		(int) $post_id,
		'' !== $title ? $title : __( 'Social reply photo', 'social-replies' )
	);
	if ( is_wp_error( $id ) ) {
		@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		return $none;
	}
	update_post_meta( $id, '_social_reply_photo', 1 );
	return array(
		'url' => (string) wp_get_attachment_url( $id ),
		'id'  => (int) $id,
	);
}

/**
 * Save a photo for a social reply (copying it in) and remember the copy.
 */
function social_replies_set_avatar( $comment_id, $remote_url ) {
	$comment = get_comment( $comment_id );
	$title   = $comment ? sprintf( /* translators: %s: name of the person */ __( 'Photo: %s', 'social-replies' ), $comment->comment_author ) : '';
	$photo   = '' === $remote_url ? array( 'url' => '', 'id' => 0 ) : social_replies_store_avatar( $remote_url, $comment ? $comment->comment_post_ID : 0, $title );
	update_comment_meta( $comment_id, '_social_reply_avatar', esc_url_raw( $photo['url'] ) );
	update_comment_meta( $comment_id, '_social_reply_avatar_id', (int) $photo['id'] );
	return $photo['url'];
}

/* -------------------------------------------------------------------------
 * Saving
 * ---------------------------------------------------------------------- */

function social_replies_meta( $comment, $key ) {
	return (string) get_comment_meta( is_object( $comment ) ? $comment->comment_ID : $comment, '_social_reply_' . $key, true );
}

function social_replies_is_social( $comment ) {
	$comment = get_comment( $comment );
	return $comment && SOCIAL_REPLIES_TYPE === $comment->comment_type;
}

function social_replies_profile_url( $platform, $handle ) {
	$platforms = social_replies_platforms();
	if ( '' === $handle || empty( $platforms[ $platform ]['profile'] ) ) {
		return '';
	}
	return sprintf( $platforms[ $platform ]['profile'], rawurlencode( $handle ) );
}

/**
 * Check a parent comment for a social reply. 0 means top level.
 * The parent must be on the same post, not in the trash or spam, and (when
 * moving an existing reply) not the reply itself or one nested under it.
 *
 * @return int|WP_Error The parent ID.
 */
function social_replies_check_parent( $post_id, $parent_id, $comment_id = 0 ) {
	$parent_id = (int) $parent_id;
	if ( 0 === $parent_id ) {
		return 0;
	}
	$parent = get_comment( $parent_id );
	if ( ! $parent || (int) $parent->comment_post_ID !== (int) $post_id ) {
		/* translators: %d: comment ID */
		return new WP_Error( 'social_replies_parent', sprintf( __( 'Comment %d is not on this post.', 'social-replies' ), $parent_id ) );
	}
	if ( in_array( $parent->comment_approved, array( 'trash', 'spam', 'post-trashed' ), true ) ) {
		/* translators: %d: comment ID */
		return new WP_Error( 'social_replies_parent', sprintf( __( 'Comment %d is in the trash or marked as spam.', 'social-replies' ), $parent_id ) );
	}
	if ( $comment_id ) {
		// Walk up from the new parent; finding the reply itself would make a loop.
		$check = $parent;
		while ( $check ) {
			if ( (int) $check->comment_ID === (int) $comment_id ) {
				return new WP_Error( 'social_replies_parent', __( 'A reply cannot be nested under itself or under one of its own replies.', 'social-replies' ) );
			}
			$check = $check->comment_parent ? get_comment( $check->comment_parent ) : null;
		}
	}
	return $parent_id;
}

/**
 * @return int|WP_Error New comment ID.
 */
function social_replies_add( $post_id, $fields ) {
	$url = esc_url_raw( trim( (string) $fields['url'] ) );
	if ( '' === $url ) {
		return new WP_Error( 'social_replies_url', __( 'Add the link to the post first.', 'social-replies' ) );
	}
	$platform = sanitize_key( $fields['platform'] );
	if ( ! array_key_exists( $platform, social_replies_platforms() ) ) {
		$platform = social_replies_detect_platform( $url );
	}
	$handle = ltrim( sanitize_text_field( $fields['handle'] ), '@' );
	$name   = sanitize_text_field( $fields['name'] );
	if ( '' === $name ) {
		$name = '' !== $handle ? '@' . $handle : social_replies_platform_label( $platform );
	}

	$local = current_time( 'timestamp' );
	if ( ! empty( $fields['date'] ) ) {
		$parsed = strtotime( $fields['date'] );
		if ( $parsed ) {
			$local = $parsed;
		}
	}
	$date     = gmdate( 'Y-m-d H:i:s', $local );
	$date_gmt = get_gmt_from_date( $date );

	$parent = social_replies_check_parent( $post_id, isset( $fields['parent'] ) ? $fields['parent'] : 0 );
	if ( is_wp_error( $parent ) ) {
		return $parent;
	}

	$comment_id = wp_insert_comment(
		array(
			'comment_post_ID'      => (int) $post_id,
			'comment_parent'       => $parent,
			'comment_author'       => $name,
			'comment_author_email' => '',
			'comment_author_url'   => social_replies_profile_url( $platform, $handle ),
			'comment_content'      => sanitize_textarea_field( $fields['text'] ),
			'comment_type'         => SOCIAL_REPLIES_TYPE,
			'comment_approved'     => 1,
			'comment_date'         => $date,
			'comment_date_gmt'     => $date_gmt,
			'user_id'              => 0,
			'comment_meta'         => array(
				'_social_reply_platform'   => $platform,
				'_social_reply_source_url' => $url,
				'_social_reply_handle'     => $handle,
			),
		)
	);
	if ( ! $comment_id ) {
		return new WP_Error( 'social_replies_save', __( 'Could not save this reply.', 'social-replies' ) );
	}
	if ( ! empty( $fields['avatar'] ) ) {
		social_replies_set_avatar( $comment_id, esc_url_raw( (string) $fields['avatar'] ) );
	}
	return (int) $comment_id;
}

/* -------------------------------------------------------------------------
 * Admin: "Social replies" box on the post edit screen
 * ---------------------------------------------------------------------- */

add_action(
	'add_meta_boxes',
	function () {
		add_meta_box( 'social-replies', __( 'Social replies', 'social-replies' ), 'social_replies_render_box', social_replies_post_types(), 'normal', 'default' );
	}
);

function social_replies_render_list( $post_id ) {
	$replies = get_comments(
		array(
			'post_id' => $post_id,
			'type'    => SOCIAL_REPLIES_TYPE,
			'status'  => 'all',
			'orderby' => 'comment_date_gmt',
			'order'   => 'ASC',
		)
	);
	if ( ! $replies ) {
		return '<p class="social-replies-admin__empty">' . esc_html__( 'None yet.', 'social-replies' ) . '</p>';
	}
	$out = '<ul class="social-replies-admin__list">';
	foreach ( $replies as $reply ) {
		$handle = social_replies_meta( $reply, 'handle' );
		$out   .= sprintf(
			'<li><strong>%1$s</strong>%2$s <span class="social-replies-admin__meta">%3$s · %4$s%5$s</span><br><span class="social-replies-admin__text">%6$s</span><br><a href="%7$s" target="_blank" rel="noopener">%8$s</a> · <a href="%9$s">%10$s</a> · <button type="button" class="button-link social-replies-admin__remove" data-id="%11$d">%12$s</button></li>',
			esc_html( $reply->comment_author ),
			( $handle ? ' <span class="social-replies-admin__meta">@' . esc_html( $handle ) . '</span>' : '' ) . ( $reply->comment_parent ? ' <span class="social-replies-admin__meta">↳ ' . esc_html( sprintf( __( 'reply to %s', 'social-replies' ), get_comment_author( $reply->comment_parent ) ) ) . '</span>' : '' ),
			esc_html( social_replies_platform_label( social_replies_meta( $reply, 'platform' ) ) ),
			esc_html( mysql2date( get_option( 'date_format' ), $reply->comment_date ) ),
			'1' === (string) $reply->comment_approved ? '' : ' · ' . esc_html__( 'not approved', 'social-replies' ),
			esc_html( '' !== $reply->comment_content ? wp_trim_words( $reply->comment_content, 24 ) : __( '(shared, no text)', 'social-replies' ) ),
			esc_url( social_replies_meta( $reply, 'source_url' ) ),
			esc_html__( 'Open original', 'social-replies' ),
			esc_url( admin_url( 'comment.php?action=editcomment&c=' . $reply->comment_ID ) ),
			esc_html__( 'Edit', 'social-replies' ),
			(int) $reply->comment_ID,
			esc_html__( 'Move to trash', 'social-replies' )
		);
	}
	return $out . '</ul>';
}

function social_replies_render_box( $post ) {
	$platforms = social_replies_platforms();
	?>
	<div class="social-replies-admin" data-post="<?php echo (int) $post->ID; ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'social_replies_' . $post->ID ) ); ?>">
		<div class="social-replies-admin__current"><?php echo social_replies_render_list( $post->ID ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above. ?></div>

		<h4><?php esc_html_e( 'Add a reply', 'social-replies' ); ?></h4>
		<p class="description"><?php esc_html_e( 'Paste the link to a post or reply on X, Threads or elsewhere, then Fetch. X fills in name, handle, text and date; Threads fills in name, handle, text and photo. Check everything before adding.', 'social-replies' ); ?></p>

		<div class="social-replies-admin__row">
			<input type="url" class="widefat" data-field="url" placeholder="https://x.com/…/status/…">
			<button type="button" class="button social-replies-admin__fetch"><?php esc_html_e( 'Fetch', 'social-replies' ); ?></button>
		</div>

		<div class="social-replies-admin__grid">
			<label><?php esc_html_e( 'Network', 'social-replies' ); ?>
				<select data-field="platform">
					<?php foreach ( $platforms as $key => $platform ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( 'other' === $key ? __( 'Other', 'social-replies' ) : $platform['label'] ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label><?php esc_html_e( 'Name', 'social-replies' ); ?><input type="text" data-field="name"></label>
			<label><?php esc_html_e( 'Handle', 'social-replies' ); ?><input type="text" data-field="handle" placeholder="<?php esc_attr_e( 'without the @', 'social-replies' ); ?>"></label>
			<label><?php esc_html_e( 'Posted', 'social-replies' ); ?><input type="datetime-local" data-field="date"></label>
		</div>
		<label class="social-replies-admin__full"><?php esc_html_e( 'Text (leave empty for a share with no comment)', 'social-replies' ); ?>
			<textarea data-field="text" rows="3" class="widefat"></textarea>
		</label>
		<label class="social-replies-admin__full"><?php esc_html_e( 'Photo URL (optional; the network logo is shown without one)', 'social-replies' ); ?>
			<input type="url" data-field="avatar" class="widefat">
		</label>

		<p>
			<button type="button" class="button button-primary social-replies-admin__add"><?php esc_html_e( 'Add to this post', 'social-replies' ); ?></button>
			<span class="social-replies-admin__status" role="status"></span>
		</p>
	</div>
	<?php
}

add_action(
	'admin_enqueue_scripts',
	function ( $hook ) {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) || ! in_array( get_current_screen()->post_type, social_replies_post_types(), true ) ) {
			return;
		}
		$base = plugin_dir_url( __FILE__ ) . 'assets/';
		wp_enqueue_style( 'social-replies-admin', $base . 'admin.css', array(), SOCIAL_REPLIES_VERSION );
		wp_enqueue_script( 'social-replies-admin', $base . 'admin.js', array(), SOCIAL_REPLIES_VERSION, true );
		wp_localize_script(
			'social-replies-admin',
			'socialReplies',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'i18n'    => array(
					'fetching' => __( 'Fetching…', 'social-replies' ),
					'fetched'  => __( 'Filled in what the network shares. Check it, then add.', 'social-replies' ),
					'nothing'  => __( "Couldn't read that link. Fill in the fields yourself.", 'social-replies' ),
					'saving'   => __( 'Adding…', 'social-replies' ),
					'saved'    => __( 'Added.', 'social-replies' ),
					'confirm'  => __( 'Move this reply to the trash?', 'social-replies' ),
				),
			)
		);
	}
);

function social_replies_ajax_guard() {
	$post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
	if ( ! $post_id || ! check_ajax_referer( 'social_replies_' . $post_id, 'nonce', false ) || ! current_user_can( 'edit_post', $post_id ) || ! current_user_can( 'moderate_comments' ) ) {
		wp_send_json_error( array( 'message' => __( 'Not allowed.', 'social-replies' ) ), 403 );
	}
	return $post_id;
}

add_action(
	'wp_ajax_social_reply_social_fetch',
	function () {
		social_replies_ajax_guard();
		$url = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : '';
		if ( '' === $url ) {
			wp_send_json_error( array( 'message' => __( 'Add a link first.', 'social-replies' ) ) );
		}
		wp_send_json_success( social_replies_fetch( $url ) );
	}
);

add_action(
	'wp_ajax_social_reply_social_add',
	function () {
		$post_id = social_replies_ajax_guard();
		$fields  = array();
		foreach ( array( 'url', 'platform', 'name', 'handle', 'text', 'date', 'avatar' ) as $key ) {
			$fields[ $key ] = isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : ''; // phpcs:ignore -- sanitized in social_replies_add().
		}
		$result = social_replies_add( $post_id, $fields );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		wp_send_json_success( array( 'list' => social_replies_render_list( $post_id ) ) );
	}
);

add_action(
	'wp_ajax_social_reply_social_remove',
	function () {
		$post_id    = social_replies_ajax_guard();
		$comment_id = isset( $_POST['comment_id'] ) ? (int) $_POST['comment_id'] : 0;
		$comment    = get_comment( $comment_id );
		if ( ! $comment || (int) $comment->comment_post_ID !== $post_id || ! social_replies_is_social( $comment ) ) {
			wp_send_json_error( array( 'message' => __( 'Reply not found.', 'social-replies' ) ) );
		}
		wp_trash_comment( $comment_id );
		wp_send_json_success( array( 'list' => social_replies_render_list( $post_id ) ) );
	}
);

/* -------------------------------------------------------------------------
 * Settings > Discussion: what happens on uninstall
 * ---------------------------------------------------------------------- */

add_action(
	'admin_init',
	function () {
		register_setting(
			'discussion',
			'social_replies_delete_on_uninstall',
			array(
				'type'              => 'boolean',
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
			)
		);
		add_settings_field(
			'social_replies_delete_on_uninstall',
			__( 'Social replies', 'social-replies' ),
			function () {
				printf(
					'<label><input type="checkbox" name="social_replies_delete_on_uninstall" value="1" %1$s> %2$s</label><p class="description">%3$s</p>',
					checked( get_option( 'social_replies_delete_on_uninstall' ), true, false ),
					esc_html__( 'Delete social replies and their saved photos when the Social Replies plugin is deleted', 'social-replies' ),
					esc_html__( 'Left unticked, they stay in Comments (shown as plain comments) and the photos stay in the Media Library. Pingbacks are never deleted.', 'social-replies' )
				);
			},
			'discussion',
			'default'
		);
	}
);

/* -------------------------------------------------------------------------
 * Admin: extra fields on Comments > Edit for social replies
 * ---------------------------------------------------------------------- */

add_action(
	'add_meta_boxes_comment',
	function ( $comment ) {
		if ( social_replies_is_social( $comment ) ) {
			add_meta_box( 'social-replies-reply', __( 'Social reply', 'social-replies' ), 'social_replies_render_comment_box', 'comment', 'normal' );
		}
	}
);

function social_replies_render_comment_box( $comment ) {
	wp_nonce_field( 'social_replies_comment_' . $comment->comment_ID, 'social_replies_comment_nonce' );
	$platform = social_replies_meta( $comment, 'platform' );
	?>
	<table class="form-table" role="presentation">
		<tr><th><label for="social_replies_platform"><?php esc_html_e( 'Network', 'social-replies' ); ?></label></th><td>
			<select id="social_replies_platform" name="social_replies_platform">
				<?php foreach ( social_replies_platforms() as $key => $p ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $platform, $key ); ?>><?php echo esc_html( 'other' === $key ? __( 'Other', 'social-replies' ) : $p['label'] ); ?></option>
				<?php endforeach; ?>
			</select></td></tr>
		<tr><th><label for="social_replies_source_url"><?php esc_html_e( 'Original post', 'social-replies' ); ?></label></th><td><input type="url" class="widefat" id="social_replies_source_url" name="social_replies_source_url" value="<?php echo esc_attr( social_replies_meta( $comment, 'source_url' ) ); ?>"></td></tr>
		<tr><th><label for="social_replies_handle"><?php esc_html_e( 'Handle', 'social-replies' ); ?></label></th><td><input type="text" id="social_replies_handle" name="social_replies_handle" value="<?php echo esc_attr( social_replies_meta( $comment, 'handle' ) ); ?>"></td></tr>
		<tr><th><label for="social_replies_avatar"><?php esc_html_e( 'Photo URL', 'social-replies' ); ?></label></th><td><input type="url" class="widefat" id="social_replies_avatar" name="social_replies_avatar" value="<?php echo esc_attr( social_replies_meta( $comment, 'avatar' ) ); ?>"></td></tr>
	</table>
	<?php
}

add_action(
	'edit_comment',
	function ( $comment_id ) {
		if ( ! isset( $_POST['social_replies_comment_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['social_replies_comment_nonce'] ) ), 'social_replies_comment_' . $comment_id ) || ! current_user_can( 'edit_comment', $comment_id ) ) {
			return;
		}
		$platform = isset( $_POST['social_replies_platform'] ) ? sanitize_key( $_POST['social_replies_platform'] ) : 'other';
		$handle   = isset( $_POST['social_replies_handle'] ) ? ltrim( sanitize_text_field( wp_unslash( $_POST['social_replies_handle'] ) ), '@' ) : '';
		update_comment_meta( $comment_id, '_social_reply_platform', array_key_exists( $platform, social_replies_platforms() ) ? $platform : 'other' );
		update_comment_meta( $comment_id, '_social_reply_handle', $handle );
		update_comment_meta( $comment_id, '_social_reply_source_url', isset( $_POST['social_replies_source_url'] ) ? esc_url_raw( wp_unslash( $_POST['social_replies_source_url'] ) ) : '' );
		$avatar = isset( $_POST['social_replies_avatar'] ) ? esc_url_raw( wp_unslash( $_POST['social_replies_avatar'] ) ) : '';
		if ( $avatar !== social_replies_meta( $comment_id, 'avatar' ) ) {
			social_replies_set_avatar( $comment_id, $avatar );
		}
	}
);

/* -------------------------------------------------------------------------
 * Front end: how social replies and pingbacks render in the comment template
 * ---------------------------------------------------------------------- */

// A few neutral styles, loaded only where a Comments block renders. Every rule
// is wrapped in :where(), so any theme style takes priority.
add_action(
	'init',
	function () {
		wp_enqueue_block_style(
			'core/comments',
			array(
				'handle' => 'social-replies',
				'src'    => plugins_url( 'assets/front.css', SOCIAL_REPLIES_FILE ),
				'path'   => plugin_dir_path( SOCIAL_REPLIES_FILE ) . 'assets/front.css',
				'ver'    => SOCIAL_REPLIES_VERSION,
			)
		);
	}
);

/**
 * Is a link on this blog? Matches the site's own address; add old addresses
 * (a staging copy, a previous domain) with the social_replies_own_hosts filter so
 * pingbacks from them count as "from this blog".
 */
function social_replies_is_own_link( $url ) {
	$strip = function ( $host ) {
		return preg_replace( '/^www\./', '', strtolower( (string) $host ) );
	};
	$host = $strip( wp_parse_url( $url, PHP_URL_HOST ) );
	if ( '' === $host ) {
		return false;
	}
	$own = array( wp_parse_url( home_url(), PHP_URL_HOST ), wp_parse_url( site_url(), PHP_URL_HOST ) );
	$own = array_map( $strip, (array) apply_filters( 'social_replies_own_hosts', $own ) );
	return in_array( $host, $own, true );
}

/**
 * Image for "from this blog" cards: the site icon, or a neutral tile.
 * Filter with social_replies_self_avatar.
 */
function social_replies_self_avatar() {
	$icon = get_site_icon_url( 112 );
	$url  = $icon ? $icon : plugins_url( 'assets/avatars/self.svg', SOCIAL_REPLIES_FILE ) . '?ver=' . SOCIAL_REPLIES_VERSION;
	return (string) apply_filters( 'social_replies_self_avatar', $url );
}

/**
 * How to show a comment that came from somewhere else, or null for a regular
 * comment. kind is "social" (added by this plugin), "web" (a pingback or
 * trackback from another site) or "self" (one of this blog's posts linking here).
 */
function social_replies_card( $comment ) {
	$comment = get_comment( $comment );
	if ( ! $comment ) {
		return null;
	}
	$base = plugin_dir_url( __FILE__ ) . 'assets/avatars/';
	$ver  = '?ver=' . SOCIAL_REPLIES_VERSION;

	if ( SOCIAL_REPLIES_TYPE === $comment->comment_type ) {
		$platform = social_replies_meta( $comment, 'platform' );
		if ( ! array_key_exists( $platform, social_replies_platforms() ) ) {
			$platform = 'other';
		}
		$label  = strtolower( social_replies_platform_label( $platform ) );
		$handle = social_replies_meta( $comment, 'handle' );
		$avatar = social_replies_meta( $comment, 'avatar' );
		return array(
			'kind'     => 'social',
			'modifier' => $platform,
			'name'     => $comment->comment_author,
			'sub'      => '' !== $handle ? '@' . $handle : '',
			/* translators: %s: network name, e.g. x */
			'via'      => sprintf( __( 'via %s', 'social-replies' ), $label ),
			'source'   => social_replies_meta( $comment, 'source_url' ),
			/* translators: %s: network name, e.g. x */
			'view'     => sprintf( __( 'view on %s →', 'social-replies' ), $label ),
			'avatar'   => '' !== $avatar ? $avatar : $base . $platform . '.svg' . $ver,
			'counts'   => true,
		);
	}

	if ( in_array( $comment->comment_type, array( 'pingback', 'trackback' ), true ) ) {
		$source = $comment->comment_author_url;
		$name   = html_entity_decode( $comment->comment_author, ENT_QUOTES, 'UTF-8' );
		if ( social_replies_is_own_link( $source ) ) {
			// Links from an old address: point them at the current site.
			$parts = wp_parse_url( $source );
			$path  = ( isset( $parts['path'] ) ? $parts['path'] : '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
			$site  = html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' );
			$name  = preg_replace( '/\s+[–—-]\s+' . preg_quote( $site, '/' ) . '$/u', '', $name );
			return array(
				'kind'     => 'self',
				'modifier' => 'self',
				'name'     => $name,
				'sub'      => '',
				'via'      => __( 'from this blog', 'social-replies' ),
				'source'   => home_url( $path ),
				'view'     => __( 'read the post →', 'social-replies' ),
				'avatar'   => social_replies_self_avatar(),
				'counts'   => false,
			);
		}
		$domain = preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $source, PHP_URL_HOST ) ) );
		return array(
			'kind'     => 'web',
			'modifier' => 'web',
			'name'     => $name,
			'sub'      => $domain,
			'via'      => __( 'linked here', 'social-replies' ),
			'source'   => $source,
			/* translators: %s: domain of the linking site */
			'view'     => '' !== $domain ? sprintf( __( 'read on %s →', 'social-replies' ), $domain ) : __( 'read it →', 'social-replies' ),
			'avatar'   => $base . 'other.svg' . $ver,
			'counts'   => true,
		);
	}

	return null;
}

add_filter(
	'comment_class',
	function ( $classes, $css_class, $comment_id ) {
		$card = social_replies_card( $comment_id );
		if ( $card ) {
			$classes[] = 'social-reply';
			$classes[] = 'social-reply--' . sanitize_html_class( $card['modifier'] );
			if ( 'social' === $card['kind'] && '' === trim( get_comment( $comment_id )->comment_content ) ) {
				$classes[] = 'social-reply--share';
			}
		}
		return $classes;
	},
	10,
	3
);

// Their own photo when we have one (Threads); otherwise a tile: the network's
// logo, ↗ for other websites, the site icon for this blog.
add_filter(
	'pre_get_avatar_data',
	function ( $args, $id_or_email ) {
		if ( $id_or_email instanceof WP_Comment ) {
			$card = social_replies_card( $id_or_email );
			if ( $card ) {
				$args['url']          = $card['avatar'];
				$args['found_avatar'] = true;
			}
		}
		return $args;
	},
	10,
	2
);

// WordPress only shows avatars for regular comments unless told otherwise.
add_filter(
	'get_avatar_comment_types',
	function ( $types ) {
		return array_unique( array_merge( $types, array( SOCIAL_REPLIES_TYPE, 'pingback', 'trackback' ) ) );
	}
);

/**
 * The card for the comment a comment-template block is rendering, if any.
 */
function social_replies_block_card( $instance ) {
	if ( ! $instance instanceof WP_Block || empty( $instance->context['commentId'] ) ) {
		return null;
	}
	$card = social_replies_card( $instance->context['commentId'] );
	if ( $card ) {
		$card['comment'] = get_comment( $instance->context['commentId'] );
	}
	return $card;
}

function social_replies_insert_before_close( $html, $insert ) {
	$pos = strrpos( $html, '</div>' );
	return false === $pos ? $html . $insert : substr( $html, 0, $pos ) . $insert . substr( $html, $pos );
}

// Name (linked to their profile or page), then @handle or domain.
add_filter(
	'render_block_core/comment-author-name',
	function ( $content, $block, $instance ) {
		$card = social_replies_block_card( $instance );
		if ( ! $card ) {
			return $content;
		}
		if ( 'social' !== $card['kind'] ) {
			$link    = '' !== $card['source'] ? sprintf( '<a rel="nofollow noopener ugc" target="_blank" href="%1$s">%2$s</a>', esc_url( $card['source'] ), esc_html( $card['name'] ) ) : esc_html( $card['name'] );
			$content = preg_replace_callback(
				'#(<div[^>]*>).*(</div>)\s*$#s',
				function ( $m ) use ( $link ) {
					return $m[1] . $link . $m[2];
				},
				$content,
				1
			);
		}
		if ( '' === $card['sub'] ) {
			return $content;
		}
		return social_replies_insert_before_close( $content, ' <span class="social-reply__handle">' . esc_html( $card['sub'] ) . '</span>' );
	},
	10,
	3
);

// Date links to the original and says where it came from.
add_filter(
	'render_block_core/comment-date',
	function ( $content, $block, $instance ) {
		$card = social_replies_block_card( $instance );
		if ( ! $card ) {
			return $content;
		}
		if ( '' !== $card['source'] ) {
			$content = preg_replace( '#<a href="[^"]*"#', '<a href="' . esc_url( $card['source'] ) . '" target="_blank" rel="nofollow noopener ugc"', $content, 1 );
		}
		return social_replies_insert_before_close( $content, ' <span class="social-reply__via">· ' . esc_html( $card['via'] ) . '</span>' );
	},
	10,
	3
);

// Text (or a "shared this" line), then a link to the original.
add_filter(
	'render_block_core/comment-content',
	function ( $content, $block, $instance ) {
		$card = social_replies_block_card( $instance );
		if ( ! $card ) {
			return $content;
		}
		$view = '' === $card['source'] ? '' : sprintf(
			'<p class="social-reply__view"><a href="%1$s" target="_blank" rel="nofollow noopener ugc">%2$s</a></p>',
			esc_url( $card['source'] ),
			esc_html( $card['view'] )
		);
		if ( 'social' === $card['kind'] && '' === trim( $card['comment']->comment_content ) ) {
			$platform = social_replies_platform_label( $card['modifier'] );
			/* translators: %s: network name, e.g. X */
			$shared = '<p>' . esc_html( sprintf( __( 'Shared this on %s.', 'social-replies' ), $platform ) ) . '</p>';
			return '<div class="wp-block-comment-content social-reply__share">' . $shared . $view . '</div>';
		}
		return social_replies_insert_before_close( $content, $view );
	},
	10,
	3
);

// Replies to these happen where they were posted, not here.
add_filter(
	'render_block_core/comment-reply-link',
	function ( $content, $block, $instance ) {
		return social_replies_block_card( $instance ) ? '' : $content;
	},
	10,
	3
);

// "// 2 comments · 4 mentions elsewhere" under the comments title.
add_filter(
	'render_block_core/comments-title',
	function ( $content, $block, $instance ) {
		$post_id = ! empty( $instance->context['postId'] ) ? (int) $instance->context['postId'] : get_the_ID();
		if ( ! $post_id ) {
			return $content;
		}
		$elsewhere = 0;
		foreach ( get_comments(
			array(
				'post_id' => $post_id,
				'type'    => array( SOCIAL_REPLIES_TYPE, 'pingback', 'trackback' ),
				'status'  => 'approve',
			)
		) as $comment ) {
			$card = social_replies_card( $comment );
			if ( $card && $card['counts'] ) {
				++$elsewhere;
			}
		}
		if ( ! $elsewhere ) {
			return $content;
		}
		$local = (int) get_comments(
			array(
				'post_id' => $post_id,
				'type'    => 'comment',
				'status'  => 'approve',
				'count'   => true,
			)
		);
		$parts = array();
		if ( $local ) {
			/* translators: %d: number of comments left on this site */
			$parts[] = sprintf( _n( '%d comment', '%d comments', $local, 'social-replies' ), $local );
		}
		/* translators: %d: number of social posts and links from other sites */
		$parts[] = sprintf( _n( '%d mention elsewhere', '%d mentions elsewhere', $elsewhere, 'social-replies' ), $elsewhere );
		return $content . '<p class="social-replies-summary">// ' . esc_html( implode( ' · ', $parts ) ) . '</p>';
	},
	10,
	3
);
