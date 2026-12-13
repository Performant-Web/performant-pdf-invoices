/**
 * WooCommerce → PDF Invoices: the logo picker. Choose an image from the media library, or remove it.
 * Loaded on the settings screen only (Admin\SettingsScreen::enqueue).
 */
( function () {
	const input = document.getElementById( 'perfpdf-logo' );
	const choose = document.getElementById( 'perfpdf-logo-choose' );
	const remove = document.getElementById( 'perfpdf-logo-remove' );
	const preview = document.getElementById( 'perfpdf-logo-preview' );
	if ( ! input || ! choose || ! remove || ! preview || ! window.wp || ! window.wp.media ) {
		return;
	}

	let frame;

	function show( attachment ) {
		const size = attachment.sizes && ( attachment.sizes.medium || attachment.sizes.full );
		const img = document.createElement( 'img' );
		img.src = size ? size.url : attachment.url;
		img.alt = attachment.alt || '';
		img.style.maxWidth = '200px';
		img.style.height = 'auto';
		preview.replaceChildren( img );
	}

	choose.addEventListener( 'click', function () {
		if ( ! frame ) {
			frame = window.wp.media( {
				title: choose.dataset.title,
				button: { text: choose.dataset.button },
				library: { type: 'image' },
				multiple: false,
			} );
			frame.on( 'select', function () {
				const attachment = frame.state().get( 'selection' ).first().toJSON();
				input.value = String( attachment.id );
				show( attachment );
				remove.style.display = '';
			} );
			// Give focus back to the button the frame opened from.
			frame.on( 'close', function () {
				choose.focus();
			} );
		}
		frame.open();
	} );

	remove.addEventListener( 'click', function () {
		input.value = '0';
		preview.replaceChildren();
		remove.style.display = 'none';
		choose.focus();
	} );
} )();
