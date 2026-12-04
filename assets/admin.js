( function () {
	'use strict';

	var box = document.querySelector( '.social-replies-admin' );
	if ( ! box || ! window.socialReplies ) {
		return;
	}

	var i18n = window.socialReplies.i18n;
	var status = box.querySelector( '.social-replies-admin__status' );
	var current = box.querySelector( '.social-replies-admin__current' );

	function field( name ) {
		return box.querySelector( '[data-field="' + name + '"]' );
	}

	function say( text ) {
		status.textContent = text || '';
	}

	function post( action, data ) {
		var body = new FormData();
		body.append( 'action', action );
		body.append( 'post_id', box.dataset.post );
		body.append( 'nonce', box.dataset.nonce );
		Object.keys( data ).forEach( function ( key ) {
			body.append( key, data[ key ] );
		} );
		return fetch( window.socialReplies.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( r ) {
			return r.json();
		} );
	}

	function setFields( data ) {
		[ 'platform', 'name', 'handle', 'text', 'date', 'avatar' ].forEach( function ( key ) {
			if ( data[ key ] ) {
				field( key ).value = data[ key ];
			}
		} );
	}

	box.querySelector( '.social-replies-admin__fetch' ).addEventListener( 'click', function () {
		var url = field( 'url' ).value.trim();
		if ( ! url ) {
			field( 'url' ).focus();
			return;
		}
		say( i18n.fetching );
		post( 'social_replies_fetch', { url: url } )
			.then( function ( res ) {
				if ( ! res.success ) {
					say( ( res.data && res.data.message ) || i18n.nothing );
					return;
				}
				setFields( res.data );
				say( res.data.name || res.data.text ? i18n.fetched : i18n.nothing );
			} )
			.catch( function () {
				say( i18n.nothing );
			} );
	} );

	box.querySelector( '.social-replies-admin__add' ).addEventListener( 'click', function () {
		var data = {};
		[ 'url', 'platform', 'name', 'handle', 'text', 'date', 'avatar' ].forEach( function ( key ) {
			data[ key ] = field( key ).value;
		} );
		if ( ! data.url.trim() ) {
			field( 'url' ).focus();
			return;
		}
		say( i18n.saving );
		post( 'social_replies_add', data ).then( function ( res ) {
			if ( ! res.success ) {
				say( res.data && res.data.message );
				return;
			}
			current.innerHTML = res.data.list;
			box.querySelectorAll( '[data-field]' ).forEach( function ( el ) {
				if ( 'platform' !== el.dataset.field ) {
					el.value = '';
				}
			} );
			say( i18n.saved );
		} );
	} );

	current.addEventListener( 'click', function ( e ) {
		var button = e.target.closest( '.social-replies-admin__remove' );
		if ( ! button || ! window.confirm( i18n.confirm ) ) {
			return;
		}
		post( 'social_replies_remove', { comment_id: button.dataset.id } ).then( function ( res ) {
			if ( res.success ) {
				current.innerHTML = res.data.list;
			} else {
				say( res.data && res.data.message );
			}
		} );
	} );

	// Pick the network from the link as soon as it's pasted.
	field( 'url' ).addEventListener( 'change', function () {
		var host = '';
		try {
			host = new URL( this.value.trim() ).hostname.replace( /^(www\.|mobile\.)/, '' );
		} catch ( err ) {
			return;
		}
		var map = { 'x.com': 'x', 'twitter.com': 'x', 'threads.com': 'threads', 'threads.net': 'threads', 'bsky.app': 'bluesky', 'linkedin.com': 'linkedin' };
		field( 'platform' ).value = map[ host ] || 'other';
	} );
} )();
