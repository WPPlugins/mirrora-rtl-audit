<?php
/**
 * Tools → Mirrora RTL Audit admin screen.
 *
 * @package Mirrora_RTL_Audit
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin screen.
 */
final class RTLD_Admin {

	const SLUG = 'mirrora-rtl-audit';

	/**
	 * Page hook suffix.
	 *
	 * @var string
	 */
	private static $hook = '';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_rtld_scan', array( __CLASS__, 'handle_scan' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( RTLD_FILE ), array( __CLASS__, 'action_links' ) );
		add_filter( 'removable_query_args', array( __CLASS__, 'removable_args' ) );
	}

	/**
	 * Drop our one-off "scan complete" flag from the URL so the notice does not return on reload.
	 *
	 * @param string[] $args Query args.
	 * @return string[]
	 */
	public static function removable_args( $args ) {
		$args[] = 'rtld_scanned';
		return $args;
	}

	/**
	 * Screen URL.
	 *
	 * @return string
	 */
	public static function page_url() {
		return admin_url( 'tools.php?page=' . self::SLUG );
	}

	/**
	 * Register the screen.
	 */
	public static function menu() {
		self::$hook = (string) add_management_page(
			__( 'Mirrora RTL Audit', 'mirrora-rtl-audit' ),
			__( 'Mirrora RTL Audit', 'mirrora-rtl-audit' ),
			rtld_capability(),
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Plugins list link.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		if ( rtld_current_user_can() ) {
			array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Run scan', 'mirrora-rtl-audit' ) . '</a>' );
		}
		return $links;
	}

	/**
	 * Screen assets.
	 *
	 * @param string $hook Current hook suffix.
	 */
	public static function assets( $hook ) {
		if ( ! self::$hook || $hook !== self::$hook ) {
			return;
		}
		wp_enqueue_style( 'rtld-admin', RTLD_URL . 'assets/css/admin.css', array(), RTLD_VERSION );
		wp_enqueue_script( 'rtld-admin', RTLD_URL . 'assets/js/report.js', array( 'wp-i18n' ), RTLD_VERSION, true );
		wp_set_script_translations( 'rtld-admin', 'mirrora-rtl-audit' );
	}

	/**
	 * Run a scan.
	 */
	public static function handle_scan() {
		if ( ! rtld_current_user_can() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'mirrora-rtl-audit' ), 403 );
		}
		check_admin_referer( 'rtld_scan' );
		RTLD_Scanner::save( RTLD_Scanner::run() );
		wp_safe_redirect( add_query_arg( 'rtld_scanned', '1', self::page_url() ) );
		exit;
	}

	/**
	 * Human label for a rule id.
	 *
	 * @param string $rule Rule id.
	 * @return string
	 */
	public static function rule_label( $rule ) {
		static $labels = null;
		if ( null === $labels ) {
			$labels = self::rule_labels();
		}
		return isset( $labels[ $rule ] ) ? $labels[ $rule ] : $rule;
	}

	/**
	 * All rule labels (built once per request; the table calls rule_label() per row).
	 *
	 * @return array<string,string>
	 */
	private static function rule_labels() {
		return array(
			'offset'           => __( 'Physical left/right offset. In RTL the element sits on the wrong side.', 'mirrora-rtl-audit' ),
			'spacing'          => __( 'Physical margin/padding. Spacing ends up on the wrong side in RTL.', 'mirrora-rtl-audit' ),
			'border'           => __( 'Physical border side. The accent border appears on the wrong side in RTL.', 'mirrora-rtl-audit' ),
			'radius'           => __( 'Physical corner radius. Rounded corners do not mirror in RTL.', 'mirrora-rtl-audit' ),
			'scroll'           => __( 'Physical scroll margin/padding.', 'mirrora-rtl-audit' ),
			'text-align'       => __( 'Physical text alignment. RTL text will be aligned to the wrong edge.', 'mirrora-rtl-audit' ),
			'float'            => __( 'Physical float. The element floats to the wrong side in RTL.', 'mirrora-rtl-audit' ),
			'clear'            => __( 'Physical clear.', 'mirrora-rtl-audit' ),
			'direction'        => __( 'Hard-coded LTR direction. Fine for code and LTR-only fields, otherwise set dir in HTML.', 'mirrora-rtl-audit' ),
			'shorthand'        => __( 'Shorthand with different left and right values. Does not mirror in RTL.', 'mirrora-rtl-audit' ),
			'radius-shorthand' => __( 'Asymmetric border-radius. Corners do not mirror in RTL.', 'mirrora-rtl-audit' ),
			'gradient'         => __( 'Horizontal gradient direction. Needs an RTL override.', 'mirrora-rtl-audit' ),
			'position-keyword' => __( 'left/right position keyword. No logical equivalent, so add an RTL override.', 'mirrora-rtl-audit' ),
		);
	}

	/**
	 * Severity label.
	 *
	 * @param string $sev Severity.
	 * @return string
	 */
	public static function severity_label( $sev ) {
		static $labels = null;
		if ( null === $labels ) {
			$labels = array(
				RTLD_Rules::SEV_HIGH   => __( 'High', 'mirrora-rtl-audit' ),
				RTLD_Rules::SEV_MEDIUM => __( 'Medium', 'mirrora-rtl-audit' ),
				RTLD_Rules::SEV_LOW    => __( 'Low', 'mirrora-rtl-audit' ),
			);
		}
		return isset( $labels[ $sev ] ) ? $labels[ $sev ] : $sev;
	}

	/**
	 * Render the screen.
	 */
	public static function render() {
		if ( ! rtld_current_user_can() ) {
			return;
		}
		$report = RTLD_Scanner::get_report();
		$home   = home_url( '/' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only flag set by our own redirect after a nonce-checked scan.
		$just_scanned = isset( $_GET['rtld_scanned'] );
		?>
		<div class="wrap rtld-wrap">
			<h1><?php esc_html_e( 'Mirrora RTL Audit', 'mirrora-rtl-audit' ); ?></h1>
			<p class="rtld-intro">
				<?php esc_html_e( 'Finds CSS in your active theme and plugins that assumes a left-to-right layout, and suggests the logical-property fix. Use the page audit to check live pages for mixed-direction text, unmirrored icons and Arabic font problems.', 'mirrora-rtl-audit' ); ?>
			</p>

			<?php if ( $just_scanned ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Scan complete.', 'mirrora-rtl-audit' ); ?></p></div>
			<?php endif; ?>

			<div class="rtld-actions">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="rtld_scan">
					<?php wp_nonce_field( 'rtld_scan' ); ?>
					<?php submit_button( $report ? __( 'Scan again', 'mirrora-rtl-audit' ) : __( 'Scan theme and plugins', 'mirrora-rtl-audit' ), 'primary', 'submit', false ); ?>
				</form>
				<a class="button" href="<?php echo esc_url( RTLD_Overlay::toggle_url( 'overlay', true, $home ) ); ?>"><?php esc_html_e( 'Audit the homepage', 'mirrora-rtl-audit' ); ?></a>
				<?php if ( RTLD_Prefs::on( 'force_rtl' ) ) : ?>
					<?php // Always offered here: the admin bar toggle is unreachable when the toolbar is hidden. ?>
					<a class="button" href="<?php echo esc_url( RTLD_Overlay::toggle_url( 'force_rtl', false, self::page_url() ) ); ?>"><?php esc_html_e( 'Turn off RTL preview', 'mirrora-rtl-audit' ); ?></a>
				<?php elseif ( ! is_rtl() ) : ?>
					<a class="button" href="<?php echo esc_url( RTLD_Overlay::toggle_url( 'audit_rtl', null, $home ) ); ?>"><?php esc_html_e( 'Audit the homepage in RTL preview', 'mirrora-rtl-audit' ); ?></a>
				<?php endif; ?>
			</div>

			<?php
			if ( ! $report ) {
				echo '<p>' . esc_html__( 'No scan yet. Run your first scan above.', 'mirrora-rtl-audit' ) . '</p></div>';
				return;
			}
			self::render_summary( $report );
			self::render_table( $report );
			?>
		</div>
		<?php
	}

	/**
	 * Summary cards.
	 *
	 * @param array $report Report.
	 */
	private static function render_summary( array $report ) {
		$t     = $report['totals'];
		$open  = $t['high'] + $t['medium'] + $t['low'];
		$when  = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $report['generated'] );
		$cards = array(
			array( 'total', __( 'Issues to fix', 'mirrora-rtl-audit' ), $open ),
			array( 'high', __( 'High', 'mirrora-rtl-audit' ), $t['high'] ),
			array( 'medium', __( 'Medium', 'mirrora-rtl-audit' ), $t['medium'] ),
			array( 'low', __( 'Low', 'mirrora-rtl-audit' ), $t['low'] ),
			array( 'covered', __( 'Covered by an RTL stylesheet', 'mirrora-rtl-audit' ), $t['covered'] ),
		);
		?>
		<p class="rtld-meta">
			<?php
			printf(
				/* translators: 1: number of CSS files, 2: date and time. */
				esc_html( _n( '%1$s stylesheet scanned on %2$s.', '%1$s stylesheets scanned on %2$s.', (int) $report['scanned'], 'mirrora-rtl-audit' ) ),
				esc_html( number_format_i18n( (int) $report['scanned'] ) ),
				esc_html( $when )
			);
			if ( ! empty( $report['skipped'] ) ) {
				echo ' ';
				printf(
					/* translators: %s: number of files. */
					esc_html( _n( '%s file skipped (too large or unreadable).', '%s files skipped (too large or unreadable).', (int) $report['skipped'], 'mirrora-rtl-audit' ) ),
					esc_html( number_format_i18n( (int) $report['skipped'] ) )
				);
			}
			?>
		</p>
		<?php if ( ! empty( $report['truncated'] ) ) : ?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'The scan hit its limits, so results are partial. The highest-severity findings are shown first.', 'mirrora-rtl-audit' ); ?></p></div>
		<?php endif; ?>
		<div class="rtld-cards">
			<?php foreach ( $cards as $card ) : ?>
				<div class="rtld-card rtld-card--<?php echo esc_attr( $card[0] ); ?>">
					<span class="rtld-card__num"><?php echo esc_html( number_format_i18n( (int) $card[2] ) ); ?></span>
					<span class="rtld-card__label"><?php echo esc_html( $card[1] ); ?></span>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Findings table.
	 *
	 * @param array $report Report.
	 */
	private static function render_table( array $report ) {
		if ( empty( $report['scanned'] ) ) {
			echo '<p>' . esc_html__( 'No stylesheets could be scanned, so there is nothing to report yet.', 'mirrora-rtl-audit' ) . '</p>';
			return;
		}
		if ( ! $report['findings'] ) {
			echo '<p class="rtld-clean">' . esc_html__( 'No physical-direction CSS found. Your active theme and plugins look RTL-ready.', 'mirrora-rtl-audit' ) . '</p>';
			return;
		}
		// Counted from the stored rows so the numbers match the table, even after truncation or with same-named sources.
		$sources = array();
		$covered = 0;
		foreach ( $report['findings'] as $f ) {
			$sources[ $f['source'] ] = ( isset( $sources[ $f['source'] ] ) ? $sources[ $f['source'] ] : 0 ) + 1;
			$covered                += $f['covered'] ? 1 : 0;
		}
		if ( count( $report['findings'] ) === $covered ) {
			echo '<p class="rtld-clean">';
			printf(
				/* translators: %s: number of findings. */
				esc_html( _n( 'Nothing to fix. %s finding is already covered by an RTL stylesheet. Tick the box below to see it.', 'Nothing to fix. %s findings are already covered by RTL stylesheets. Tick the box below to see them.', $covered, 'mirrora-rtl-audit' ) ),
				esc_html( number_format_i18n( $covered ) )
			);
			echo '</p>';
		}
		?>
		<div class="rtld-filters">
			<label>
				<span class="screen-reader-text"><?php esc_html_e( 'Severity', 'mirrora-rtl-audit' ); ?></span>
				<select id="rtld-filter-sev">
					<option value=""><?php esc_html_e( 'All severities', 'mirrora-rtl-audit' ); ?></option>
					<option value="high"><?php esc_html_e( 'High', 'mirrora-rtl-audit' ); ?></option>
					<option value="medium"><?php esc_html_e( 'Medium', 'mirrora-rtl-audit' ); ?></option>
					<option value="low"><?php esc_html_e( 'Low', 'mirrora-rtl-audit' ); ?></option>
				</select>
			</label>
			<label>
				<span class="screen-reader-text"><?php esc_html_e( 'Source', 'mirrora-rtl-audit' ); ?></span>
				<select id="rtld-filter-source">
					<option value=""><?php esc_html_e( 'All themes and plugins', 'mirrora-rtl-audit' ); ?></option>
					<?php foreach ( $sources as $name => $count ) : ?>
						<option value="<?php echo esc_attr( $name ); ?>">
						<?php
							/* translators: 1: theme or plugin name, 2: number of findings. */
							echo esc_html( sprintf( __( '%1$s (%2$s)', 'mirrora-rtl-audit' ), $name, number_format_i18n( $count ) ) );
						?>
							</option>
					<?php endforeach; ?>
				</select>
			</label>
			<label>
				<span class="screen-reader-text"><?php esc_html_e( 'Search', 'mirrora-rtl-audit' ); ?></span>
				<input type="search" id="rtld-search" placeholder="<?php esc_attr_e( 'Filter by file, selector or property', 'mirrora-rtl-audit' ); ?>">
			</label>
			<label class="rtld-check">
				<input type="checkbox" id="rtld-show-covered">
				<?php esc_html_e( 'Show findings covered by an RTL stylesheet', 'mirrora-rtl-audit' ); ?>
			</label>
			<button type="button" class="button" id="rtld-export"><?php esc_html_e( 'Export CSV', 'mirrora-rtl-audit' ); ?></button>
			<span class="rtld-count" id="rtld-count" aria-live="polite"></span>
		</div>

		<table class="widefat striped rtld-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Severity', 'mirrora-rtl-audit' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Location', 'mirrora-rtl-audit' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Selector', 'mirrora-rtl-audit' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Found', 'mirrora-rtl-audit' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Suggested fix', 'mirrora-rtl-audit' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $report['findings'] as $f ) : ?>
					<?php
					$decl = $f['property'] . ': ' . $f['value'] . ';';
					$loc  = $f['file'] . ':' . $f['line'] . ':' . $f['col'];
					?>
					<tr
						data-sev="<?php echo esc_attr( $f['severity'] ); ?>"
						data-source="<?php echo esc_attr( $f['source'] ); ?>"
						data-covered="<?php echo esc_attr( $f['covered'] ? '1' : '0' ); ?>"
						data-loc="<?php echo esc_attr( $loc ); ?>"
						data-selector="<?php echo esc_attr( $f['selector'] ); ?>"
						data-decl="<?php echo esc_attr( $decl ); ?>"
						data-fix="<?php echo esc_attr( $f['suggestion'] ); ?>"
						<?php
						if ( $f['covered'] ) {
							echo 'hidden';
						}
						?>
					>
						<td>
							<span class="rtld-sev rtld-sev--<?php echo esc_attr( $f['severity'] ); ?>"><?php echo esc_html( self::severity_label( $f['severity'] ) ); ?></span>
							<?php if ( $f['covered'] ) : ?>
								<span class="rtld-covered"><?php esc_html_e( 'Covered', 'mirrora-rtl-audit' ); ?></span>
							<?php endif; ?>
						</td>
						<td>
							<strong><?php echo esc_html( $f['source'] ); ?></strong><br>
							<code class="rtld-path"><?php echo esc_html( $loc ); ?></code>
						</td>
						<td><code><?php echo esc_html( $f['selector'] ); ?></code></td>
						<td>
							<code><?php echo esc_html( $decl ); ?></code>
							<p class="rtld-why"><?php echo esc_html( self::rule_label( $f['rule'] ) ); ?></p>
						</td>
						<td class="rtld-fix">
							<code><?php echo esc_html( $f['suggestion'] ); ?></code>
							<button type="button" class="button-link rtld-copy"><?php esc_html_e( 'Copy', 'mirrora-rtl-audit' ); ?></button>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}
}
