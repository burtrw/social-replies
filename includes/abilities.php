<?php
/**
 * Abilities, so agents and connectors (MCP, the WordPress.com connector, REST
 * clients) can manage social replies. Each is also available over REST at
 * /wp-json/wp-abilities/v1/abilities/rb-social/<name>/run.
 *
 * All of them need a user who can moderate comments and edit the post.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Find a post from an ID or a link to it.
 */
function rb_social_resolve_post( $input ) {
	$post_id = 0;
	if ( ! empty( $input['post_id'] ) ) {
		$post_id = (int) $input['post_id'];
	} elseif ( ! empty( $input['post_url'] ) ) {
		$post_id = url_to_postid( esc_url_raw( $input['post_url'] ) );
	}
	$post = $post_id ? get_post( $post_id ) : null;
	return ( $post && 'post' === $post->post_type ) ? $post : null;
}

function rb_social_reply_data( $comment ) {
	return array(
		'id'         => (int) $comment->comment_ID,
		'post_id'    => (int) $comment->comment_post_ID,
		'parent'     => (int) $comment->comment_parent,
		'parent_author' => $comment->comment_parent ? get_comment_author( $comment->comment_parent ) : '',
		'platform'   => rb_social_meta( $comment, 'platform' ),
		'source_url' => rb_social_meta( $comment, 'source_url' ),
		'name'       => $comment->comment_author,
		'handle'     => rb_social_meta( $comment, 'handle' ),
		'text'       => $comment->comment_content,
		'date'       => mysql_to_rfc3339( $comment->comment_date ),
		'avatar'     => rb_social_meta( $comment, 'avatar' ),
		'status'     => '1' === (string) $comment->comment_approved ? 'approved' : ( 'trash' === $comment->comment_approved ? 'trash' : 'pending' ),
		'link'       => get_comment_link( $comment ),
	);
}

function rb_social_can_manage( $input = array() ) {
	if ( ! current_user_can( 'moderate_comments' ) ) {
		return false;
	}
	$post = is_array( $input ) ? rb_social_resolve_post( $input ) : null;
	return $post ? current_user_can( 'edit_post', $post->ID ) : true;
}

function rb_social_schema_reply() {
	return array(
		'type'       => 'object',
		'properties' => array(
			'id'         => array( 'type' => 'integer', 'description' => 'Comment ID of the reply.' ),
			'post_id'    => array( 'type' => 'integer' ),
			'parent'     => array( 'type' => 'integer', 'description' => 'Comment ID this reply is nested under; 0 when it is top level.' ),
			'parent_author' => array( 'type' => 'string', 'description' => 'Name on the parent comment, if any.' ),
			'platform'   => array( 'type' => 'string' ),
			'source_url' => array( 'type' => 'string', 'description' => 'Link to the original social post.' ),
			'name'       => array( 'type' => 'string' ),
			'handle'     => array( 'type' => 'string' ),
			'text'       => array( 'type' => 'string' ),
			'date'       => array( 'type' => 'string', 'description' => 'When it was posted (site time, RFC 3339).' ),
			'avatar'     => array( 'type' => 'string' ),
			'status'     => array( 'type' => 'string', 'enum' => array( 'approved', 'pending', 'trash' ) ),
			'link'       => array( 'type' => 'string', 'description' => 'Where the reply shows on the blog post.' ),
		),
	);
}

function rb_social_schema_post_ref() {
	return array(
		'post_id'  => array(
			'type'        => 'integer',
			'description' => 'ID of the blog post. Give this or post_url.',
		),
		'post_url' => array(
			'type'        => 'string',
			'description' => 'Link to the blog post on this site. Give this or post_id.',
		),
	);
}

add_action(
	'wp_abilities_api_categories_init',
	function () {
		wp_register_ability_category(
			'rb-social',
			array(
				'label'       => __( 'Social replies', 'rb-social-replies' ),
				'description' => __( 'Posts and replies on X, Threads and other networks that link to a blog post, shown on the post as labeled comments.', 'rb-social-replies' ),
			)
		);
	}
);

add_action(
	'wp_abilities_api_init',
	function () {
		$platforms = array_keys( rb_social_platforms() );

		wp_register_ability(
			'rb-social/fetch-link',
			array(
				'label'               => __( 'Preview a social post link', 'rb-social-replies' ),
				'description'         => 'Read what a network publicly shares about a social post, without saving anything: platform, name, handle, text, date and photo. X gives name, handle, text and date. Threads gives name, handle, text and photo (no date). Other networks return only the platform and any handle in the link. Use before rb-social/add-reply to check details.',
				'category'            => 'rb-social',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'url' => array(
							'type'        => 'string',
							'description' => 'Link to the post or reply, e.g. https://x.com/name/status/123',
						),
					),
					'required'             => array( 'url' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'platform' => array( 'type' => 'string' ),
						'url'      => array( 'type' => 'string' ),
						'name'     => array( 'type' => 'string' ),
						'handle'   => array( 'type' => 'string' ),
						'text'     => array( 'type' => 'string' ),
						'date'     => array( 'type' => 'string' ),
						'avatar'   => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => function ( $input ) {
					return rb_social_fetch( esc_url_raw( $input['url'] ) );
				},
				'permission_callback' => function () {
					return current_user_can( 'moderate_comments' );
				},
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);

		wp_register_ability(
			'rb-social/list-replies',
			array(
				'label'               => __( 'List social replies on a post', 'rb-social-replies' ),
				'description'         => 'List the social replies (from X, Threads, etc.) shown on a blog post, oldest first. Includes ones that are pending; add include_trash to see trashed ones too.',
				'category'            => 'rb-social',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => rb_social_schema_post_ref() + array(
						'include_trash' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'post_id' => array( 'type' => 'integer' ),
						'title'   => array( 'type' => 'string' ),
						'replies' => array(
							'type'  => 'array',
							'items' => rb_social_schema_reply(),
						),
					),
				),
				'execute_callback'    => function ( $input ) {
					$post = rb_social_resolve_post( $input );
					if ( ! $post ) {
						return new WP_Error( 'rb_social_no_post', 'No blog post found for that post_id or post_url.' );
					}
					$statuses = array( 'approve', 'hold' );
					if ( ! empty( $input['include_trash'] ) ) {
						$statuses[] = 'trash';
					}
					$replies = array();
					foreach ( $statuses as $status ) {
						foreach ( get_comments(
							array(
								'post_id' => $post->ID,
								'type'    => RB_SOCIAL_TYPE,
								'status'  => $status,
							)
						) as $comment ) {
							$replies[] = rb_social_reply_data( $comment );
						}
					}
					usort(
						$replies,
						function ( $a, $b ) {
							return strcmp( $a['date'], $b['date'] );
						}
					);
					return array(
						'post_id' => $post->ID,
						'title'   => get_the_title( $post ),
						'replies' => $replies,
					);
				},
				'permission_callback' => 'rb_social_can_manage',
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);

		wp_register_ability(
			'rb-social/add-reply',
			array(
				'label'               => __( 'Add a social reply to a post', 'rb-social-replies' ),
				'description'         => 'Show a post or reply from X, Threads or another network on a blog post, as a labeled comment that links to the original. It goes live right away. Details are fetched from the link (see rb-social/fetch-link); any field you pass replaces the fetched value. Leave text empty for a share with no comment. Give parent (a comment ID from this post, e.g. from rb-social/list-replies or the post\'s comments) to nest it as a reply to that comment; leave it out for top level. Refuses a link already added to the same post.',
				'category'            => 'rb-social',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => rb_social_schema_post_ref() + array(
						'url'      => array(
							'type'        => 'string',
							'description' => 'Link to the social post or reply.',
						),
						'parent'   => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => 'Comment ID on the same post to nest this under. 0 or omitted: top level.',
						),
						'platform' => array(
							'type' => 'string',
							'enum' => $platforms,
						),
						'name'     => array( 'type' => 'string' ),
						'handle'   => array(
							'type'        => 'string',
							'description' => 'Without the @.',
						),
						'text'     => array( 'type' => 'string' ),
						'date'     => array(
							'type'        => 'string',
							'description' => 'When it was posted, site time, e.g. 2026-12-03T14:30. Defaults to the fetched date, or now.',
						),
						'avatar'   => array(
							'type'        => 'string',
							'description' => 'Photo URL. A copy is saved on this site.',
						),
					),
					'required'             => array( 'url' ),
					'additionalProperties' => false,
				),
				'output_schema'       => rb_social_schema_reply(),
				'execute_callback'    => function ( $input ) {
					$post = rb_social_resolve_post( $input );
					if ( ! $post ) {
						return new WP_Error( 'rb_social_no_post', 'No blog post found for that post_id or post_url.' );
					}
					$url = esc_url_raw( $input['url'] );
					foreach ( get_comments(
						array(
							'post_id'    => $post->ID,
							'type'       => RB_SOCIAL_TYPE,
							'status'     => 'all',
							'meta_key'   => '_rb_source_url', // phpcs:ignore WordPress.DB.SlowDBQuery
							'meta_value' => $url, // phpcs:ignore WordPress.DB.SlowDBQuery
						)
					) as $existing ) {
						return new WP_Error( 'rb_social_duplicate', sprintf( 'That link is already on this post as reply %d.', $existing->comment_ID ) );
					}
					$fields           = rb_social_fetch( $url );
					$fields['parent'] = isset( $input['parent'] ) ? (int) $input['parent'] : 0;
					foreach ( array( 'platform', 'name', 'handle', 'text', 'date', 'avatar' ) as $key ) {
						if ( isset( $input[ $key ] ) ) {
							$fields[ $key ] = (string) $input[ $key ];
						}
					}
					$comment_id = rb_social_add( $post->ID, $fields );
					if ( is_wp_error( $comment_id ) ) {
						return $comment_id;
					}
					return rb_social_reply_data( get_comment( $comment_id ) );
				},
				'permission_callback' => 'rb_social_can_manage',
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
				),
			)
		);

		wp_register_ability(
			'rb-social/update-reply',
			array(
				'label'               => __( 'Update a social reply', 'rb-social-replies' ),
				'description'         => 'Change a social reply already on a post. Only the fields you pass change. Use parent to move it: a comment ID on the same post nests it under that comment, 0 makes it top level. A reply cannot be nested under itself or under one of its own replies. Changing url does not re-fetch details; pass the fields you want.',
				'category'            => 'rb-social',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'id'       => array(
							'type'        => 'integer',
							'description' => 'Comment ID of the social reply, from rb-social/list-replies.',
						),
						'parent'   => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => 'Comment ID on the same post to nest it under; 0 for top level.',
						),
						'url'      => array(
							'type'        => 'string',
							'description' => 'Link to the original social post.',
						),
						'platform' => array(
							'type' => 'string',
							'enum' => $platforms,
						),
						'name'     => array( 'type' => 'string' ),
						'handle'   => array(
							'type'        => 'string',
							'description' => 'Without the @.',
						),
						'text'     => array( 'type' => 'string' ),
						'date'     => array(
							'type'        => 'string',
							'description' => 'When it was posted, site time, e.g. 2026-12-03T14:30.',
						),
						'avatar'   => array(
							'type'        => 'string',
							'description' => 'Photo URL; empty string to use the network logo. A copy is saved on this site.',
						),
					),
					'required'             => array( 'id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => rb_social_schema_reply(),
				'execute_callback'    => function ( $input ) {
					$comment = get_comment( (int) $input['id'] );
					if ( ! $comment || ! rb_social_is_social( $comment ) ) {
						return new WP_Error( 'rb_social_not_found', 'No social reply with that ID.' );
					}
					if ( ! current_user_can( 'edit_post', $comment->comment_post_ID ) ) {
						return new WP_Error( 'rb_social_forbidden', 'You cannot edit that post.' );
					}

					$update = array( 'comment_ID' => (int) $comment->comment_ID );
					if ( isset( $input['parent'] ) ) {
						$parent = rb_social_check_parent( $comment->comment_post_ID, $input['parent'], $comment->comment_ID );
						if ( is_wp_error( $parent ) ) {
							return $parent;
						}
						$update['comment_parent'] = $parent;
					}
					if ( isset( $input['text'] ) ) {
						$update['comment_content'] = sanitize_textarea_field( $input['text'] );
					}
					if ( isset( $input['name'] ) ) {
						$update['comment_author'] = sanitize_text_field( $input['name'] );
					}
					if ( isset( $input['date'] ) ) {
						$time = strtotime( $input['date'] );
						if ( ! $time ) {
							return new WP_Error( 'rb_social_date', 'Could not read that date.' );
						}
						$update['comment_date']     = gmdate( 'Y-m-d H:i:s', $time );
						$update['comment_date_gmt'] = get_gmt_from_date( $update['comment_date'] );
					}

					$platform = rb_social_meta( $comment, 'platform' );
					$handle   = rb_social_meta( $comment, 'handle' );
					if ( isset( $input['platform'] ) && array_key_exists( $input['platform'], rb_social_platforms() ) ) {
						$platform = $input['platform'];
						update_comment_meta( $comment->comment_ID, '_rb_platform', $platform );
					}
					if ( isset( $input['handle'] ) ) {
						$handle = ltrim( sanitize_text_field( $input['handle'] ), '@' );
						update_comment_meta( $comment->comment_ID, '_rb_handle', $handle );
					}
					if ( isset( $input['platform'] ) || isset( $input['handle'] ) ) {
						$update['comment_author_url'] = rb_social_profile_url( $platform, $handle );
					}
					if ( isset( $input['url'] ) ) {
						$url = esc_url_raw( $input['url'] );
						if ( '' === $url ) {
							return new WP_Error( 'rb_social_url', 'That link is not valid.' );
						}
						update_comment_meta( $comment->comment_ID, '_rb_source_url', $url );
					}
					if ( isset( $input['avatar'] ) ) {
						$avatar = '' === $input['avatar'] ? '' : rb_social_store_avatar( esc_url_raw( $input['avatar'] ) );
						update_comment_meta( $comment->comment_ID, '_rb_avatar', esc_url_raw( $avatar ) );
					}

					if ( count( $update ) > 1 ) {
						$result = wp_update_comment( $update, true );
						if ( is_wp_error( $result ) ) {
							return $result;
						}
					}
					clean_comment_cache( $comment->comment_ID );
					return rb_social_reply_data( get_comment( $comment->comment_ID ) );
				},
				'permission_callback' => function () {
					return current_user_can( 'moderate_comments' );
				},
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);

		wp_register_ability(
			'rb-social/remove-reply',
			array(
				'label'               => __( 'Remove a social reply', 'rb-social-replies' ),
				'description'         => 'Move a social reply to the trash, taking it off the blog post. It can be restored from Comments > Trash. Comments nested under it move up to its parent so they stay visible (restoring it does not re-nest them). Only works on social replies, never regular comments.',
				'category'            => 'rb-social',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'id' => array(
							'type'        => 'integer',
							'description' => 'Comment ID of the social reply, from rb-social/list-replies.',
						),
					),
					'required'             => array( 'id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => rb_social_schema_reply(),
				'execute_callback'    => function ( $input ) {
					$comment = get_comment( (int) $input['id'] );
					if ( ! $comment || ! rb_social_is_social( $comment ) ) {
						return new WP_Error( 'rb_social_not_found', 'No social reply with that ID.' );
					}
					if ( ! current_user_can( 'edit_post', $comment->comment_post_ID ) ) {
						return new WP_Error( 'rb_social_forbidden', 'You cannot edit that post.' );
					}
					// Trashing a comment hides everything nested under it; keep those visible.
					foreach ( get_comments(
						array(
							'parent' => $comment->comment_ID,
							'status' => 'all',
						)
					) as $child ) {
						wp_update_comment(
							array(
								'comment_ID'     => $child->comment_ID,
								'comment_parent' => (int) $comment->comment_parent,
							)
						);
					}
					wp_trash_comment( $comment->comment_ID );
					return rb_social_reply_data( get_comment( $comment->comment_ID ) );
				},
				'permission_callback' => function () {
					return current_user_can( 'moderate_comments' );
				},
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => true,
						'idempotent'  => true,
					),
				),
			)
		);
	}
);
