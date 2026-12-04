<?php
/**
 * Runs when the plugin is deleted from Plugins. Only removes data when
 * "Delete social replies…" is ticked under Settings > Discussion.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( get_option( 'social_replies_delete_on_uninstall' ) ) {
	// Social replies (all statuses), with their comment meta.
	$rb_ids = get_comments(
		array(
			'type'   => 'social',
			'status' => 'any',
			'fields' => 'ids',
		)
	);
	foreach ( $rb_ids as $rb_id ) {
		wp_delete_comment( $rb_id, true );
	}
	// Photos this plugin copied into the Media Library.
	$rb_photos = get_posts(
		array(
			'post_type'      => 'attachment',
			'post_status'    => 'any',
			'meta_key'       => '_social_reply_photo', // phpcs:ignore WordPress.DB.SlowDBQuery
			'fields'         => 'ids',
			'posts_per_page' => -1,
		)
	);
	foreach ( $rb_photos as $rb_photo ) {
		wp_delete_attachment( $rb_photo, true );
	}
}

delete_option( 'social_replies_delete_on_uninstall' );
delete_option( 'social_replies_schema' );
