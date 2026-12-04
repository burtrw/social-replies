<?php
/**
 * Abilities, so agents and connectors (MCP, the WordPress.com connector, REST
 * clients) can manage social replies. Each is also available over REST at
 * /wp-json/wp-abilities/v1/abilities/social-replies/<name>/run.
 *
 * All of them need a user who can moderate comments and edit the post.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Find a post from an ID or a link to it.
 */
function social_replies_resolve_post( $input ) {
	$post_id = 0;
	if ( ! empty( $input['post_id'] ) ) {
		$post_id = (int) $input['post_id'];
	} elseif ( ! empty( $input['post_url'] ) ) {
		$post_id = url_to_postid( esc_url_raw( $input['post_url'] ) );
	}
	$post = $post_id ? get_post( $post_id ) : null;
	return ( $post && in_array( $post->post_type, social_replies_post_types(), true ) ) ? $post : null;
}

function social_replies_reply_data( $comment ) {
	return array(
		'id'         => (int) $comment->comment_ID,
		'post_id'    => (int) $comment->comment_post_ID,
		'parent'     => (int) $comment->comment_parent,
		'parent_author' => $comment->comment_parent ? get_comment_author( $comment->comment_parent ) : '',
		'platform'   => social_replies_meta( $comment, 'platform' ),
		'source_url' => social_replies_meta( $comment, 'source_url' ),
		'name'       => $comment->comment_author,
		'handle'     => social_replies_meta( $comment, 'handle' ),
		'text'       => $comment->comment_content,
		'date'       => mysql_to_rfc3339( $comment->comment_date ),
		'avatar'     => social_replies_meta( $comment, 'avatar' ),
		'status'     => '1' === (string) $comment->comment_approved ? 'approved' : ( 'trash' === $comment->comment_approved ? 'trash' : 'pending' ),
		'link'       => get_comment_link( $comment ),
	);
}

function social_replies_can_manage( $input = array() ) {
	if ( ! current_user_can( 'moderate_comments' ) ) {
		return false;
	}
	$post = is_array( $input ) ? social_replies_resolve_post( $input ) : null;
	return $post ? current_user_can( 'edit_post', $post->ID ) : true;
}

function social_replies_schema_reply() {
	return array(
		'type'       => 'object',
		'properties' => array(
			'id'         => array( 'type' => 'integer', 'description' => __( 'Comment ID of the reply.', 'social-replies' ) ),
			'post_id'    => array( 'type' => 'integer' ),
			'parent'     => array( 'type' => 'integer', 'description' => __( 'Comment ID this reply is nested under; 0 when it is top level.', 'social-replies' ) ),
			'parent_author' => array( 'type' => 'string', 'description' => __( 'Name on the parent comment, if any.', 'social-replies' ) ),
			'platform'   => array( 'type' => 'string' ),
			'source_url' => array( 'type' => 'string', 'description' => __( 'Link to the original social post.', 'social-replies' ) ),
			'name'       => array( 'type' => 'string' ),
			'handle'     => array( 'type' => 'string' ),
			'text'       => array( 'type' => 'string' ),
			'date'       => array( 'type' => 'string', 'description' => __( 'When it was posted (site time, RFC 3339).', 'social-replies' ) ),
			'avatar'     => array( 'type' => 'string' ),
			'status'     => array( 'type' => 'string', 'enum' => array( 'approved', 'pending', 'trash' ) ),
			'link'       => array( 'type' => 'string', 'description' => __( 'Where the reply shows on the blog post.', 'social-replies' ) ),
		),
	);
}

function social_replies_schema_post_ref() {
	return array(
		'post_id'  => array(
			'type'        => 'integer',
			'description' => __( 'ID of the blog post. Give this or post_url.', 'social-replies' ),
		),
		'post_url' => array(
			'type'        => 'string',
			'description' => __( 'Link to the blog post on this site. Give this or post_id.', 'social-replies' ),
		),
	);
}

add_action(
	'wp_abilities_api_categories_init',
	function () {
		wp_register_ability_category(
			'social-replies',
			array(
				'label'       => __( 'Social replies', 'social-replies' ),
				'description' => __( 'Posts, comments and replies on social networks and forums that link to a blog post, shown on the post as labeled comments.', 'social-replies' ),
			)
		);
	}
);

add_action(
	'wp_abilities_api_init',
	function () {
		$platforms = array_keys( social_replies_platforms() );

		wp_register_ability(
			'social-replies/fetch-link',
			array(
				'label'               => __( 'Preview a social post link', 'social-replies' ),
				'description'         => __( 'Read what a network publicly shares about a social post, without saving anything: platform, name, handle, text, date and photo. Use before social-replies/add-reply to check details. What each network fills in:', 'social-replies' ) . ' ' . social_replies_fetch_summary(),
				'category'            => 'social-replies',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'url' => array(
							'type'        => 'string',
							'description' => __( 'Link to the post, comment or reply, e.g. https://www.reddit.com/r/name/comments/abc123/title/', 'social-replies' ),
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
					return social_replies_fetch( esc_url_raw( $input['url'] ) );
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
			'social-replies/list-replies',
			array(
				'label'               => __( 'List social replies on a post', 'social-replies' ),
				'description'         => __( 'List the social replies (posts and comments from other networks) shown on a blog post, oldest first. Includes ones that are pending; add include_trash to see trashed ones too.', 'social-replies' ),
				'category'            => 'social-replies',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => social_replies_schema_post_ref() + array(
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
							'items' => social_replies_schema_reply(),
						),
					),
				),
				'execute_callback'    => function ( $input ) {
					$post = social_replies_resolve_post( $input );
					if ( ! $post ) {
						return new WP_Error( 'social_replies_no_post', __( 'No blog post found for that post_id or post_url.', 'social-replies' ) );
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
								'type'    => SOCIAL_REPLIES_TYPE,
								'status'  => $status,
							)
						) as $comment ) {
							$replies[] = social_replies_reply_data( $comment );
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
				'permission_callback' => 'social_replies_can_manage',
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
			'social-replies/add-reply',
			array(
				'label'               => __( 'Add a social reply to a post', 'social-replies' ),
				'description'         => __( 'Show a post, comment or reply from a social network or forum (Reddit, Bluesky, Mastodon, Hacker News, etc.) on a blog post, as a labeled comment that links to the original. It goes live right away. Details are fetched from the link (see social-replies/fetch-link); any field you pass replaces the fetched value. Leave text empty for a share with no comment. Give parent (a comment ID from this post, e.g. from social-replies/list-replies or the post\'s comments) to nest it as a reply to that comment; leave it out for top level. Refuses a link already added to the same post.', 'social-replies' ),
				'category'            => 'social-replies',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => social_replies_schema_post_ref() + array(
						'url'      => array(
							'type'        => 'string',
							'description' => __( 'Link to the social post or reply.', 'social-replies' ),
						),
						'parent'   => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => __( 'Comment ID on the same post to nest this under. 0 or omitted: top level.', 'social-replies' ),
						),
						'platform' => array(
							'type' => 'string',
							'enum' => $platforms,
						),
						'name'     => array( 'type' => 'string' ),
						'handle'   => array(
							'type'        => 'string',
							'description' => __( 'Without @ or u/.', 'social-replies' ),
						),
						'text'     => array( 'type' => 'string' ),
						'date'     => array(
							'type'        => 'string',
							'description' => __( 'When it was posted, site time, e.g. 2026-12-03T14:30. Defaults to the fetched date, or now.', 'social-replies' ),
						),
						'avatar'   => array(
							'type'        => 'string',
							'description' => __( 'Photo URL. A copy is saved on this site.', 'social-replies' ),
						),
					),
					'required'             => array( 'url' ),
					'additionalProperties' => false,
				),
				'output_schema'       => social_replies_schema_reply(),
				'execute_callback'    => function ( $input ) {
					$post = social_replies_resolve_post( $input );
					if ( ! $post ) {
						return new WP_Error( 'social_replies_no_post', __( 'No blog post found for that post_id or post_url.', 'social-replies' ) );
					}
					$url = esc_url_raw( $input['url'] );
					foreach ( get_comments(
						array(
							'post_id'    => $post->ID,
							'type'       => SOCIAL_REPLIES_TYPE,
							'status'     => 'all',
							'meta_key'   => '_social_reply_source_url', // phpcs:ignore WordPress.DB.SlowDBQuery
							'meta_value' => $url, // phpcs:ignore WordPress.DB.SlowDBQuery
						)
					) as $existing ) {
						return new WP_Error( 'social_replies_duplicate', sprintf( /* translators: %d: comment ID */ __( 'That link is already on this post as reply %d.', 'social-replies' ), $existing->comment_ID ) );
					}
					$fields           = social_replies_fetch( $url );
					$fields['parent'] = isset( $input['parent'] ) ? (int) $input['parent'] : 0;
					foreach ( array( 'platform', 'name', 'handle', 'text', 'date', 'avatar' ) as $key ) {
						if ( isset( $input[ $key ] ) ) {
							$fields[ $key ] = (string) $input[ $key ];
						}
					}
					$comment_id = social_replies_add( $post->ID, $fields );
					if ( is_wp_error( $comment_id ) ) {
						return $comment_id;
					}
					return social_replies_reply_data( get_comment( $comment_id ) );
				},
				'permission_callback' => 'social_replies_can_manage',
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
			'social-replies/update-reply',
			array(
				'label'               => __( 'Update a social reply', 'social-replies' ),
				'description'         => __( 'Change a social reply already on a post. Only the fields you pass change. Use parent to move it: a comment ID on the same post nests it under that comment, 0 makes it top level. A reply cannot be nested under itself or under one of its own replies. Changing url does not re-fetch details; pass the fields you want.', 'social-replies' ),
				'category'            => 'social-replies',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'id'       => array(
							'type'        => 'integer',
							'description' => __( 'Comment ID of the social reply, from social-replies/list-replies.', 'social-replies' ),
						),
						'parent'   => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => __( 'Comment ID on the same post to nest it under; 0 for top level.', 'social-replies' ),
						),
						'url'      => array(
							'type'        => 'string',
							'description' => __( 'Link to the original social post.', 'social-replies' ),
						),
						'platform' => array(
							'type' => 'string',
							'enum' => $platforms,
						),
						'name'     => array( 'type' => 'string' ),
						'handle'   => array(
							'type'        => 'string',
							'description' => __( 'Without @ or u/.', 'social-replies' ),
						),
						'text'     => array( 'type' => 'string' ),
						'date'     => array(
							'type'        => 'string',
							'description' => __( 'When it was posted, site time, e.g. 2026-12-03T14:30.', 'social-replies' ),
						),
						'avatar'   => array(
							'type'        => 'string',
							'description' => __( 'Photo URL; empty string to use the network logo. A copy is saved on this site.', 'social-replies' ),
						),
					),
					'required'             => array( 'id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => social_replies_schema_reply(),
				'execute_callback'    => function ( $input ) {
					$comment = get_comment( (int) $input['id'] );
					if ( ! $comment || ! social_replies_is_social( $comment ) ) {
						return new WP_Error( 'social_replies_not_found', __( 'No social reply with that ID.', 'social-replies' ) );
					}
					if ( ! current_user_can( 'edit_post', $comment->comment_post_ID ) ) {
						return new WP_Error( 'social_replies_forbidden', __( 'You cannot edit that post.', 'social-replies' ) );
					}

					$update = array( 'comment_ID' => (int) $comment->comment_ID );
					if ( isset( $input['parent'] ) ) {
						$parent = social_replies_check_parent( $comment->comment_post_ID, $input['parent'], $comment->comment_ID );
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
							return new WP_Error( 'social_replies_date', __( 'Could not read that date.', 'social-replies' ) );
						}
						$update['comment_date']     = gmdate( 'Y-m-d H:i:s', $time );
						$update['comment_date_gmt'] = get_gmt_from_date( $update['comment_date'] );
					}

					$platform = social_replies_meta( $comment, 'platform' );
					$handle   = social_replies_meta( $comment, 'handle' );
					if ( isset( $input['platform'] ) && array_key_exists( $input['platform'], social_replies_platforms() ) ) {
						$platform = $input['platform'];
						update_comment_meta( $comment->comment_ID, '_social_reply_platform', $platform );
					}
					if ( isset( $input['handle'] ) ) {
						$handle = social_replies_clean_handle( $input['handle'] );
						update_comment_meta( $comment->comment_ID, '_social_reply_handle', $handle );
					}
					if ( isset( $input['platform'] ) || isset( $input['handle'] ) ) {
						$update['comment_author_url'] = social_replies_profile_url( $platform, $handle );
					}
					if ( isset( $input['url'] ) ) {
						$url = esc_url_raw( $input['url'] );
						if ( '' === $url ) {
							return new WP_Error( 'social_replies_url', __( 'That link is not valid.', 'social-replies' ) );
						}
						update_comment_meta( $comment->comment_ID, '_social_reply_source_url', $url );
					}
					if ( isset( $input['avatar'] ) ) {
						social_replies_set_avatar( $comment->comment_ID, esc_url_raw( $input['avatar'] ) );
					}

					if ( count( $update ) > 1 ) {
						$result = wp_update_comment( $update, true );
						if ( is_wp_error( $result ) ) {
							return $result;
						}
					}
					clean_comment_cache( $comment->comment_ID );
					return social_replies_reply_data( get_comment( $comment->comment_ID ) );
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
			'social-replies/remove-reply',
			array(
				'label'               => __( 'Remove a social reply', 'social-replies' ),
				'description'         => __( 'Move a social reply to the trash, taking it off the blog post. It can be restored from Comments > Trash. Comments nested under it move up to its parent so they stay visible (restoring it does not re-nest them). Only works on social replies, never regular comments.', 'social-replies' ),
				'category'            => 'social-replies',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'id' => array(
							'type'        => 'integer',
							'description' => __( 'Comment ID of the social reply, from social-replies/list-replies.', 'social-replies' ),
						),
					),
					'required'             => array( 'id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => social_replies_schema_reply(),
				'execute_callback'    => function ( $input ) {
					$comment = get_comment( (int) $input['id'] );
					if ( ! $comment || ! social_replies_is_social( $comment ) ) {
						return new WP_Error( 'social_replies_not_found', __( 'No social reply with that ID.', 'social-replies' ) );
					}
					if ( ! current_user_can( 'edit_post', $comment->comment_post_ID ) ) {
						return new WP_Error( 'social_replies_forbidden', __( 'You cannot edit that post.', 'social-replies' ) );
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
					return social_replies_reply_data( get_comment( $comment->comment_ID ) );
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
