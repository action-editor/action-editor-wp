/* Media > Action Editor: opens the editor in its own window, reports what it saved, and shares projects. */
( function () {
	'use strict';

	const config = window.actionEditorAdmin;
	const apiFetch = window.wp.apiFetch;
	const __ = window.wp.i18n.__;
	const sprintf = window.wp.i18n.sprintf;
	const ns = '/' + config.namespace;
	const status = document.getElementById( 'actioneditor-status' );
	const seen = new Set();
	let since = 0;
	let timer = 0;

	function show( nodes, kind ) {
		const line = status.querySelector( 'p' );
		line.replaceChildren( ...nodes );
		status.classList.remove( 'notice-success', 'notice-error' );
		status.classList.add( kind === 'error' ? 'notice-error' : 'notice-success' );
		status.hidden = false;
	}

	/* ---------------------------------------------------------------
	 * Opening the editor, and noticing what it exported.
	 * ------------------------------------------------------------- */

	function addExportRow( file ) {
		const body = document.getElementById( 'actioneditor-exports' );
		if ( ! body ) {
			return;
		}
		const empty = body.querySelector( '.actioneditor-empty' );
		if ( empty ) {
			empty.remove();
		}
		const row = document.createElement( 'tr' );
		const name = document.createElement( 'td' );
		const link = document.createElement( 'a' );
		link.href = file.url;
		link.target = '_blank';
		link.rel = 'noopener';
		link.textContent = file.title;
		name.appendChild( link );
		const when = document.createElement( 'td' );
		when.textContent = new Date( file.date * 1000 ).toLocaleString();
		row.append( name, when );
		body.prepend( row );
	}

	function poll() {
		apiFetch( { path: ns + '/exports?after=' + since } )
			.then( function ( result ) {
				result.exports.forEach( function ( file ) {
					if ( seen.has( file.id ) ) {
						return;
					}
					seen.add( file.id );
					const link = document.createElement( 'a' );
					link.href = file.url;
					link.target = '_blank';
					link.rel = 'noopener';
					link.textContent = file.title;
					show( [ document.createTextNode( __( 'Saved to the Media Library:', 'action-editor' ) + ' ' ), link ] );
					addExportRow( file );
				} );
			} )
			.catch( function () {
				// The next tick tries again.
			} );
	}

	function open( what ) {
		// Opened inside the click, before any request, or the browser blocks it.
		const win = window.open( 'about:blank', 'actioneditor', 'popup,width=1440,height=900' );
		if ( ! win ) {
			show( [ document.createTextNode( __( 'Your browser blocked the editor window. Allow pop-ups for this site and try again.', 'action-editor' ) ) ], 'error' );
			return;
		}
		apiFetch( { path: ns + '/launch', method: 'POST', data: what } )
			.then( function ( result ) {
				if ( ! since ) {
					since = result.now;
				}
				win.location.replace( result.url );
				window.clearInterval( timer );
				timer = window.setInterval( poll, 3000 );
			} )
			.catch( function ( error ) {
				win.close();
				show( [ document.createTextNode( ( error && error.message ) || __( 'The editor could not be opened.', 'action-editor' ) ) ], 'error' );
			} );
	}

	/* ---------------------------------------------------------------
	 * Share dialog.
	 * ------------------------------------------------------------- */

	const dialog = document.getElementById( 'actioneditor-share-dialog' );
	const usersList = document.getElementById( 'actioneditor-share-users' );
	const results = document.getElementById( 'actioneditor-share-results' );
	const search = document.getElementById( 'actioneditor-share-search' );
	const rolesBody = document.querySelector( '#actioneditor-share-roles tbody' );
	const errorLine = document.getElementById( 'actioneditor-share-error' );
	let sharing = 0;
	let people = new Map(); // id -> { id, name, access }
	let searchTimer = 0;

	function accessSelect( value, label, withNone ) {
		const select = document.createElement( 'select' );
		select.setAttribute( 'aria-label', label );
		const options = [];
		if ( withNone ) {
			options.push( [ '', __( 'No access', 'action-editor' ) ] );
		}
		options.push( [ 'viewer', __( 'Can view', 'action-editor' ) ], [ 'editor', __( 'Can edit', 'action-editor' ) ] );
		options.forEach( function ( pair ) {
			const option = document.createElement( 'option' );
			option.value = pair[ 0 ];
			option.textContent = pair[ 1 ];
			select.appendChild( option );
		} );
		select.value = value;
		return select;
	}

	function renderPeople() {
		usersList.replaceChildren();
		if ( ! people.size ) {
			const li = document.createElement( 'li' );
			li.className = 'actioneditor-muted';
			li.textContent = __( 'Not shared with anyone by name.', 'action-editor' );
			usersList.appendChild( li );
			return;
		}
		people.forEach( function ( person ) {
			const li = document.createElement( 'li' );
			const name = document.createElement( 'span' );
			name.textContent = person.name;
			const select = accessSelect( person.access, sprintf( __( 'Access for %s', 'action-editor' ), person.name ), false );
			select.addEventListener( 'change', function () {
				person.access = select.value;
			} );
			const remove = document.createElement( 'button' );
			remove.type = 'button';
			remove.className = 'button-link';
			remove.textContent = __( 'Remove', 'action-editor' );
			remove.addEventListener( 'click', function () {
				people.delete( person.id );
				renderPeople();
			} );
			li.append( name, select, remove );
			usersList.appendChild( li );
		} );
	}

	function renderRoles( shares ) {
		const current = {};
		shares.roles.forEach( function ( entry ) {
			current[ entry.role ] = entry.access;
		} );
		rolesBody.replaceChildren();
		config.roles.forEach( function ( role ) {
			const row = document.createElement( 'tr' );
			const name = document.createElement( 'th' );
			name.scope = 'row';
			name.textContent = role.name;
			const cell = document.createElement( 'td' );
			const select = accessSelect( current[ role.role ] || '', sprintf( __( 'Access for everyone with the role %s', 'action-editor' ), role.name ), true );
			select.dataset.role = role.role;
			cell.appendChild( select );
			row.append( name, cell );
			rolesBody.appendChild( row );
		} );
	}

	function setError( message ) {
		errorLine.textContent = message || '';
		errorLine.hidden = ! message;
	}

	function openShare( id, name ) {
		sharing = id;
		setError( '' );
		search.value = '';
		results.replaceChildren();
		search.disabled = ! config.canSearch;
		document.getElementById( 'actioneditor-share-title' ).textContent = sprintf( __( 'Share “%s”', 'action-editor' ), name );
		apiFetch( { path: ns + '/projects/' + id + '/shares' } )
			.then( function ( shares ) {
				people = new Map();
				shares.users.forEach( function ( user ) {
					people.set( user.id, { id: user.id, name: user.name, access: user.access } );
				} );
				renderPeople();
				renderRoles( shares );
				dialog.showModal();
			} )
			.catch( function ( error ) {
				show( [ document.createTextNode( ( error && error.message ) || __( 'The shares could not be loaded.', 'action-editor' ) ) ], 'error' );
			} );
	}

	function runSearch() {
		const term = search.value.trim();
		apiFetch( { path: ns + '/users?search=' + encodeURIComponent( term ) } )
			.then( function ( result ) {
				results.replaceChildren();
				result.users
					.filter( function ( user ) {
						return ! people.has( user.id );
					} )
					.forEach( function ( user ) {
						const li = document.createElement( 'li' );
						const add = document.createElement( 'button' );
						add.type = 'button';
						add.className = 'button-link';
						add.textContent = sprintf( __( 'Add %s', 'action-editor' ), user.name );
						add.addEventListener( 'click', function () {
							people.set( user.id, { id: user.id, name: user.name, access: 'viewer' } );
							renderPeople();
							li.remove();
						} );
						li.appendChild( add );
						results.appendChild( li );
					} );
			} )
			.catch( function ( error ) {
				setError( error && error.message );
			} );
	}

	function saveShare() {
		const users = [];
		people.forEach( function ( person ) {
			users.push( { id: person.id, access: person.access } );
		} );
		const roles = [];
		rolesBody.querySelectorAll( 'select' ).forEach( function ( select ) {
			if ( select.value ) {
				roles.push( { role: select.dataset.role, access: select.value } );
			}
		} );
		apiFetch( { path: ns + '/projects/' + sharing + '/shares', method: 'PUT', data: { users: users, roles: roles } } )
			.then( function () {
				dialog.close();
				show( [ document.createTextNode( __( 'Sharing saved.', 'action-editor' ) ) ] );
			} )
			.catch( function ( error ) {
				setError( ( error && error.message ) || __( 'Sharing could not be saved.', 'action-editor' ) );
			} );
	}

	if ( dialog ) {
		search.addEventListener( 'input', function () {
			window.clearTimeout( searchTimer );
			searchTimer = window.setTimeout( runSearch, 300 );
		} );
		search.addEventListener( 'focus', function () {
			if ( ! results.childElementCount ) {
				runSearch();
			}
		} );
		document.getElementById( 'actioneditor-share-save' ).addEventListener( 'click', saveShare );
		document.getElementById( 'actioneditor-share-cancel' ).addEventListener( 'click', function () {
			dialog.close();
		} );
	}

	document.addEventListener( 'click', function ( event ) {
		const opener = event.target.closest( '[data-actioneditor-open]' );
		if ( opener ) {
			open( { attachment: parseInt( opener.getAttribute( 'data-actioneditor-open' ), 10 ) || 0 } );
			return;
		}
		const project = event.target.closest( '[data-actioneditor-project]' );
		if ( project ) {
			open( { project: parseInt( project.getAttribute( 'data-actioneditor-project' ), 10 ) || 0 } );
			return;
		}
		const share = event.target.closest( '[data-actioneditor-share]' );
		if ( share ) {
			openShare( parseInt( share.getAttribute( 'data-actioneditor-share' ), 10 ), share.getAttribute( 'data-actioneditor-name' ) || '' );
		}
	} );

	// The editor also says so directly when it can; the poll above does not depend on it.
	window.addEventListener( 'message', function ( event ) {
		if ( event.origin === config.origin && event.data && event.data.type === 'actioneditor:exported' ) {
			poll();
		}
	} );
} )();
