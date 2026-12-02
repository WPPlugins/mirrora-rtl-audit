<?php
/**
 * Per-user toggles (overlay, forced RTL preview).
 *
 * @package Mirrora_RTL_Audit
 */

defined( 'ABSPATH' ) || exit;

/**
 * User preferences stored per site (user option).
 */
final class RTLD_Prefs {

	const META = 'rtld_prefs';
	const KEYS = array( 'overlay', 'force_rtl' );

	/**
	 * Current user's prefs.
	 *
	 * @return array<string,bool>
	 */
	public static function get() {
		$prefs = get_user_option( self::META );
		$prefs = is_array( $prefs ) ? $prefs : array();
		$out   = array();
		foreach ( self::KEYS as $key ) {
			$out[ $key ] = ! empty( $prefs[ $key ] );
		}
		return $out;
	}

	/**
	 * Whether a toggle is on for a user who is allowed to use it.
	 *
	 * @param string $key Key.
	 * @return bool
	 */
	public static function on( $key ) {
		if ( ! rtld_current_user_can() ) {
			return false;
		}
		$prefs = self::get();
		return ! empty( $prefs[ $key ] );
	}

	/**
	 * Set a toggle.
	 *
	 * @param string $key   Key.
	 * @param bool   $value Value.
	 */
	public static function set( $key, $value ) {
		if ( ! in_array( $key, self::KEYS, true ) ) {
			return;
		}
		$prefs         = self::get();
		$prefs[ $key ] = (bool) $value;
		update_user_option( get_current_user_id(), self::META, $prefs );
	}
}
