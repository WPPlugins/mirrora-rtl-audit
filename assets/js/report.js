/**
 * Mirrora RTL Audit – report screen: filters, copy buttons, CSV export.
 */
( function () {
	'use strict';

	const i18n = window.wp && window.wp.i18n;
	const __ = i18n ? i18n.__ : ( s ) => s;
	const sprintf = i18n ? i18n.sprintf : ( s, ...a ) => s.replace( /%(\d\$)?[sd]/g, () => a.shift() );

	const rows = Array.from( document.querySelectorAll( '.rtld-table tbody tr' ) );
	if ( ! rows.length ) {
		return;
	}

	const sev = document.getElementById( 'rtld-filter-sev' );
	const source = document.getElementById( 'rtld-filter-source' );
	const search = document.getElementById( 'rtld-search' );
	const covered = document.getElementById( 'rtld-show-covered' );
	const count = document.getElementById( 'rtld-count' );

	function apply() {
		const q = search.value.trim().toLowerCase();
		let shown = 0;
		rows.forEach( ( tr ) => {
			const d = tr.dataset;
			const visible =
				( ! sev.value || d.sev === sev.value ) &&
				( ! source.value || d.source === source.value ) &&
				( covered.checked || d.covered !== '1' ) &&
				( ! q || ( d.loc + ' ' + d.selector + ' ' + d.decl ).toLowerCase().includes( q ) );
			tr.hidden = ! visible;
			// Zebra by visible position: nth-child striping breaks when rows are hidden.
			tr.classList.toggle( 'rtld-alt', visible && shown % 2 === 1 );
			shown += visible ? 1 : 0;
		} );
		/* translators: 1: rows shown, 2: total rows. */
		count.textContent = sprintf( __( 'Showing %1$d of %2$d', 'mirrora-rtl-audit' ), shown, rows.length );
	}

	let t = 0;
	[ sev, source, covered ].forEach( ( c ) => c.addEventListener( 'change', apply ) );
	search.addEventListener( 'input', () => {
		window.clearTimeout( t );
		t = window.setTimeout( apply, 120 );
	} );
	apply();

	function copied( btn, ok ) {
		btn.dataset.label = btn.dataset.label || btn.textContent;
		btn.textContent = ok ? __( 'Copied', 'mirrora-rtl-audit' ) : __( 'Copy failed', 'mirrora-rtl-audit' );
		window.clearTimeout( btn.rtldTimer );
		btn.rtldTimer = window.setTimeout( () => {
			btn.textContent = btn.dataset.label;
		}, 1200 );
	}

	// navigator.clipboard only exists on HTTPS; plain-http admins get the textarea route.
	function legacyCopy( text ) {
		const ta = document.createElement( 'textarea' );
		ta.value = text;
		ta.setAttribute( 'readonly', '' );
		ta.style.position = 'fixed';
		ta.style.opacity = '0';
		document.body.appendChild( ta );
		ta.select();
		let ok = false;
		try {
			ok = document.execCommand( 'copy' );
		} catch ( err ) {}
		ta.remove();
		return ok;
	}

	document.addEventListener( 'click', ( e ) => {
		const btn = e.target.closest( '.rtld-copy' );
		if ( ! btn ) {
			return;
		}
		const text = btn.closest( 'tr' ).dataset.fix;
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( text ).then(
				() => copied( btn, true ),
				() => copied( btn, legacyCopy( text ) )
			);
		} else {
			copied( btn, legacyCopy( text ) );
			btn.focus();
		}
	} );

	document.getElementById( 'rtld-export' ).addEventListener( 'click', () => {
		// Values come from third-party CSS: a leading = + - @ would run as a spreadsheet formula.
		const esc = ( v ) => {
			v = String( v );
			if ( /^[=+\-@\t\r]/.test( v ) ) {
				v = "'" + v;
			}
			return '"' + v.replace( /"/g, '""' ) + '"';
		};
		const lines = [ [ 'severity', 'source', 'location', 'selector', 'found', 'suggested_fix', 'covered' ].join( ',' ) ];
		// All rows, not just the filtered ones, so the "covered" column means something.
		rows.forEach( ( tr ) => {
			const d = tr.dataset;
			lines.push( [ d.sev, d.source, d.loc, d.selector, d.decl, d.fix, d.covered === '1' ? 'yes' : 'no' ].map( esc ).join( ',' ) );
		} );
		const blob = new Blob( [ '\uFEFF' + lines.join( '\r\n' ) ], { type: 'text/csv;charset=utf-8' } );
		const url = URL.createObjectURL( blob );
		const a = document.createElement( 'a' );
		a.href = url;
		a.download = 'mirrora-rtl-audit-report.csv';
		document.body.appendChild( a );
		a.click();
		a.remove();
		window.setTimeout( () => URL.revokeObjectURL( url ), 1000 );
	} );
}() );
