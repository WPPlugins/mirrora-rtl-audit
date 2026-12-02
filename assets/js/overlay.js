/**
 * Mirrora RTL Audit – front-end page audit.
 *
 * Runs only for users with the Mirrora RTL Audit capability who turned the audit on.
 * Read-only: inspects the rendered page and draws highlight boxes; never changes page styles.
 */
( function () {
	'use strict';

	const i18n = window.wp && window.wp.i18n;
	const __ = i18n ? i18n.__ : ( s ) => s;
	const _n = i18n ? i18n._n : ( one, many, n ) => ( n === 1 ? one : many );
	const sprintf = i18n ? i18n.sprintf : ( s, ...a ) => s.replace( /%(\d\$)?[sd]/g, () => a.shift() );
	const cfg = window.rtldOverlay || {};

	const MAX_PER_CHECK = 50; // Per check, so one noisy check cannot hide the others.
	const RTL_CHAR = /[\u0600-\u08FF\uFB50-\uFDFF\uFE70-\uFEFF]/;
	const ARABIC_CHAR = /[؀-ۿݐ-ݿࢠ-ࣿﭐ-﷿ﹰ-﻿]/;
	const LTR_CHAR = /[A-Za-zÀ-ɏ]/;
	const WESTERN_DIGIT = /[0-9]/;
	const EASTERN_DIGIT = /[٠-٩۰-۹]/;
	const LTR_FIELD_TYPES = [ 'email', 'url', 'tel', 'number', 'password' ];
	const ICON_RE = /(?:^|[\s_-])(?:arrow|chevron|caret|angle|long-arrow)[-_]?(?:left|right|forward|back|next|prev)|(?:^|[\s_-])(?:icon[-_])?(?:next|prev|previous|forward)(?:$|[\s_-])/i;
	const SKIP_TAGS = new Set( [ 'SCRIPT', 'STYLE', 'NOSCRIPT', 'TEMPLATE', 'IFRAME', 'OBJECT', 'HEAD', 'META', 'LINK', 'BR' ] );

	// Popular Google/web fonts that ship no Arabic glyphs.
	const LATIN_ONLY_FONTS = new Set( [
		'poppins', 'montserrat', 'inter', 'roboto', 'open sans', 'lato', 'raleway', 'oswald',
		'playfair display', 'nunito', 'nunito sans', 'work sans', 'dm sans', 'manrope', 'rubik',
		'outfit', 'space grotesk', 'source sans pro', 'source sans 3', 'barlow', 'mulish',
		'quicksand', 'josefin sans', 'bebas neue', 'archivo', 'lexend', 'plus jakarta sans',
		'urbanist', 'figtree', 'sora', 'jost', 'kanit', 'karla', 'heebo', 'assistant',
		'helvetica', 'helvetica neue', 'futura', 'proxima nova', 'gilroy', 'avenir', 'avenir next',
	] );
	// Fonts (or generic system stacks) that do render Arabic.
	const ARABIC_FONTS = new Set( [
		'cairo', 'tajawal', 'almarai', 'ibm plex sans arabic', 'noto sans arabic', 'noto kufi arabic',
		'noto naskh arabic', 'amiri', 'changa', 'el messiri', 'readex pro', 'alexandria', 'harmattan',
		'lalezar', 'markazi text', 'reem kufi', 'scheherazade new', 'vazirmatn', 'mada', 'lateef',
		'baloo bhaijaan 2', 'aref ruqaa', 'zain', 'kufam', 'marhey', 'rubik arabic', 'thmanyah sans',
		'ge ss two', 'dubai', 'segoe ui', 'tahoma', 'arial', 'sf arabic', 'geeza pro', 'droid arabic kufi',
		'droid arabic naskh', 'frutiger arabic', 'system-ui', '-apple-system', 'blinkmacsystemfont',
	] );

	const CHECKS = {
		'text-align': {
			sev: 'high',
			label: __( 'Physical text alignment', 'mirrora-rtl-audit' ),
			help: __( 'RTL text is aligned with text-align: left. Use text-align: start.', 'mirrora-rtl-audit' ),
		},
		'letter-spacing': {
			sev: 'high',
			label: __( 'Letter-spacing on Arabic text', 'mirrora-rtl-audit' ),
			help: __( 'Letter-spacing breaks the joins between Arabic letters. Set letter-spacing: 0 for Arabic.', 'mirrora-rtl-audit' ),
		},
		punctuation: {
			sev: 'medium',
			label: __( 'Punctuation on the wrong side', 'mirrora-rtl-audit' ),
			help: __( 'Latin text or a number inside RTL content starts or ends with punctuation (+, ., !), which displays on the wrong side. Add dir="ltr" or wrap it in <bdi>.', 'mirrora-rtl-audit' ),
		},
		'input-dir': {
			sev: 'medium',
			label: __( 'LTR field shown right-to-left', 'mirrora-rtl-audit' ),
			help: __( 'Email, URL, phone and number fields should have dir="ltr" so what people type displays correctly.', 'mirrora-rtl-audit' ),
		},
		icon: {
			sev: 'medium',
			label: __( 'Directional icon not mirrored', 'mirrora-rtl-audit' ),
			help: __( 'This arrow or chevron likely points the wrong way in RTL. Mirror it with [dir="rtl"] … { transform: scaleX(-1); } or swap the icon.', 'mirrora-rtl-audit' ),
		},
		'mixed-bidi': {
			sev: 'low',
			label: __( 'Mixed-direction text', 'mirrora-rtl-audit' ),
			help: __( 'Arabic and Latin text are mixed next to punctuation, so the order can scramble. Wrap the Latin part in <bdi>.', 'mirrora-rtl-audit' ),
		},
		font: {
			sev: 'low',
			label: __( 'Arabic text uses a fallback font', 'mirrora-rtl-audit' ),
			help: __( 'The font stack starts with a Latin-only font and has no Arabic font, so Arabic renders in the system default.', 'mirrora-rtl-audit' ),
		},
		digits: {
			sev: 'low',
			label: __( 'Mixed digit systems', 'mirrora-rtl-audit' ),
			help: __( 'Western (123) and Arabic-Indic (١٢٣) digits are mixed in the same text.', 'mirrora-rtl-audit' ),
		},
	};

	const csCache = new Map();
	const cs = ( el ) => {
		let s = csCache.get( el );
		if ( ! s ) {
			s = window.getComputedStyle( el );
			csCache.set( el, s );
		}
		return s;
	};

	function ownText( el ) {
		let t = '';
		for ( const n of el.childNodes ) {
			if ( n.nodeType === 3 ) {
				t += n.nodeValue;
			}
		}
		return t.replace( /\s+/g, ' ' ).trim();
	}

	function isVisible( el ) {
		if ( ! el.getClientRects().length ) {
			return false;
		}
		const s = cs( el );
		return s.visibility !== 'hidden' && s.display !== 'none' && parseFloat( s.opacity ) > 0;
	}

	function isOurs( el ) {
		return !! el.closest( '#rtld-panel, #rtld-layer, #wpadminbar' );
	}

	// Walk up while the parent has the same computed value: that ancestor is where the style comes from.
	function originOf( el, prop ) {
		const value = cs( el )[ prop ];
		let cur = el;
		while ( cur.parentElement && cur.parentElement !== document.body && cs( cur.parentElement )[ prop ] === value ) {
			cur = cur.parentElement;
		}
		return cur;
	}

	function isMirrored( el ) {
		const parseA = ( t ) => {
			if ( ! t || t === 'none' ) {
				return 1;
			}
			const m = t.match( /matrix(?:3d)?\(([^,]+)/ );
			return m ? parseFloat( m[ 1 ] ) : 1;
		};
		let cur = el;
		for ( let i = 0; i < 4 && cur && cur !== document.body; i++ ) {
			if ( parseA( cs( cur ).transform ) < 0 || String( cs( cur ).scale || '' ).trim().startsWith( '-' ) ) {
				return true;
			}
			cur = cur.parentElement;
		}
		for ( const pseudo of [ '::before', '::after' ] ) {
			if ( parseA( window.getComputedStyle( el, pseudo ).transform ) < 0 ) {
				return true;
			}
		}
		return false;
	}

	function fontFamilies( stack ) {
		return stack.split( ',' ).map( ( f ) => f.trim().replace( /^["']|["']$/g, '' ).toLowerCase() );
	}

	function audit() {
		csCache.clear();
		const issues = [];
		const seen = new Set();
		const fontStacks = new Set();
		const digits = { western: 0, eastern: 0 };
		const perCheck = {};
		let capped = false;
		const pageRtl = cs( document.documentElement ).direction === 'rtl' || cs( document.body ).direction === 'rtl';

		const add = ( check, el, detail ) => {
			const key = check + '|' + ( el.__rtldId || ( el.__rtldId = Math.random().toString( 36 ).slice( 2 ) ) );
			if ( seen.has( key ) ) {
				return;
			}
			if ( ( perCheck[ check ] || 0 ) >= MAX_PER_CHECK ) {
				capped = true;
				return;
			}
			perCheck[ check ] = ( perCheck[ check ] || 0 ) + 1;
			seen.add( key );
			issues.push( { check, el, detail: detail || '' } );
		};

		for ( const el of document.body.querySelectorAll( '*' ) ) {
			if ( SKIP_TAGS.has( el.tagName ) || isOurs( el ) || ! isVisible( el ) ) {
				continue;
			}
			const s = cs( el );
			const rtl = s.direction === 'rtl';
			const inSvg = el.tagName.toLowerCase() !== 'svg' && !! el.closest( 'svg' );

			// Fields that hold LTR data.
			if ( rtl && el.tagName === 'INPUT' && LTR_FIELD_TYPES.includes( ( el.type || '' ).toLowerCase() ) && ! el.hasAttribute( 'dir' ) ) {
				add( 'input-dir', el, 'type="' + el.type + '"' );
			}

			// Directional icons.
			if ( rtl && /^(I|SPAN|SVG|IMG|svg)$/.test( el.tagName ) && ! inSvg ) {
				const hint = ( el.getAttribute( 'class' ) || '' ) + ' ' + ( el.tagName === 'IMG' ? ( el.getAttribute( 'src' ) || '' ).split( '/' ).pop() : '' ); // Not alt text: prose like "forward-looking" is not an arrow.
				if ( ICON_RE.test( hint ) && ! isMirrored( el ) ) {
					add( 'icon', el, hint.trim().slice( 0, 80 ) );
				}
			}

			if ( inSvg ) {
				continue;
			}
			const text = ownText( el );
			if ( text.length < 2 ) {
				continue;
			}
			const hasRtl = RTL_CHAR.test( text );
			const hasArabic = ARABIC_CHAR.test( text );
			const hasLtr = LTR_CHAR.test( text );

			if ( hasRtl && rtl && s.textAlign === 'left' ) {
				const origin = originOf( el, 'textAlign' );
				add( 'text-align', origin );
			}

			if ( hasArabic && s.letterSpacing !== 'normal' && parseFloat( s.letterSpacing ) !== 0 ) {
				add( 'letter-spacing', originOf( el, 'letterSpacing' ), 'letter-spacing: ' + s.letterSpacing );
			}

			if ( rtl && ! hasRtl && ( hasLtr || WESTERN_DIGIT.test( text ) ) && ! el.hasAttribute( 'dir' ) ) {
				// % $ # stay attached to an adjacent number (UAX #9 W5) and balanced brackets pair up, so neither is flagged.
				const startsNeutral = /^(?:[+@\-–—]|[#$](?=\s*[A-Za-z]))\s*[A-Za-z0-9]/.test( text );
				const endsNeutral = /[A-Za-z0-9][^A-Za-z0-9\s]*[.!?:;,]$/.test( text );
				if ( startsNeutral || endsNeutral ) {
					add( 'punctuation', el, '“' + text.slice( 0, 60 ) + '”' );
				}
			}

			if ( rtl && hasRtl && hasLtr && /[A-Za-z0-9][.!?:)\]](?=\s|$)|[([][A-Za-z0-9]/.test( text ) && ! el.querySelector( 'bdi, [dir]' ) ) {
				add( 'mixed-bidi', el, '“' + text.slice( 0, 60 ) + '”' );
			}

			if ( hasArabic ) {
				const stack = s.fontFamily;
				const fams = fontFamilies( stack );
				if ( LATIN_ONLY_FONTS.has( fams[ 0 ] ) && ! fams.some( ( f ) => ARABIC_FONTS.has( f ) ) && ! fontStacks.has( stack ) ) {
					fontStacks.add( stack );
					add( 'font', el, 'font-family: ' + stack );
				}
				const w = WESTERN_DIGIT.test( text );
				const e = EASTERN_DIGIT.test( text );
				digits.western += w ? 1 : 0;
				digits.eastern += e ? 1 : 0;
				if ( w && e ) {
					add( 'digits', el, '“' + text.slice( 0, 60 ) + '”' );
				}
			}
		}

		return { issues, pageRtl, digits, capped };
	}

	/* ---------- UI ---------- */

	let layer = null;
	let panel = null;
	let state = null;
	const hidden = new Set();

	function el( tag, attrs, children ) {
		const node = document.createElement( tag );
		Object.entries( attrs || {} ).forEach( ( [ k, v ] ) => {
			if ( k === 'text' ) {
				node.textContent = v;
			} else if ( k.startsWith( 'on' ) ) {
				node.addEventListener( k.slice( 2 ), v );
			} else {
				node.setAttribute( k, v );
			}
		} );
		( children || [] ).forEach( ( c ) => c && node.appendChild( c ) );
		return node;
	}

	function drawBoxes() {
		if ( ! layer ) {
			layer = el( 'div', { id: 'rtld-layer', 'aria-hidden': 'true' } );
			document.body.appendChild( layer );
		}
		layer.textContent = '';
		// Boxes are placed relative to the layer, wherever a positioned body or the admin bar margin puts it.
		const origin = layer.getBoundingClientRect();
		state.issues.forEach( ( issue, i ) => {
			if ( hidden.has( issue.check ) ) {
				return;
			}
			const r = issue.el.getBoundingClientRect();
			if ( ! r.width && ! r.height ) {
				return;
			}
			const box = el( 'div', {
				// A box over most of the viewport (a rule set on body) is outlined only, not tinted.
				class: 'rtld-box rtld-sev-' + CHECKS[ issue.check ].sev + ( r.width * r.height > window.innerWidth * window.innerHeight * 0.6 ? ' rtld-box--page' : '' ),
				'data-index': String( i + 1 ),
			} );
			// getBoundingClientRect is physical, so physical left/top are correct here.
			box.style.left = ( r.left - origin.left ) + 'px';
			box.style.top = ( r.top - origin.top ) + 'px';
			box.style.width = r.width + 'px';
			box.style.height = r.height + 'px';
			layer.appendChild( box );
		} );
	}

	function focusIssue( issue ) {
		const calm = window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;
		issue.el.scrollIntoView( { behavior: calm ? 'auto' : 'smooth', block: 'center' } );
		issue.el.classList.add( 'rtld-flash' );
		window.setTimeout( () => issue.el.classList.remove( 'rtld-flash' ), 1600 );
	}

	function setCollapsed( collapsed ) {
		panel.classList.toggle( 'is-collapsed', collapsed );
		panel.querySelector( '.rtld-icon-btn' ).setAttribute( 'aria-expanded', collapsed ? 'false' : 'true' );
	}

	function renderPanel() {
		// The panel is rebuilt, so carry keyboard focus and the collapsed state over.
		const wasCollapsed = !! panel && panel.classList.contains( 'is-collapsed' );
		const active = panel && panel.contains( document.activeElement ) ? document.activeElement.getAttribute( 'data-rtld-key' ) : null;
		if ( panel ) {
			panel.remove();
		}
		const counts = {};
		state.issues.forEach( ( i ) => {
			counts[ i.check ] = ( counts[ i.check ] || 0 ) + 1;
		} );

		const dirNote = state.pageRtl
			? ( cfg.forcedRtl ? __( 'RTL preview (forced for you only)', 'mirrora-rtl-audit' ) : __( 'Page direction: RTL', 'mirrora-rtl-audit' ) )
			: __( 'Page direction: LTR. Turn on “Preview site in RTL” in the admin bar for a full audit.', 'mirrora-rtl-audit' );

		const chips = Object.keys( CHECKS )
			.filter( ( k ) => counts[ k ] )
			.map( ( k ) => el( 'button', {
				type: 'button',
				class: 'rtld-chip rtld-sev-' + CHECKS[ k ].sev + ( hidden.has( k ) ? ' is-off' : '' ),
				'aria-pressed': hidden.has( k ) ? 'false' : 'true',
				'data-rtld-key': 'chip-' + k,
				title: CHECKS[ k ].help,
				onclick: () => {
					if ( hidden.has( k ) ) {
						hidden.delete( k );
					} else {
						hidden.add( k );
					}
					drawBoxes();
					renderPanel();
				},
			}, [ el( 'span', { text: CHECKS[ k ].label } ), el( 'b', { text: String( counts[ k ] ) } ) ] ) );

		const list = el( 'ol', { class: 'rtld-list' } );
		state.issues.forEach( ( issue, i ) => {
			if ( hidden.has( issue.check ) ) {
				return;
			}
			const c = CHECKS[ issue.check ];
			list.appendChild( el( 'li', {}, [
				el( 'button', { type: 'button', class: 'rtld-item', onclick: () => focusIssue( issue ) }, [
					el( 'span', { class: 'rtld-dot rtld-sev-' + c.sev } ),
					el( 'span', { class: 'rtld-num', text: String( i + 1 ) } ), // Same number as the box on the page.
					el( 'span', { class: 'rtld-item__body' }, [
						el( 'strong', { text: c.label } ),
						el( 'span', { class: 'rtld-item__help', text: c.help } ),
						issue.detail ? el( 'code', { text: issue.detail } ) : null,
					] ),
				] ),
			] ) );
		} );

		const digitNote = state.digits.western || state.digits.eastern
			? el( 'p', {
				class: 'rtld-note',
				/* translators: 1: count of Arabic text blocks with Western digits, 2: count with Arabic-Indic digits. */
				text: sprintf( __( 'Digits in Arabic text: %1$d with Western (123), %2$d with Arabic-Indic (١٢٣).', 'mirrora-rtl-audit' ), state.digits.western, state.digits.eastern ),
			} )
			: null;

		const body = state.issues.length
			? [ el( 'div', { class: 'rtld-chips' }, chips ), list ]
			: [ el( 'p', { class: 'rtld-ok', text: __( 'No RTL issues found on this page.', 'mirrora-rtl-audit' ) } ) ];

		panel = el( 'section', {
			id: 'rtld-panel',
			// The panel follows the UI language, so a forced RTL preview of an English site keeps an LTR panel.
			dir: cfg.isRtl && ! cfg.forcedRtl ? 'rtl' : 'ltr',
			// In a forced preview the page content starts on the right, so the LTR panel sits on the left, clear of it.
			class: cfg.forcedRtl ? 'rtld-panel--preview' : '',
			role: 'region',
			'aria-label': __( 'Mirrora RTL Audit panel', 'mirrora-rtl-audit' ),
		}, [
			el( 'header', { class: 'rtld-head' }, [
				el( 'strong', { text: __( 'Mirrora RTL Audit', 'mirrora-rtl-audit' ) } ),
				el( 'span', {
					class: 'rtld-total',
					/* translators: %d: number of issues. */
					text: sprintf( _n( '%d issue', '%d issues', state.issues.length, 'mirrora-rtl-audit' ), state.issues.length ),
				} ),
				el( 'button', {
					type: 'button',
					class: 'rtld-icon-btn',
					'aria-expanded': 'true',
					'aria-label': __( 'Collapse', 'mirrora-rtl-audit' ),
					'data-rtld-key': 'collapse',
					text: '–',
					onclick: () => setCollapsed( ! panel.classList.contains( 'is-collapsed' ) ),
				} ),
			] ),
			el( 'div', { class: 'rtld-body' }, [
				el( 'p', { class: 'rtld-note', text: dirNote } ),
				digitNote,
				...body,
				state.capped
					? el( 'p', {
						class: 'rtld-note',
						/* translators: %d: maximum number of issues listed for each type of issue. */
						text: sprintf( __( 'Showing the first %d issues of each type.', 'mirrora-rtl-audit' ), MAX_PER_CHECK ),
					} )
					: null,
			] ),
			el( 'footer', { class: 'rtld-foot' }, [
				el( 'button', { type: 'button', class: 'rtld-btn', 'data-rtld-key': 'rerun', text: __( 'Re-run audit', 'mirrora-rtl-audit' ), onclick: run } ),
				cfg.reportUrl ? el( 'a', { class: 'rtld-btn', href: cfg.reportUrl, text: __( 'CSS scan report', 'mirrora-rtl-audit' ) } ) : null,
				cfg.closeUrl ? el( 'a', { class: 'rtld-btn', href: cfg.closeUrl, text: __( 'Turn off', 'mirrora-rtl-audit' ) } ) : null,
			] ),
		] );
		panel.addEventListener( 'keydown', ( e ) => {
			if ( e.key === 'Escape' ) {
				setCollapsed( true );
				panel.querySelector( '.rtld-icon-btn' ).focus();
			}
		} );
		document.body.appendChild( panel );
		setCollapsed( wasCollapsed );
		const again = active && panel.querySelector( '[data-rtld-key="' + active + '"]' );
		if ( again ) {
			again.focus();
		}
	}

	function run() {
		state = audit();
		drawBoxes();
		renderPanel();
	}

	let resizeTimer = 0;
	window.addEventListener( 'resize', () => {
		window.clearTimeout( resizeTimer );
		resizeTimer = window.setTimeout( () => state && drawBoxes(), 150 );
	} );

	// Fixed and sticky elements, and anything inside a scrolling container, move without a resize.
	let scrollFrame = 0;
	window.addEventListener( 'scroll', () => {
		if ( ! scrollFrame ) {
			scrollFrame = window.requestAnimationFrame( () => {
				scrollFrame = 0;
				if ( state ) {
					drawBoxes();
				}
			} );
		}
	}, { capture: true, passive: true } );

	const start = () => {
		run();
		if ( document.fonts && document.fonts.ready ) {
			document.fonts.ready.then( () => state && drawBoxes() );
		}
	};
	if ( document.readyState === 'complete' ) {
		start();
	} else {
		window.addEventListener( 'load', start );
	}
}() );
