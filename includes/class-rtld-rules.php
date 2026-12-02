<?php
/**
 * CSS analysis rules. Pure PHP: no WordPress calls, so it can be unit-tested standalone.
 *
 * @package Mirrora_RTL_Audit
 */

defined( 'ABSPATH' ) || exit;

/**
 * Parses CSS and reports declarations that assume a left-to-right layout.
 */
final class RTLD_Rules {

	const SEV_HIGH   = 'high';
	const SEV_MEDIUM = 'medium';
	const SEV_LOW    = 'low';

	/**
	 * Physical longhand => logical longhand.
	 *
	 * @var array<string,string>
	 */
	private const LONGHANDS = array(
		'left'                       => 'inset-inline-start',
		'right'                      => 'inset-inline-end',
		'margin-left'                => 'margin-inline-start',
		'margin-right'               => 'margin-inline-end',
		'padding-left'               => 'padding-inline-start',
		'padding-right'              => 'padding-inline-end',
		'border-left'                => 'border-inline-start',
		'border-right'               => 'border-inline-end',
		'border-left-width'          => 'border-inline-start-width',
		'border-right-width'         => 'border-inline-end-width',
		'border-left-style'          => 'border-inline-start-style',
		'border-right-style'         => 'border-inline-end-style',
		'border-left-color'          => 'border-inline-start-color',
		'border-right-color'         => 'border-inline-end-color',
		'border-top-left-radius'     => 'border-start-start-radius',
		'border-top-right-radius'    => 'border-start-end-radius',
		'border-bottom-left-radius'  => 'border-end-start-radius',
		'border-bottom-right-radius' => 'border-end-end-radius',
		'scroll-margin-left'         => 'scroll-margin-inline-start',
		'scroll-margin-right'        => 'scroll-margin-inline-end',
		'scroll-padding-left'        => 'scroll-padding-inline-start',
		'scroll-padding-right'       => 'scroll-padding-inline-end',
	);

	/**
	 * Four-value shorthands whose 2nd (right) and 4th (left) values can differ.
	 * Value: array( block property, inline property, severity ).
	 *
	 * @var array<string,array>
	 */
	private const BOX_SHORTHANDS = array(
		'margin'         => array( 'margin-block', 'margin-inline', self::SEV_MEDIUM ),
		'padding'        => array( 'padding-block', 'padding-inline', self::SEV_MEDIUM ),
		'inset'          => array( 'inset-block', 'inset-inline', self::SEV_HIGH ),
		'scroll-margin'  => array( 'scroll-margin-block', 'scroll-margin-inline', self::SEV_LOW ),
		'scroll-padding' => array( 'scroll-padding-block', 'scroll-padding-inline', self::SEV_LOW ),
		'border-width'   => array( 'border-block-width', 'border-inline-width', self::SEV_LOW ),
		'border-style'   => array( 'border-block-style', 'border-inline-style', self::SEV_LOW ),
		'border-color'   => array( 'border-block-color', 'border-inline-color', self::SEV_LOW ),
	);

	/**
	 * Properties whose values may contain left/right keywords with no logical equivalent.
	 *
	 * @var string[]
	 */
	private const POSITION_PROPS = array(
		'background',
		'background-position',
		'background-position-x',
		'object-position',
		'transform-origin',
		'perspective-origin',
		'mask-position',
		'-webkit-mask-position',
	);

	/**
	 * Regex body for value parts where left/right are not keywords: url(), strings, custom property names.
	 */
	private const OPAQUE = 'url\(\s*(?:"[^"]*"|\'[^\']*\'|[^)]*)\s*\)|"[^"]*"|\'[^\']*\'|--[\w-]+';

	/**
	 * Max findings per stylesheet.
	 */
	const MAX_PER_FILE = 2000;

	/**
	 * Analyze a stylesheet.
	 *
	 * @param string $css Raw CSS.
	 * @return array[] Findings: line, col, selector, property, value, suggestion, severity, rule.
	 */
	public static function analyze( $css ) {
		$css      = self::blank_comments( (string) $css );
		$len      = strlen( $css );
		$findings = array();
		$stack    = array();
		$boundary = 0;
		$cursor   = array(
			'pos'  => 0,
			'line' => 1,
			'nl'   => -1,
			'col'  => 0,
		);

		// Past the end, blocks still open are closed implicitly (truncated files).
		for ( $i = 0; $i < $len || $stack; $i++ ) {
			$c = $i < $len ? $css[ $i ] : '}';

			if ( '\\' === $c ) {
				++$i; // Escaped character, e.g. Tailwind's .content-\[\'\'\].
				continue;
			}

			if ( '"' === $c || "'" === $c ) {
				$j = $i + 1;
				while ( $j < $len && $css[ $j ] !== $c ) {
					if ( '\\' === $css[ $j ] ) {
						++$j;
					}
					++$j;
				}
				$i = $j;
				continue;
			}

			if ( '{' === $c ) {
				if ( $stack ) {
					$stack[ count( $stack ) - 1 ]['child'] = true;
				}
				$stack[]  = array(
					'sel'   => trim( substr( $css, $boundary, $i - $boundary ) ),
					'start' => $i + 1,
					'child' => false,
				);
				$boundary = $i + 1;
			} elseif ( '}' === $c ) {
				$block = array_pop( $stack );
				if ( $block && ! $block['child'] ) {
					$chain   = array_column( $stack, 'sel' );
					$chain[] = $block['sel'];
					if ( ! self::skip_chain( $chain ) ) {
						$body     = substr( $css, $block['start'], $i - $block['start'] );
						$kf       = (bool) preg_grep( '/^@(?:-[a-z]+-)?keyframes\b/i', $chain );
						$found    = self::analyze_block( $css, $body, $block['start'], $kf ? null : $block['sel'], $cursor, $block['sel'] );
						$findings = array_merge( $findings, $found );
						if ( count( $findings ) >= self::MAX_PER_FILE ) {
							return array_slice( $findings, 0, self::MAX_PER_FILE );
						}
					}
				}
				$boundary = $i + 1;
			} elseif ( ';' === $c ) {
				$boundary = $i + 1;
			}
		}

		return $findings;
	}

	/**
	 * Analyze the declarations of one leaf block.
	 *
	 * @param string      $css      Full CSS (comments blanked).
	 * @param string      $body     Block body.
	 * @param int         $base     Offset of body in $css.
	 * @param string|null $selector Selector of the block, null inside @keyframes (no override wrapper).
	 * @param array       $cursor   Line-tracking cursor (by reference).
	 * @param string      $display  Selector shown in the report.
	 * @return array[]
	 */
	private static function analyze_block( $css, $body, $base, $selector, array &$cursor, $display ) {
		$value_re = '((?:[^;"\'(]|"[^"]*"|\'[^\']*\'|(\((?:[^()"\']|"[^"]*"|\'[^\']*\'|(?-1))*\)))*)';
		if ( ! preg_match_all( '/(?:^|;)\s*(-?[a-zA-Z][a-zA-Z-]*)\s*:\s*' . $value_re . '/', $body, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return array();
		}

		$decls = array();
		foreach ( $m as $match ) {
			$prop  = strtolower( $match[1][0] );
			$value = trim( $match[2][0] );
			if ( '' === $value ) {
				continue;
			}
			$decls[] = array(
				'prop'   => $prop,
				'value'  => $value,
				'clean'  => self::clean( $value ),
				'offset' => $base + $match[1][1],
			);
		}

		$by_prop = array();
		foreach ( $decls as $d ) {
			$by_prop[ $d['prop'] ] = $d['clean'];
		}

		$out = array();
		foreach ( $decls as $d ) {
			$hit = self::check( $d, $by_prop, $selector );
			if ( ! $hit ) {
				continue;
			}
			list( $line, $col ) = self::position( $css, $d['offset'], $cursor );

			$out[] = array(
				'line'       => $line,
				'col'        => $col,
				'selector'   => self::short_selector( $display ),
				'property'   => $d['prop'],
				'value'      => $d['value'],
				'suggestion' => $hit['suggestion'],
				'severity'   => $hit['severity'],
				'rule'       => $hit['rule'],
			);
		}
		return $out;
	}

	/**
	 * Run all checks on one declaration.
	 *
	 * @param array       $d        Declaration.
	 * @param array       $by_prop  Clean values of all props in the block.
	 * @param string|null $selector Selector; null inside @keyframes.
	 * @return array|null array( rule, severity, suggestion ) or null.
	 */
	private static function check( array $d, array $by_prop, $selector ) {
		$in_kf    = null === $selector;
		$selector = (string) $selector;
		$prop     = $d['prop'];
		$clean    = $d['clean'];
		$imp      = preg_match( '/!\s*important\s*$/i', $d['value'] ) ? ' !important' : '';
		$raw      = trim( preg_replace( '/!\s*important\s*$/i', '', $d['value'] ) );

		// Physical longhands.
		if ( isset( self::LONGHANDS[ $prop ] ) ) {
			$partner = strtr(
				$prop,
				array(
					'left'  => 'right',
					'right' => 'left',
				)
			);
			if ( isset( $by_prop[ $partner ] ) && $by_prop[ $partner ] === $clean ) {
				return null; // Symmetric: margin-left:auto + margin-right:auto, left:0 + right:0.
			}
			if ( ( 'left' === $prop || 'right' === $prop ) && '50%' === $clean && isset( $by_prop['transform'] )
				&& preg_match( '/translate(?:x|3d)?\(\s*' . ( 'left' === $prop ? '-' : '\+?' ) . '50%/i', $by_prop['transform'] ) ) {
				return null; // Centering trick works in both directions.
			}
			return array(
				'rule'       => self::longhand_rule( $prop ),
				'severity'   => self::longhand_severity( $prop ),
				'suggestion' => self::LONGHANDS[ $prop ] . ': ' . $raw . $imp . ';',
			);
		}

		// Keyword values.
		if ( 'text-align' === $prop && in_array( $clean, array( 'left', 'right' ), true ) ) {
			return array(
				'rule'       => 'text-align',
				'severity'   => self::SEV_HIGH,
				'suggestion' => 'text-align: ' . ( 'left' === $clean ? 'start' : 'end' ) . $imp . ';',
			);
		}
		if ( ( 'float' === $prop || 'clear' === $prop ) && in_array( $clean, array( 'left', 'right' ), true ) ) {
			return array(
				'rule'       => $prop,
				'severity'   => self::SEV_HIGH,
				'suggestion' => $prop . ': ' . ( 'left' === $clean ? 'inline-start' : 'inline-end' ) . $imp . ';',
			);
		}
		if ( 'direction' === $prop && 'ltr' === $clean ) {
			if ( preg_match( '/\b(input|textarea|select|code|pre|kbd|samp|email|phone|tel|url)\b|\[type/i', $selector ) ) {
				return null; // Intentional LTR for code and LTR-only fields.
			}
			return array(
				'rule'       => 'direction',
				'severity'   => self::SEV_MEDIUM,
				'suggestion' => '/* Remove, or set dir="ltr" on the element in HTML */',
			);
		}

		// Asymmetric 4-value box shorthands.
		if ( isset( self::BOX_SHORTHANDS[ $prop ] ) ) {
			$t = self::tokens( $raw );
			if ( 4 === count( $t ) && strtolower( $t[1] ) !== strtolower( $t[3] ) ) {
				list( $block, $inline, $sev ) = self::BOX_SHORTHANDS[ $prop ];
				$block_val                    = strtolower( $t[0] ) === strtolower( $t[2] ) ? $t[0] : $t[0] . ' ' . $t[2];
				return array(
					'rule'       => 'shorthand',
					'severity'   => $sev,
					'suggestion' => $block . ': ' . $block_val . $imp . '; ' . $inline . ': ' . $t[3] . ' ' . $t[1] . $imp . ';',
				);
			}
			return null;
		}

		if ( 'border-radius' === $prop && false === strpos( $raw, '/' ) ) {
			$t = self::tokens( $raw );
			$n = count( $t );
			if ( $n < 2 || $n > 4 ) {
				return null;
			}
			// Expand to top-left, top-right, bottom-right, bottom-left.
			$tl = $t[0];
			$tr = $t[1];
			$br = $n > 2 ? $t[2] : $t[0];
			$bl = 4 === $n ? $t[3] : $t[1];
			if ( strtolower( $tl ) === strtolower( $tr ) && strtolower( $br ) === strtolower( $bl ) ) {
				return null;
			}
			return array(
				'rule'       => 'radius-shorthand',
				'severity'   => self::SEV_LOW,
				'suggestion' => sprintf(
					'border-start-start-radius: %1$s%5$s; border-start-end-radius: %2$s%5$s; border-end-end-radius: %3$s%5$s; border-end-start-radius: %4$s%5$s;',
					$tl,
					$tr,
					$br,
					$bl,
					$imp
				),
			);
		}

		// Gradients and position keywords (no logical equivalent: needs an RTL override).
		if ( in_array( $prop, array( 'background', 'background-image' ), true ) && preg_match( '/gradient\(\s*to\s+(?:top\s+|bottom\s+)?(left|right)\b/i', $clean ) ) {
			return array(
				'rule'       => 'gradient',
				'severity'   => self::SEV_LOW,
				'suggestion' => self::override( $selector, $in_kf, $prop . ': ' . self::flip_keywords( $raw ) . $imp . ';' ),
			);
		}
		if ( in_array( $prop, self::POSITION_PROPS, true ) ) {
			$no_url = preg_replace( '/' . self::OPAQUE . '|gradient\([^)]*\)/i', '', $clean );
			if ( preg_match( '/\b(left|right)\b/', $no_url ) ) {
				return array(
					'rule'       => 'position-keyword',
					'severity'   => self::SEV_LOW,
					'suggestion' => self::override( $selector, $in_kf, $prop . ': ' . self::flip_keywords( $raw ) . $imp . ';' ),
				);
			}
		}

		return null;
	}

	/**
	 * Rule id for a physical longhand.
	 *
	 * @param string $prop Property.
	 * @return string
	 */
	private static function longhand_rule( $prop ) {
		if ( 'left' === $prop || 'right' === $prop ) {
			return 'offset';
		}
		if ( false !== strpos( $prop, 'radius' ) ) {
			return 'radius';
		}
		if ( 0 === strpos( $prop, 'scroll-' ) ) {
			return 'scroll';
		}
		if ( 0 === strpos( $prop, 'border' ) ) {
			return 'border';
		}
		return 'spacing';
	}

	/**
	 * Severity for a physical longhand.
	 *
	 * @param string $prop Property.
	 * @return string
	 */
	private static function longhand_severity( $prop ) {
		switch ( self::longhand_rule( $prop ) ) {
			case 'offset':
				return self::SEV_HIGH;
			case 'spacing':
			case 'border':
				return self::SEV_MEDIUM;
			default:
				return self::SEV_LOW;
		}
	}

	/**
	 * Whether a selector chain is already scoped to a direction (intentional override).
	 *
	 * @param string[] $chain Selectors from outermost to innermost.
	 * @return bool
	 */
	private static function skip_chain( array $chain ) {
		foreach ( $chain as $sel ) {
			if ( preg_match( '/^@(font-face|page|counter-style|property)\b/i', $sel ) ) {
				return true;
			}
			// In a list like ".rtl .a, .b" the unscoped part still applies in both directions.
			$parts  = self::split_list( $sel );
			$scoped = preg_grep( '/\[dir\s*[~|^$*]?=\s*["\']?(rtl|ltr)|:dir\(\s*(rtl|ltr)\s*\)|\.(rtl|ltr)\b|\.is-rtl\b|\.is-ltr\b/i', $parts );
			if ( $parts && count( $scoped ) === count( $parts ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Replace comments with spaces, keeping byte offsets and newlines intact.
	 *
	 * @param string $css CSS.
	 * @return string
	 */
	private static function blank_comments( $css ) {
		return (string) preg_replace_callback(
			// Escapes and strings are matched first and kept, so a "/*" inside a string is not a comment. Possessive, so huge comments cannot hit the backtrack limit.
			'#\\\\.|"(?:[^"\\\\]++|\\\\.)*+"?|\'(?:[^\'\\\\]++|\\\\.)*+\'?|/\*(?:[^*]++|\*(?!/))*+(?:\*/)?#s',
			static function ( $m ) {
				return '/*' === substr( $m[0], 0, 2 ) ? preg_replace( '/[^\n]/', ' ', $m[0] ) : $m[0];
			},
			$css
		);
	}

	/**
	 * Normalised value for comparisons.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function clean( $value ) {
		return strtolower( trim( preg_replace( '/!\s*important\s*$/i', '', $value ) ) );
	}

	/**
	 * Split a value into space-separated tokens, respecting parentheses.
	 *
	 * @param string $value Value.
	 * @return string[]
	 */
	private static function tokens( $value ) {
		$tokens = array();
		$buf    = '';
		$depth  = 0;
		$len    = strlen( $value );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $value[ $i ];
			if ( '(' === $c ) {
				++$depth;
			} elseif ( ')' === $c ) {
				$depth = max( 0, $depth - 1 );
			}
			if ( 0 === $depth && false !== strpos( " \t\n\r\f", $c ) ) {
				if ( '' !== $buf ) {
					$tokens[] = $buf;
					$buf      = '';
				}
				continue;
			}
			$buf .= $c;
		}
		if ( '' !== $buf ) {
			$tokens[] = $buf;
		}
		return $tokens;
	}

	/**
	 * Swap left/right keywords outside url(), strings and custom property names.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function flip_keywords( $value ) {
		$parts = preg_split( '/(' . self::OPAQUE . ')/i', $value, -1, PREG_SPLIT_DELIM_CAPTURE );
		foreach ( $parts as $k => $part ) {
			if ( 0 === $k % 2 ) { // Odd parts are the captured opaque delimiters.
				$parts[ $k ] = preg_replace_callback(
					'/\b(left|right)\b/i',
					static function ( $m ) {
						return 'left' === strtolower( $m[1] ) ? 'right' : 'left';
					},
					$part
				);
			}
		}
		return implode( '', $parts );
	}

	/**
	 * Split a selector list on top-level commas (not those inside :is(), :not() or attribute selectors).
	 *
	 * @param string $selector Selector list.
	 * @return string[]
	 */
	private static function split_list( $selector ) {
		$parts = array();
		$buf   = '';
		$depth = 0;
		$len   = strlen( $selector );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $selector[ $i ];
			if ( '(' === $c || '[' === $c ) {
				++$depth;
			} elseif ( ')' === $c || ']' === $c ) {
				--$depth;
			}
			if ( ',' === $c && $depth <= 0 ) {
				$parts[] = trim( $buf );
				$buf     = '';
				continue;
			}
			$buf .= $c;
		}
		$parts[] = trim( $buf );
		return array_values( array_filter( $parts, 'strlen' ) );
	}

	/**
	 * RTL override rule, or the bare declaration inside @keyframes (selectors there are 0%, from, to).
	 *
	 * @param string $selector Selector list.
	 * @param bool   $in_kf    Inside @keyframes.
	 * @param string $decl     Flipped declaration.
	 * @return string
	 */
	private static function override( $selector, $in_kf, $decl ) {
		return $in_kf ? $decl : self::rtl_override( $selector ) . ' { ' . $decl . ' }';
	}

	/**
	 * Selector for an RTL override: every part of the list prefixed, never truncated (it must stay valid CSS).
	 *
	 * @param string $selector Selector list.
	 * @return string
	 */
	private static function rtl_override( $selector ) {
		$parts = self::split_list( preg_replace( '/\s+/', ' ', $selector ) );
		return '[dir="rtl"] ' . implode( ', [dir="rtl"] ', $parts );
	}

	/**
	 * Collapse whitespace and cap selector length for display.
	 *
	 * @param string $selector Selector.
	 * @return string
	 */
	private static function short_selector( $selector ) {
		$selector = trim( preg_replace( '/\s+/', ' ', $selector ) );
		if ( strlen( $selector ) <= 200 ) {
			return $selector;
		}
		// Cut on a character boundary so the result stays valid UTF-8.
		return ( function_exists( 'mb_strcut' ) ? mb_strcut( $selector, 0, 197, 'UTF-8' ) : substr( $selector, 0, 197 ) ) . '...';
	}

	/**
	 * Line and column for a byte offset. Offsets must arrive in increasing order.
	 *
	 * @param string $css    CSS.
	 * @param int    $offset Byte offset.
	 * @param array  $cursor Cursor (by reference).
	 * @return int[] array( line, col ).
	 */
	private static function position( $css, $offset, array &$cursor ) {
		if ( $offset < $cursor['pos'] ) {
			$cursor = array(
				'pos'  => 0,
				'line' => 1,
				'nl'   => -1,
				'col'  => 0,
			);
		}
		$segment = substr( $css, $cursor['pos'], $offset - $cursor['pos'] );
		$count   = substr_count( $segment, "\n" );
		if ( $count ) {
			$cursor['line'] += $count;
			$cursor['nl']    = $cursor['pos'] + strrpos( $segment, "\n" );
			$segment         = substr( $segment, strrpos( $segment, "\n" ) + 1 );
			$cursor['col']   = 0;
		}
		// Character column (not bytes); incremental so minified one-line files stay fast.
		$cursor['col'] += function_exists( 'mb_strlen' ) ? mb_strlen( $segment, 'UTF-8' ) : strlen( $segment );
		$cursor['pos']  = $offset;
		return array( $cursor['line'], $cursor['col'] + 1 );
	}
}
