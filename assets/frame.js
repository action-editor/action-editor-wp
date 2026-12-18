/* [action_editor]: asks the site for a launch address when the page loads and frames the editor there. */
( function () {
	'use strict';

	const config = window.actionEditorFrame || {};
	const apiFetch = window.wp.apiFetch;
	const __ = window.wp.i18n.__;

	function status( box, message, retry ) {
		const line = document.createElement( 'p' );
		line.className = 'actioneditor-frame-status';
		line.textContent = message;
		box.replaceChildren( line );
		if ( retry ) {
			const button = document.createElement( 'button' );
			button.type = 'button';
			button.textContent = __( 'Try again', 'action-editor' );
			button.addEventListener( 'click', function () {
				start( box );
			} );
			box.appendChild( button );
		}
	}

	function start( box ) {
		status( box, __( 'Loading the editor…', 'action-editor' ), false );
		apiFetch( {
			path: '/' + config.namespace + '/launch',
			method: 'POST',
			data: {
				attachment: parseInt( box.dataset.attachment, 10 ) || 0,
				project: parseInt( box.dataset.project, 10 ) || 0,
			},
		} )
			.then( function ( result ) {
				const frame = document.createElement( 'iframe' );
				frame.src = result.url;
				frame.title = box.dataset.title || 'Action Editor';
				frame.allow = 'camera; microphone; display-capture; clipboard-write; fullscreen';
				frame.style.width = '100%';
				frame.style.height = ( parseInt( box.dataset.height, 10 ) || 720 ) + 'px';
				frame.style.border = '0';
				box.replaceChildren( frame );
			} )
			.catch( function ( error ) {
				const signedOut = error && ( error.code === 'rest_not_logged_in' || error.code === 'rest_forbidden' || error.code === 'rest_cookie_invalid_nonce' );
				status( box, signedOut ? __( 'Sign in to use the editor.', 'action-editor' ) : ( error && error.message ) || __( 'The editor could not be opened.', 'action-editor' ), ! signedOut );
			} );
	}

	document.querySelectorAll( '.actioneditor-frame' ).forEach( start );
} )();
