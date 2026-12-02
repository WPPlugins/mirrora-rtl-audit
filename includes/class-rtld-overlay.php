<?php
/**
 * Front-end audit overlay, forced RTL preview and admin bar menu.
 *
 * @package Mirrora_RTL_Audit
 */

defined( 'ABSPATH' ) || exit;

/**
 * Overlay.
 */
final class RTLD_Overlay {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_force_rtl' ), 1 );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 100 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_post_rtld_toggle', array( __CLASS__, 'handle_toggle' ) );
	}

	/**
	 * Flip the front end to RTL for this user only, so LTR sites can be audited.
	 */
	public static function maybe_force_rtl() {
		// JSON requests: REST calls from this user's wp-admin must not render as RTL.
		if ( is_admin() || wp_doing_ajax() || wp_is_json_request() || ! RTLD_Prefs::on( 'force_rtl' ) ) {
			return;
		}
		global $wp_locale;
		if ( $wp_locale instanceof WP_Locale ) {
			$wp_locale->text_direction = 'rtl';
		}
	}

	/**
	 * URL that changes a toggle and then redirects.
	 *
	 * @param string    $what     overlay | force_rtl | audit_rtl.
	 * @param bool|null $state    True/false to set, null to flip.
	 * @param string    $redirect Where to go afterwards (same site only).
	 * @return string
	 */
	public static function toggle_url( $what, $state = null, $redirect = '' ) {
		$args = array(
			'action'   => 'rtld_toggle',
			'what'     => $what,
			'_wpnonce' => wp_create_nonce( 'rtld_toggle' ),
		);
		if ( null !== $state ) {
			$args['state'] = $state ? '1' : '0';
		}
		if ( $redirect ) {
			$args['redirect_to'] = rawurlencode( $redirect );
		}
		// Raw URL (not HTML-encoded) so it is safe to pass to JS; escape on output.
		return add_query_arg( $args, admin_url( 'admin-post.php' ) );
	}

	/**
	 * Handle toggle requests.
	 */
	public static function handle_toggle() {
		if ( ! rtld_current_user_can() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'mirrora-rtl-audit' ), 403 );
		}
		check_admin_referer( 'rtld_toggle' );

		$what  = isset( $_GET['what'] ) ? sanitize_key( wp_unslash( $_GET['what'] ) ) : '';
		$state = isset( $_GET['state'] ) ? ( '1' === sanitize_key( wp_unslash( $_GET['state'] ) ) ) : null;
		$prefs = RTLD_Prefs::get();

		if ( 'audit_rtl' === $what ) {
			RTLD_Prefs::set( 'overlay', true );
			RTLD_Prefs::set( 'force_rtl', true );
		} elseif ( in_array( $what, RTLD_Prefs::KEYS, true ) ) {
			RTLD_Prefs::set( $what, null === $state ? ! $prefs[ $what ] : $state );
		}

		$redirect = isset( $_GET['redirect_to'] ) ? esc_url_raw( wp_unslash( $_GET['redirect_to'] ) ) : '';
		$redirect = wp_validate_redirect( $redirect, '' );
		if ( ! $redirect ) {
			$redirect = wp_get_referer();
		}
		wp_safe_redirect( $redirect ? $redirect : home_url( '/' ) );
		exit;
	}

	/**
	 * Admin bar menu (front end only).
	 *
	 * @param WP_Admin_Bar $bar Admin bar.
	 */
	public static function admin_bar( $bar ) {
		if ( is_admin() || ! rtld_current_user_can() ) {
			return;
		}
		$prefs = RTLD_Prefs::get();
		$here  = self::current_url();

		$bar->add_node(
			array(
				'id'    => 'mirrora-rtl-audit',
				'title' => esc_html__( 'Mirrora RTL Audit', 'mirrora-rtl-audit' ) . ( $prefs['force_rtl'] ? ' <span class="rtld-ab-badge">' . esc_html_x( 'RTL', 'admin bar badge', 'mirrora-rtl-audit' ) . '</span>' : '' ),
				'href'  => RTLD_Admin::page_url(),
			)
		);
		$bar->add_node(
			array(
				'parent' => 'mirrora-rtl-audit',
				'id'     => 'mirrora-rtl-audit-overlay',
				'title'  => $prefs['overlay'] ? esc_html__( 'Hide page audit', 'mirrora-rtl-audit' ) : esc_html__( 'Audit this page', 'mirrora-rtl-audit' ),
				'href'   => esc_url( self::toggle_url( 'overlay', null, $here ) ),
			)
		);
		if ( ! is_rtl() || $prefs['force_rtl'] ) {
			$bar->add_node(
				array(
					'parent' => 'mirrora-rtl-audit',
					'id'     => 'mirrora-rtl-audit-force',
					'title'  => $prefs['force_rtl'] ? esc_html__( 'Turn off RTL preview', 'mirrora-rtl-audit' ) : esc_html__( 'Preview site in RTL', 'mirrora-rtl-audit' ),
					'href'   => esc_url( self::toggle_url( 'force_rtl', null, $here ) ),
				)
			);
		}
		$bar->add_node(
			array(
				'parent' => 'mirrora-rtl-audit',
				'id'     => 'mirrora-rtl-audit-report',
				'title'  => esc_html__( 'CSS scan report', 'mirrora-rtl-audit' ),
				'href'   => RTLD_Admin::page_url(),
			)
		);
	}

	/**
	 * Enqueue overlay assets.
	 */
	public static function enqueue() {
		if ( ! is_admin_bar_showing() || ! rtld_current_user_can() ) {
			return;
		}
		wp_enqueue_style( 'rtld-admin-bar', RTLD_URL . 'assets/css/overlay.css', array(), RTLD_VERSION );

		if ( ! RTLD_Prefs::on( 'overlay' ) ) {
			return;
		}
		wp_enqueue_script(
			'rtld-overlay',
			RTLD_URL . 'assets/js/overlay.js',
			array( 'wp-i18n' ),
			RTLD_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_set_script_translations( 'rtld-overlay', 'mirrora-rtl-audit' );
		wp_add_inline_script(
			'rtld-overlay',
			'window.rtldOverlay = ' . wp_json_encode(
				array(
					'isRtl'     => is_rtl(),
					'forcedRtl' => RTLD_Prefs::on( 'force_rtl' ),
					'reportUrl' => RTLD_Admin::page_url(),
					'closeUrl'  => self::toggle_url( 'overlay', false, self::current_url() ),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Current front-end URL.
	 *
	 * @return string
	 */
	private static function current_url() {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$home = wp_parse_url( home_url() );
		if ( empty( $home['host'] ) ) {
			return home_url( '/' );
		}
		// Origin from home_url(), not the Host header; REQUEST_URI already includes any subdirectory.
		return ( isset( $home['scheme'] ) ? $home['scheme'] : 'http' ) . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . $uri;
	}
}
