/**
 * WooCommerce → PDF Invoices → Support: the "Copy diagnostics" button. Without JavaScript the button stays
 * hidden and the read-only textarea is there to select and copy. Loaded on the Support tab only
 * (Admin\SettingsScreen::enqueue).
 */
( function () {
	const text = document.getElementById( 'perfpdf-diagnostics' );
	const button = document.getElementById( 'perfpdf-copy-diagnostics' );
	const status = document.getElementById( 'perfpdf-copy-status' );
	if ( ! text || ! button || ! status ) {
		return;
	}

	function say( message ) {
		status.textContent = message;
		if ( window.wp && window.wp.a11y && window.wp.a11y.speak ) {
			window.wp.a11y.speak( message );
		}
	}

	// Leave the text selected and ask for the keyboard shortcut.
	function fallback() {
		text.focus();
		text.select();
		say( button.dataset.fallback );
	}

	button.hidden = false;
	button.parentElement.hidden = false;
	button.addEventListener( 'click', function () {
		status.textContent = '';
		if ( ! navigator.clipboard || ! navigator.clipboard.writeText ) {
			fallback();
			return;
		}
		navigator.clipboard.writeText( text.value ).then( function () {
			say( button.dataset.copied );
		}, fallback );
	} );
} )();
