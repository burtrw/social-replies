<?php
/**
 * Plugin Name:       RB Social Replies
 * Description:       Show posts and replies from X, Threads and other networks that link to a blog post as labeled comments that link back to the original.
 * Version:           0.4.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            Ronnie Burt
 * License:           GPL-2.0-or-later
 * Text Domain:       rb-social-replies
 *
 * Each social post is stored as a real comment with comment_type "social", so it
 * counts toward the comment total and can be moderated, edited or trashed under
 * Comments. Extra details live in comment meta:
 *   _rb_platform    x | threads | bluesky | mastodon | linkedin | other
 *   _rb_source_url  link to the original post
 *   _rb_handle      the author's @handle, without the @
 *   _rb_avatar      avatar URL (Threads avatars are copied to this site)
 */

defined( 'ABSPATH' ) || exit;

const RB_SOCIAL_TYPE    = 'social';
const RB_SOCIAL_VERSION = '0.4.0';

// Abilities for agents and connectors (WordPress 6.9+).
if ( function_exists( 'wp_register_ability' ) ) {
	require_once __DIR__ . '/includes/abilities.php';
}

/* -------------------------------------------------------------------------
 * Platforms
 * ---------------------------------------------------------------------- */

function rb_social_platforms() {
	return array(
		'x'        => array( 'label' => 'X', 'profile' => 'https://x.com/%s' ),
		'threads'  => array( 'label' => 'Threads', 'profile' => 'https://www.threads.com/@%s' ),
		'bluesky'  => array( 'label' => 'Bluesky', 'profile' => 'https://bsky.app/profile/%s' ),
		'mastodon' => array( 'label' => 'Mastodon', 'profile' => '' ),
		'linkedin' => array( 'label' => 'LinkedIn', 'profile' => '' ),
		'other'    => array( 'label' => 'the web', 'profile' => '' ),
	);
}

function rb_social_platform_label( $platform ) {
	$platforms = rb_social_platforms();
	return isset( $platforms[ $platform ] ) ? $platforms[ $platform ]['label'] : $platforms['other']['label'];
}

function rb_social_detect_platform( $url ) {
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
function rb_social_fetch( $url ) {
	$platform = rb_social_detect_platform( $url );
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
				'user-agent' => 'Mozilla/5.0 (compatible; RBSocialReplies/' . RB_SOCIAL_VERSION . '; +' . home_url( '/' ) . ')',
			)
		);
		if ( 200 === wp_remote_retrieve_response_code( $response ) ) {
			$meta = rb_social_og_tags( wp_remote_retrieve_body( $response ) );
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
		$data['handle'] = rb_social_handle_from_url( $url, $platform );
	}

	return $data;
}

function rb_social_og_tags( $html ) {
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

function rb_social_handle_from_url( $url, $platform ) {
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
 * Threads avatar links are signed and expire, so keep a copy on this site.
 */
function rb_social_store_avatar( $remote_url ) {
	if ( '' === $remote_url ) {
		return '';
	}
	$home_host = wp_parse_url( home_url(), PHP_URL_HOST );
	if ( wp_parse_url( $remote_url, PHP_URL_HOST ) === $home_host ) {
		return $remote_url;
	}
	$response = wp_remote_get( $remote_url, array( 'timeout' => 10 ) );
	$type     = wp_remote_retrieve_header( $response, 'content-type' );
	$body     = wp_remote_retrieve_body( $response );
	if ( 200 !== wp_remote_retrieve_response_code( $response ) || '' === $body || 0 !== strpos( (string) $type, 'image/' ) || strlen( $body ) > 2 * MB_IN_BYTES ) {
		return '';
	}
	$ext    = ( false !== strpos( $type, 'png' ) ) ? 'png' : ( ( false !== strpos( $type, 'webp' ) ) ? 'webp' : 'jpg' );
	$upload = wp_upload_bits( 'rb-social-' . md5( $remote_url ) . '.' . $ext, null, $body );
	return empty( $upload['error'] ) ? $upload['url'] : '';
}

/* -------------------------------------------------------------------------
 * Saving
 * ---------------------------------------------------------------------- */

function rb_social_meta( $comment, $key ) {
	return (string) get_comment_meta( is_object( $comment ) ? $comment->comment_ID : $comment, '_rb_' . $key, true );
}

function rb_social_is_social( $comment ) {
	$comment = get_comment( $comment );
	return $comment && RB_SOCIAL_TYPE === $comment->comment_type;
}

function rb_social_profile_url( $platform, $handle ) {
	$platforms = rb_social_platforms();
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
function rb_social_check_parent( $post_id, $parent_id, $comment_id = 0 ) {
	$parent_id = (int) $parent_id;
	if ( 0 === $parent_id ) {
		return 0;
	}
	$parent = get_comment( $parent_id );
	if ( ! $parent || (int) $parent->comment_post_ID !== (int) $post_id ) {
		return new WP_Error( 'rb_social_parent', sprintf( 'Comment %d is not on this post.', $parent_id ) );
	}
	if ( in_array( $parent->comment_approved, array( 'trash', 'spam', 'post-trashed' ), true ) ) {
		return new WP_Error( 'rb_social_parent', sprintf( 'Comment %d is in the trash or marked as spam.', $parent_id ) );
	}
	if ( $comment_id ) {
		// Walk up from the new parent; finding the reply itself would make a loop.
		$check = $parent;
		while ( $check ) {
			if ( (int) $check->comment_ID === (int) $comment_id ) {
				return new WP_Error( 'rb_social_parent', 'A reply cannot be nested under itself or under one of its own replies.' );
			}
			$check = $check->comment_parent ? get_comment( $check->comment_parent ) : null;
		}
	}
	return $parent_id;
}

/**
 * @return int|WP_Error New comment ID.
 */
function rb_social_add( $post_id, $fields ) {
	$url = esc_url_raw( trim( (string) $fields['url'] ) );
	if ( '' === $url ) {
		return new WP_Error( 'rb_social_url', __( 'Add the link to the post first.', 'rb-social-replies' ) );
	}
	$platform = sanitize_key( $fields['platform'] );
	if ( ! array_key_exists( $platform, rb_social_platforms() ) ) {
		$platform = rb_social_detect_platform( $url );
	}
	$handle = ltrim( sanitize_text_field( $fields['handle'] ), '@' );
	$name   = sanitize_text_field( $fields['name'] );
	if ( '' === $name ) {
		$name = '' !== $handle ? '@' . $handle : rb_social_platform_label( $platform );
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

	$parent = rb_social_check_parent( $post_id, isset( $fields['parent'] ) ? $fields['parent'] : 0 );
	if ( is_wp_error( $parent ) ) {
		return $parent;
	}

	$comment_id = wp_insert_comment(
		array(
			'comment_post_ID'      => (int) $post_id,
			'comment_parent'       => $parent,
			'comment_author'       => $name,
			'comment_author_email' => '',
			'comment_author_url'   => rb_social_profile_url( $platform, $handle ),
			'comment_content'      => sanitize_textarea_field( $fields['text'] ),
			'comment_type'         => RB_SOCIAL_TYPE,
			'comment_approved'     => 1,
			'comment_date'         => $date,
			'comment_date_gmt'     => $date_gmt,
			'user_id'              => 0,
			'comment_meta'         => array(
				'_rb_platform'   => $platform,
				'_rb_source_url' => $url,
				'_rb_handle'     => $handle,
				'_rb_avatar'     => esc_url_raw( rb_social_store_avatar( esc_url_raw( (string) $fields['avatar'] ) ) ),
			),
		)
	);

	return $comment_id ? (int) $comment_id : new WP_Error( 'rb_social_save', __( 'Could not save this reply.', 'rb-social-replies' ) );
}

/* -------------------------------------------------------------------------
 * Admin: "Social replies" box on the post edit screen
 * ---------------------------------------------------------------------- */

add_action(
	'add_meta_boxes_post',
	function () {
		add_meta_box( 'rb-social-replies', __( 'Social replies', 'rb-social-replies' ), 'rb_social_render_box', 'post', 'normal', 'default' );
	}
);

function rb_social_render_list( $post_id ) {
	$replies = get_comments(
		array(
			'post_id' => $post_id,
			'type'    => RB_SOCIAL_TYPE,
			'status'  => 'all',
			'orderby' => 'comment_date_gmt',
			'order'   => 'ASC',
		)
	);
	if ( ! $replies ) {
		return '<p class="rb-social-admin__empty">' . esc_html__( 'None yet.', 'rb-social-replies' ) . '</p>';
	}
	$out = '<ul class="rb-social-admin__list">';
	foreach ( $replies as $reply ) {
		$handle = rb_social_meta( $reply, 'handle' );
		$out   .= sprintf(
			'<li><strong>%1$s</strong>%2$s <span class="rb-social-admin__meta">%3$s · %4$s%5$s</span><br><span class="rb-social-admin__text">%6$s</span><br><a href="%7$s" target="_blank" rel="noopener">%8$s</a> · <a href="%9$s">%10$s</a> · <button type="button" class="button-link rb-social-admin__remove" data-id="%11$d">%12$s</button></li>',
			esc_html( $reply->comment_author ),
			( $handle ? ' <span class="rb-social-admin__meta">@' . esc_html( $handle ) . '</span>' : '' ) . ( $reply->comment_parent ? ' <span class="rb-social-admin__meta">↳ ' . esc_html( sprintf( __( 'reply to %s', 'rb-social-replies' ), get_comment_author( $reply->comment_parent ) ) ) . '</span>' : '' ),
			esc_html( rb_social_platform_label( rb_social_meta( $reply, 'platform' ) ) ),
			esc_html( mysql2date( get_option( 'date_format' ), $reply->comment_date ) ),
			'1' === (string) $reply->comment_approved ? '' : ' · ' . esc_html__( 'not approved', 'rb-social-replies' ),
			esc_html( '' !== $reply->comment_content ? wp_trim_words( $reply->comment_content, 24 ) : __( '(shared, no text)', 'rb-social-replies' ) ),
			esc_url( rb_social_meta( $reply, 'source_url' ) ),
			esc_html__( 'Open original', 'rb-social-replies' ),
			esc_url( admin_url( 'comment.php?action=editcomment&c=' . $reply->comment_ID ) ),
			esc_html__( 'Edit', 'rb-social-replies' ),
			(int) $reply->comment_ID,
			esc_html__( 'Move to trash', 'rb-social-replies' )
		);
	}
	return $out . '</ul>';
}

function rb_social_render_box( $post ) {
	$platforms = rb_social_platforms();
	?>
	<div class="rb-social-admin" data-post="<?php echo (int) $post->ID; ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'rb_social_' . $post->ID ) ); ?>">
		<div class="rb-social-admin__current"><?php echo rb_social_render_list( $post->ID ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above. ?></div>

		<h4><?php esc_html_e( 'Add a reply', 'rb-social-replies' ); ?></h4>
		<p class="description"><?php esc_html_e( 'Paste the link to a post or reply on X, Threads or elsewhere, then Fetch. X fills in name, handle, text and date; Threads fills in name, handle, text and photo. Check everything before adding.', 'rb-social-replies' ); ?></p>

		<div class="rb-social-admin__row">
			<input type="url" class="widefat" data-field="url" placeholder="https://x.com/…/status/…">
			<button type="button" class="button rb-social-admin__fetch"><?php esc_html_e( 'Fetch', 'rb-social-replies' ); ?></button>
		</div>

		<div class="rb-social-admin__grid">
			<label><?php esc_html_e( 'Network', 'rb-social-replies' ); ?>
				<select data-field="platform">
					<?php foreach ( $platforms as $key => $platform ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( 'other' === $key ? __( 'Other', 'rb-social-replies' ) : $platform['label'] ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label><?php esc_html_e( 'Name', 'rb-social-replies' ); ?><input type="text" data-field="name"></label>
			<label><?php esc_html_e( 'Handle', 'rb-social-replies' ); ?><input type="text" data-field="handle" placeholder="without the @"></label>
			<label><?php esc_html_e( 'Posted', 'rb-social-replies' ); ?><input type="datetime-local" data-field="date"></label>
		</div>
		<label class="rb-social-admin__full"><?php esc_html_e( 'Text (leave empty for a share with no comment)', 'rb-social-replies' ); ?>
			<textarea data-field="text" rows="3" class="widefat"></textarea>
		</label>
		<label class="rb-social-admin__full"><?php esc_html_e( 'Photo URL (optional; initials are shown without one)', 'rb-social-replies' ); ?>
			<input type="url" data-field="avatar" class="widefat">
		</label>

		<p>
			<button type="button" class="button button-primary rb-social-admin__add"><?php esc_html_e( 'Add to this post', 'rb-social-replies' ); ?></button>
			<span class="rb-social-admin__status" role="status"></span>
		</p>
	</div>
	<?php
}

add_action(
	'admin_enqueue_scripts',
	function ( $hook ) {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) || 'post' !== get_current_screen()->post_type ) {
			return;
		}
		$base = plugin_dir_url( __FILE__ ) . 'assets/';
		wp_enqueue_style( 'rb-social-admin', $base . 'admin.css', array(), RB_SOCIAL_VERSION );
		wp_enqueue_script( 'rb-social-admin', $base . 'admin.js', array(), RB_SOCIAL_VERSION, true );
		wp_localize_script(
			'rb-social-admin',
			'rbSocial',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'i18n'    => array(
					'fetching' => __( 'Fetching…', 'rb-social-replies' ),
					'fetched'  => __( 'Filled in what the network shares. Check it, then add.', 'rb-social-replies' ),
					'nothing'  => __( "Couldn't read that link. Fill in the fields yourself.", 'rb-social-replies' ),
					'saving'   => __( 'Adding…', 'rb-social-replies' ),
					'saved'    => __( 'Added.', 'rb-social-replies' ),
					'confirm'  => __( 'Move this reply to the trash?', 'rb-social-replies' ),
				),
			)
		);
	}
);

function rb_social_ajax_guard() {
	$post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
	if ( ! $post_id || ! check_ajax_referer( 'rb_social_' . $post_id, 'nonce', false ) || ! current_user_can( 'edit_post', $post_id ) || ! current_user_can( 'moderate_comments' ) ) {
		wp_send_json_error( array( 'message' => __( 'Not allowed.', 'rb-social-replies' ) ), 403 );
	}
	return $post_id;
}

add_action(
	'wp_ajax_rb_social_fetch',
	function () {
		rb_social_ajax_guard();
		$url = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : '';
		if ( '' === $url ) {
			wp_send_json_error( array( 'message' => __( 'Add a link first.', 'rb-social-replies' ) ) );
		}
		wp_send_json_success( rb_social_fetch( $url ) );
	}
);

add_action(
	'wp_ajax_rb_social_add',
	function () {
		$post_id = rb_social_ajax_guard();
		$fields  = array();
		foreach ( array( 'url', 'platform', 'name', 'handle', 'text', 'date', 'avatar' ) as $key ) {
			$fields[ $key ] = isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : ''; // phpcs:ignore -- sanitized in rb_social_add().
		}
		$result = rb_social_add( $post_id, $fields );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		wp_send_json_success( array( 'list' => rb_social_render_list( $post_id ) ) );
	}
);

add_action(
	'wp_ajax_rb_social_remove',
	function () {
		$post_id    = rb_social_ajax_guard();
		$comment_id = isset( $_POST['comment_id'] ) ? (int) $_POST['comment_id'] : 0;
		$comment    = get_comment( $comment_id );
		if ( ! $comment || (int) $comment->comment_post_ID !== $post_id || ! rb_social_is_social( $comment ) ) {
			wp_send_json_error( array( 'message' => __( 'Reply not found.', 'rb-social-replies' ) ) );
		}
		wp_trash_comment( $comment_id );
		wp_send_json_success( array( 'list' => rb_social_render_list( $post_id ) ) );
	}
);

/* -------------------------------------------------------------------------
 * Admin: extra fields on Comments > Edit for social replies
 * ---------------------------------------------------------------------- */

add_action(
	'add_meta_boxes_comment',
	function ( $comment ) {
		if ( rb_social_is_social( $comment ) ) {
			add_meta_box( 'rb-social-reply', __( 'Social reply', 'rb-social-replies' ), 'rb_social_render_comment_box', 'comment', 'normal' );
		}
	}
);

function rb_social_render_comment_box( $comment ) {
	wp_nonce_field( 'rb_social_comment_' . $comment->comment_ID, 'rb_social_comment_nonce' );
	$platform = rb_social_meta( $comment, 'platform' );
	?>
	<table class="form-table" role="presentation">
		<tr><th><label for="rb_social_platform"><?php esc_html_e( 'Network', 'rb-social-replies' ); ?></label></th><td>
			<select id="rb_social_platform" name="rb_social_platform">
				<?php foreach ( rb_social_platforms() as $key => $p ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $platform, $key ); ?>><?php echo esc_html( 'other' === $key ? __( 'Other', 'rb-social-replies' ) : $p['label'] ); ?></option>
				<?php endforeach; ?>
			</select></td></tr>
		<tr><th><label for="rb_social_source_url"><?php esc_html_e( 'Original post', 'rb-social-replies' ); ?></label></th><td><input type="url" class="widefat" id="rb_social_source_url" name="rb_social_source_url" value="<?php echo esc_attr( rb_social_meta( $comment, 'source_url' ) ); ?>"></td></tr>
		<tr><th><label for="rb_social_handle"><?php esc_html_e( 'Handle', 'rb-social-replies' ); ?></label></th><td><input type="text" id="rb_social_handle" name="rb_social_handle" value="<?php echo esc_attr( rb_social_meta( $comment, 'handle' ) ); ?>"></td></tr>
		<tr><th><label for="rb_social_avatar"><?php esc_html_e( 'Photo URL', 'rb-social-replies' ); ?></label></th><td><input type="url" class="widefat" id="rb_social_avatar" name="rb_social_avatar" value="<?php echo esc_attr( rb_social_meta( $comment, 'avatar' ) ); ?>"></td></tr>
	</table>
	<?php
}

add_action(
	'edit_comment',
	function ( $comment_id ) {
		if ( ! isset( $_POST['rb_social_comment_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['rb_social_comment_nonce'] ) ), 'rb_social_comment_' . $comment_id ) || ! current_user_can( 'edit_comment', $comment_id ) ) {
			return;
		}
		$platform = isset( $_POST['rb_social_platform'] ) ? sanitize_key( $_POST['rb_social_platform'] ) : 'other';
		$handle   = isset( $_POST['rb_social_handle'] ) ? ltrim( sanitize_text_field( wp_unslash( $_POST['rb_social_handle'] ) ), '@' ) : '';
		update_comment_meta( $comment_id, '_rb_platform', array_key_exists( $platform, rb_social_platforms() ) ? $platform : 'other' );
		update_comment_meta( $comment_id, '_rb_handle', $handle );
		update_comment_meta( $comment_id, '_rb_source_url', isset( $_POST['rb_social_source_url'] ) ? esc_url_raw( wp_unslash( $_POST['rb_social_source_url'] ) ) : '' );
		$avatar = isset( $_POST['rb_social_avatar'] ) ? esc_url_raw( wp_unslash( $_POST['rb_social_avatar'] ) ) : '';
		if ( $avatar !== rb_social_meta( $comment_id, 'avatar' ) ) {
			$avatar = rb_social_store_avatar( $avatar );
		}
		update_comment_meta( $comment_id, '_rb_avatar', $avatar );
	}
);

/* -------------------------------------------------------------------------
 * Front end: how social replies and pingbacks render in the comment template
 * ---------------------------------------------------------------------- */

/**
 * Is a link on this blog? Also matches the site's old *.wpcomstaging.com
 * address, which some early self-pingbacks still point to.
 */
function rb_social_is_own_link( $url ) {
	$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	$home = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	if ( '' === $host ) {
		return false;
	}
	return preg_replace( '/^www\./', '', $host ) === preg_replace( '/^www\./', '', $home ) || (bool) preg_match( '/\.wpcomstaging\.com$/', $host );
}

/**
 * How to show a comment that came from somewhere else, or null for a regular
 * comment. kind is "social" (added by this plugin), "web" (a pingback or
 * trackback from another site) or "self" (one of this blog's posts linking here).
 */
function rb_social_card( $comment ) {
	$comment = get_comment( $comment );
	if ( ! $comment ) {
		return null;
	}
	$base = plugin_dir_url( __FILE__ ) . 'assets/avatars/';
	$ver  = '?ver=' . RB_SOCIAL_VERSION;

	if ( RB_SOCIAL_TYPE === $comment->comment_type ) {
		$platform = rb_social_meta( $comment, 'platform' );
		if ( ! array_key_exists( $platform, rb_social_platforms() ) ) {
			$platform = 'other';
		}
		$label  = strtolower( rb_social_platform_label( $platform ) );
		$handle = rb_social_meta( $comment, 'handle' );
		$avatar = rb_social_meta( $comment, 'avatar' );
		return array(
			'kind'     => 'social',
			'modifier' => $platform,
			'name'     => $comment->comment_author,
			'sub'      => '' !== $handle ? '@' . $handle : '',
			'via'      => 'via ' . $label,
			'source'   => rb_social_meta( $comment, 'source_url' ),
			/* translators: %s: network name, e.g. x */
			'view'     => sprintf( __( 'view on %s →', 'rb-social-replies' ), $label ),
			'avatar'   => '' !== $avatar ? $avatar : $base . $platform . '.svg' . $ver,
			'counts'   => true,
		);
	}

	if ( in_array( $comment->comment_type, array( 'pingback', 'trackback' ), true ) ) {
		$source = $comment->comment_author_url;
		$name   = html_entity_decode( $comment->comment_author, ENT_QUOTES, 'UTF-8' );
		if ( rb_social_is_own_link( $source ) ) {
			// Old staging links: point them at the live site.
			$parts = wp_parse_url( $source );
			$path  = ( isset( $parts['path'] ) ? $parts['path'] : '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
			$site  = html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' );
			$name  = preg_replace( '/\s+[–—-]\s+' . preg_quote( $site, '/' ) . '$/u', '', $name );
			return array(
				'kind'     => 'self',
				'modifier' => 'self',
				'name'     => $name,
				'sub'      => '',
				'via'      => __( 'from this blog', 'rb-social-replies' ),
				'source'   => home_url( $path ),
				'view'     => __( 'read the post →', 'rb-social-replies' ),
				'avatar'   => $base . 'self.svg' . $ver,
				'counts'   => false,
			);
		}
		$domain = preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $source, PHP_URL_HOST ) ) );
		return array(
			'kind'     => 'web',
			'modifier' => 'web',
			'name'     => $name,
			'sub'      => $domain,
			'via'      => __( 'linked here', 'rb-social-replies' ),
			'source'   => $source,
			/* translators: %s: domain of the linking site */
			'view'     => '' !== $domain ? sprintf( __( 'read on %s →', 'rb-social-replies' ), $domain ) : __( 'read it →', 'rb-social-replies' ),
			'avatar'   => $base . 'other.svg' . $ver,
			'counts'   => true,
		);
	}

	return null;
}

add_filter(
	'comment_class',
	function ( $classes, $css_class, $comment_id ) {
		$card = rb_social_card( $comment_id );
		if ( $card ) {
			$classes[] = 'rb-social';
			$classes[] = 'rb-social--' . sanitize_html_class( $card['modifier'] );
			if ( 'social' === $card['kind'] && '' === trim( get_comment( $comment_id )->comment_content ) ) {
				$classes[] = 'rb-social--share';
			}
		}
		return $classes;
	},
	10,
	3
);

// Their own photo when we have one (Threads); otherwise a dark tile: the
// network's logo, ↗ for other websites, r. for this blog.
add_filter(
	'pre_get_avatar_data',
	function ( $args, $id_or_email ) {
		if ( $id_or_email instanceof WP_Comment ) {
			$card = rb_social_card( $id_or_email );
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
		return array_unique( array_merge( $types, array( RB_SOCIAL_TYPE, 'pingback', 'trackback' ) ) );
	}
);

/**
 * The card for the comment a comment-template block is rendering, if any.
 */
function rb_social_block_card( $instance ) {
	if ( ! $instance instanceof WP_Block || empty( $instance->context['commentId'] ) ) {
		return null;
	}
	$card = rb_social_card( $instance->context['commentId'] );
	if ( $card ) {
		$card['comment'] = get_comment( $instance->context['commentId'] );
	}
	return $card;
}

function rb_social_insert_before_close( $html, $insert ) {
	$pos = strrpos( $html, '</div>' );
	return false === $pos ? $html . $insert : substr( $html, 0, $pos ) . $insert . substr( $html, $pos );
}

// Name (linked to their profile or page), then @handle or domain.
add_filter(
	'render_block_core/comment-author-name',
	function ( $content, $block, $instance ) {
		$card = rb_social_block_card( $instance );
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
		return rb_social_insert_before_close( $content, ' <span class="rb-social__handle">' . esc_html( $card['sub'] ) . '</span>' );
	},
	10,
	3
);

// Date links to the original and says where it came from.
add_filter(
	'render_block_core/comment-date',
	function ( $content, $block, $instance ) {
		$card = rb_social_block_card( $instance );
		if ( ! $card ) {
			return $content;
		}
		if ( '' !== $card['source'] ) {
			$content = preg_replace( '#<a href="[^"]*"#', '<a href="' . esc_url( $card['source'] ) . '" target="_blank" rel="nofollow noopener ugc"', $content, 1 );
		}
		return rb_social_insert_before_close( $content, ' <span class="rb-social__via">· ' . esc_html( $card['via'] ) . '</span>' );
	},
	10,
	3
);

// Text (or a "shared this" line), then a link to the original.
add_filter(
	'render_block_core/comment-content',
	function ( $content, $block, $instance ) {
		$card = rb_social_block_card( $instance );
		if ( ! $card ) {
			return $content;
		}
		$view = '' === $card['source'] ? '' : sprintf(
			'<p class="rb-social__view"><a href="%1$s" target="_blank" rel="nofollow noopener ugc">%2$s</a></p>',
			esc_url( $card['source'] ),
			esc_html( $card['view'] )
		);
		if ( 'social' === $card['kind'] && '' === trim( $card['comment']->comment_content ) ) {
			$platform = rb_social_platform_label( $card['modifier'] );
			/* translators: %s: network name, e.g. X */
			$shared = '<p>' . esc_html( sprintf( __( 'Shared this on %s.', 'rb-social-replies' ), $platform ) ) . '</p>';
			return '<div class="wp-block-comment-content rb-social__share">' . $shared . $view . '</div>';
		}
		return rb_social_insert_before_close( $content, $view );
	},
	10,
	3
);

// Replies to these happen where they were posted, not here.
add_filter(
	'render_block_core/comment-reply-link',
	function ( $content, $block, $instance ) {
		return rb_social_block_card( $instance ) ? '' : $content;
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
				'type'    => array( RB_SOCIAL_TYPE, 'pingback', 'trackback' ),
				'status'  => 'approve',
			)
		) as $comment ) {
			$card = rb_social_card( $comment );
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
			$parts[] = sprintf( _n( '%d comment', '%d comments', $local, 'rb-social-replies' ), $local );
		}
		/* translators: %d: number of social posts and links from other sites */
		$parts[] = sprintf( _n( '%d mention elsewhere', '%d mentions elsewhere', $elsewhere, 'rb-social-replies' ), $elsewhere );
		return $content . '<p class="rb-social-summary">// ' . esc_html( implode( ' · ', $parts ) ) . '</p>';
	},
	10,
	3
);
