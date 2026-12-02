<?php
/**
 * Collects stylesheets from the active theme and plugins and runs the rules on them.
 *
 * @package Mirrora_RTL_Audit
 */

defined( 'ABSPATH' ) || exit;

/**
 * Scanner.
 */
final class RTLD_Scanner {

	const OPTION         = 'rtld_report';
	const MAX_FILES      = 600;
	const MAX_FILE_BYTES = 1572864; // 1.5 MB.
	const MAX_FINDINGS   = 3000; // Keeps the stored option well under common max_allowed_packet limits.

	/**
	 * Sources to scan: active theme (+ parent) and active plugins.
	 *
	 * @return array[] Each: type, name, dir.
	 */
	public static function sources() {
		$sources = array();
		$theme   = wp_get_theme();

		$sources[] = array(
			'type' => 'theme',
			'name' => $theme->get( 'Name' ),
			'dir'  => get_stylesheet_directory(),
		);
		if ( get_template_directory() !== get_stylesheet_directory() ) {
			$parent    = $theme->parent();
			$sources[] = array(
				'type' => 'theme',
				'name' => $parent ? $parent->get( 'Name' ) : basename( get_template_directory() ),
				'dir'  => get_template_directory(),
			);
		}

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all    = get_plugins();
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$self = plugin_basename( RTLD_FILE );

		foreach ( array_unique( $active ) as $file ) {
			$dir = dirname( $file );
			if ( $file === $self || '.' === $dir ) {
				continue; // Skip ourselves and single-file plugins.
			}
			$sources[] = array(
				'type' => 'plugin',
				'name' => isset( $all[ $file ]['Name'] ) ? $all[ $file ]['Name'] : $dir,
				'dir'  => WP_PLUGIN_DIR . '/' . $dir,
			);
		}

		/**
		 * Filters the list of sources Mirrora RTL Audit scans.
		 *
		 * @param array[] $sources Each item: type (theme|plugin|custom), name, dir.
		 */
		return (array) apply_filters( 'rtld_scan_sources', $sources );
	}

	/**
	 * Run a full scan.
	 *
	 * @return array Report.
	 */
	public static function run() {
		if ( ! function_exists( 'list_files' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		wp_raise_memory_limit( 'admin' );

		$fs        = self::fs();
		$findings  = array();
		$sources   = array();
		$scanned   = 0;
		$skipped   = 0;
		$truncated = false;

		foreach ( self::sources() as $source ) {
			// The rtld_scan_sources filter can hand us anything.
			if ( ! is_array( $source ) || empty( $source['dir'] ) || ! is_string( $source['dir'] ) ) {
				continue;
			}
			$source += array(
				'name' => basename( $source['dir'] ),
				'type' => 'custom',
			);
			$dir     = wp_normalize_path( untrailingslashit( $source['dir'] ) );
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			$files = list_files( $dir, 10, array( 'node_modules', '.git', '.svn', 'tests' ) );
			$files = is_array( $files ) ? array_filter( $files, array( __CLASS__, 'is_scannable' ) ) : array();
			sort( $files );

			foreach ( $files as $file ) {
				// list_files() only applies its exclusions at the top level.
				if ( preg_match( '#/(node_modules|vendor|tests|\.git|\.svn)/#', substr( $file, strlen( $dir ) ) ) ) {
					continue;
				}
				if ( $scanned >= self::MAX_FILES ) {
					$truncated = true;
					break;
				}
				$size = $fs->size( $file );
				if ( false === $size || $size > self::MAX_FILE_BYTES ) {
					++$skipped;
					continue;
				}
				$css = $fs->get_contents( $file );
				if ( false === $css ) {
					++$skipped;
					continue;
				}
				++$scanned;
				$css = wp_check_invalid_utf8( $css, true ); // Invalid UTF-8 would make esc_html() output nothing.

				$covered = self::has_rtl_companion( $file, $dir );
				$rel     = self::relative( $file );
				foreach ( RTLD_Rules::analyze( $css ) as $f ) {
					if ( count( $findings ) >= self::MAX_FINDINGS * 2 ) {
						$truncated = true;
						break 2;
					}
					$f['source']  = $source['name'];
					$f['type']    = $source['type'];
					$f['file']    = $rel;
					$f['covered'] = $covered;
					$findings[]   = $f;
				}
			}

			$sources[] = array(
				'name'     => $source['name'],
				'type'     => $source['type'],
				'findings' => 0, // Counted below, from the findings that are actually stored.
			);
			if ( $truncated ) {
				break;
			}
		}

		$rank = array(
			RTLD_Rules::SEV_HIGH   => 0,
			RTLD_Rules::SEV_MEDIUM => 1,
			RTLD_Rules::SEV_LOW    => 2,
		);
		usort(
			$findings,
			static function ( $a, $b ) use ( $rank ) {
				return array( (int) $a['covered'], $rank[ $a['severity'] ], $a['source'], $a['file'], $a['line'] )
					<=> array( (int) $b['covered'], $rank[ $b['severity'] ], $b['source'], $b['file'], $b['line'] );
			}
		);
		if ( count( $findings ) > self::MAX_FINDINGS ) {
			$findings  = array_slice( $findings, 0, self::MAX_FINDINGS );
			$truncated = true;
		}

		$totals     = array(
			RTLD_Rules::SEV_HIGH   => 0,
			RTLD_Rules::SEV_MEDIUM => 0,
			RTLD_Rules::SEV_LOW    => 0,
			'covered'              => 0,
		);
		$per_source = array();
		foreach ( $findings as $f ) {
			++$totals[ $f['covered'] ? 'covered' : $f['severity'] ];
			$per_source[ $f['source'] ] = ( isset( $per_source[ $f['source'] ] ) ? $per_source[ $f['source'] ] : 0 ) + 1;
		}
		foreach ( $sources as $i => $source ) {
			$sources[ $i ]['findings'] = isset( $per_source[ $source['name'] ] ) ? $per_source[ $source['name'] ] : 0;
		}

		return array(
			'version'   => RTLD_VERSION,
			'generated' => time(),
			'scanned'   => $scanned,
			'skipped'   => $skipped,
			'truncated' => $truncated,
			'totals'    => $totals,
			'sources'   => $sources,
			'findings'  => $findings,
		);
	}

	/**
	 * Store a report (not autoloaded).
	 *
	 * @param array $report Report.
	 */
	public static function save( array $report ) {
		update_option( self::OPTION, $report, false );
	}

	/**
	 * Last stored report.
	 *
	 * @return array|null
	 */
	public static function get_report() {
		$report = get_option( self::OPTION );
		return is_array( $report ) && isset( $report['findings'] ) ? $report : null;
	}

	/**
	 * CSS files only, skipping RTL variants (their physical properties are the intended flips).
	 *
	 * @param string $file Path.
	 * @return bool
	 */
	public static function is_scannable( $file ) {
		$name = strtolower( basename( $file ) );
		if ( '.css' !== substr( $name, -4 ) || '/' === substr( $file, -1 ) ) { // list_files() returns empty directories with a trailing slash.
			return false;
		}
		return ! preg_match( '/(^|[-._])rtl([-._]min)?\.css$/', $name );
	}

	/**
	 * Whether WordPress will load an RTL replacement for this stylesheet on RTL sites.
	 *
	 * @param string $file     Stylesheet path.
	 * @param string $root_dir Theme or plugin root.
	 * @return bool
	 */
	public static function has_rtl_companion( $file, $root_dir ) {
		$dir  = dirname( $file );
		$name = basename( $file, '.css' );
		$min  = '.min' === substr( $name, -4 );
		$base = $min ? substr( $name, 0, -4 ) : $name;

		$candidates = array( $base . '-rtl.css', $base . '.rtl.css' );
		if ( $min ) {
			$candidates[] = $base . '-rtl.min.css';
			$candidates[] = $base . '.min-rtl.css';
			$candidates[] = $base . '.rtl.min.css';
		}
		// Themes: WordPress auto-loads rtl.css to complement style.css, but only from the active (child) theme root.
		if ( 'style' === $base && wp_normalize_path( $dir ) === wp_normalize_path( $root_dir ) && wp_normalize_path( $root_dir ) === wp_normalize_path( get_stylesheet_directory() ) ) {
			$candidates[] = 'rtl.css';
		}

		foreach ( $candidates as $candidate ) {
			if ( file_exists( $dir . '/' . $candidate ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Path relative to wp-content.
	 *
	 * @param string $file Path.
	 * @return string
	 */
	private static function relative( $file ) {
		$file    = wp_normalize_path( $file );
		$content = trailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );
		return 0 === strpos( $file, $content ) ? substr( $file, strlen( $content ) ) : $file;
	}

	/**
	 * Direct filesystem for local reads (no credentials needed to read).
	 *
	 * @return WP_Filesystem_Direct
	 */
	private static function fs() {
		static $fs = null;
		if ( null === $fs ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			$fs = new WP_Filesystem_Direct( null );
		}
		return $fs;
	}
}
