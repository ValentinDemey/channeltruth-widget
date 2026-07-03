<?php
/**
 * Admin screens: the "ChannelTruth" menu under WooCommerce, with a
 * Dashboard tab and a Settings tab.
 *
 * @package ASWC
 */

namespace ASWC;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the admin menu, renders both tabs, and handles the settings
 * form, CSV export download, and "delete all my data" actions.
 *
 * Uses a plain form (nonce + capability check + per-field sanitization)
 * rather than the Settings API, because the repeatable "options" list
 * (add/remove/reorder channel buttons) doesn't map cleanly onto
 * register_setting()'s single-callback model — see includes/README
 * notes in the developer README for the reasoning.
 */
class Admin {

	/**
	 * Hook suffix of our admin page, used to conditionally enqueue assets.
	 *
	 * @var string
	 */
	private $page_hook = '';

	/**
	 * Registers admin hooks.
	 */
	public function hooks() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_aswc_save_settings', array( $this, 'handle_save_settings' ) );
		add_action( 'admin_post_aswc_delete_data', array( $this, 'handle_delete_data' ) );
		add_action( 'admin_post_aswc_export_csv', array( $this, 'handle_export_csv' ) );
	}

	/**
	 * Adds the "ChannelTruth" submenu page under WooCommerce.
	 */
	public function register_menu() {
		$this->page_hook = add_submenu_page(
			'woocommerce',
			__( 'ChannelTruth', 'attribution-survey-for-wc' ),
			__( 'ChannelTruth', 'attribution-survey-for-wc' ),
			'manage_woocommerce',
			'aswc-attribution-survey',
			array( $this, 'render_page' )
		);
	}

	/**
	 * Enqueues admin CSS/JS, but only on our own admin page.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( $hook_suffix !== $this->page_hook ) {
			return;
		}

		wp_enqueue_style( 'aswc-admin', ASWC_PLUGIN_URL . 'assets/css/admin.css', array(), ASWC_VERSION );

		// The widget's own stylesheet, so the Settings tab's live preview
		// looks exactly like what customers see on the front end.
		wp_enqueue_style( 'aswc-widget', ASWC_PLUGIN_URL . 'assets/css/widget.css', array(), ASWC_VERSION );

		// Chart.js is vendored locally (no CDN) and only ever loaded here.
		wp_enqueue_script( 'aswc-chartjs', ASWC_PLUGIN_URL . 'assets/vendor/chart.umd.js', array(), '4.4.4', true );
		wp_enqueue_script( 'aswc-admin', ASWC_PLUGIN_URL . 'assets/js/admin.js', array( 'aswc-chartjs' ), ASWC_VERSION, true );

		wp_localize_script(
			'aswc-admin',
			'aswcAdmin',
			array(
				'restUrl'   => esc_url_raw( rest_url( 'aswc/v1/' ) ),
				'nonce'     => wp_create_nonce( 'wp_rest' ),
				'connected' => Plugin::is_connected(),
				'strings'   => array(
					'loadError'         => __( 'Could not load stats from the attribution API.', 'attribution-survey-for-wc' ),
					'noData'            => __( 'No data yet for this period.', 'attribution-survey-for-wc' ),
					'responses'         => __( 'Responses', 'attribution-survey-for-wc' ),
					'revenue'           => __( 'Revenue', 'attribution-survey-for-wc' ),
					'other'             => __( 'Other', 'attribution-survey-for-wc' ),
					'otherPlaceholder'  => __( 'Tell us more…', 'attribution-survey-for-wc' ),
					'submit'            => __( 'Submit', 'attribution-survey-for-wc' ),
					'previewNoQuestion' => __( 'Enter a question above to preview it here.', 'attribution-survey-for-wc' ),
					'previewNoOptions'  => __( 'Add at least one option above to preview it here.', 'attribution-survey-for-wc' ),
					'previewDisabled'   => __( 'The survey is currently disabled — customers won\'t see it.', 'attribution-survey-for-wc' ),
				),
			)
		);
	}

	/**
	 * Renders the page shell (tabs + notices) and delegates to the
	 * active tab's render method.
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'attribution-survey-for-wc' ) );
		}

		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'dashboard'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab navigation, no state change.
		if ( ! in_array( $tab, array( 'dashboard', 'settings' ), true ) ) {
			$tab = 'dashboard';
		}

		echo '<div class="wrap aswc-wrap">';
		echo '<h1>' . esc_html__( 'ChannelTruth', 'attribution-survey-for-wc' ) . '</h1>';
		echo '<p class="aswc-tagline">' . esc_html__( 'Attribution Survey (for WooCommerce)', 'attribution-survey-for-wc' ) . '</p>';

		$this->render_notices();

		if ( ! Plugin::is_connected() ) {
			printf(
				'<div class="notice notice-warning inline"><p>%s</p></div>',
				esc_html__( 'This site is not currently connected to the attribution API. Data shown below may be unavailable until the connection succeeds.', 'attribution-survey-for-wc' )
			);
		}

		printf(
			'<h2 class="nav-tab-wrapper">
				<a href="%1$s" class="nav-tab %2$s">%4$s</a>
				<a href="%3$s" class="nav-tab %5$s">%6$s</a>
			</h2>',
			esc_url( $this->tab_url( 'dashboard' ) ),
			'dashboard' === $tab ? 'nav-tab-active' : '',
			esc_url( $this->tab_url( 'settings' ) ),
			esc_html__( 'Dashboard', 'attribution-survey-for-wc' ),
			'settings' === $tab ? 'nav-tab-active' : '',
			esc_html__( 'Settings', 'attribution-survey-for-wc' )
		);

		echo '<div class="aswc-tab-content">';
		if ( 'settings' === $tab ) {
			$this->render_settings_tab();
		} else {
			$this->render_dashboard_tab();
		}
		echo '</div>';

		echo '</div>';
	}

	/**
	 * Builds the URL for a given tab on our admin page.
	 *
	 * @param string $tab Tab slug.
	 * @return string
	 */
	private function tab_url( $tab ) {
		return add_query_arg(
			array(
				'page' => 'aswc-attribution-survey',
				'tab'  => $tab,
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Shows one-off notices after redirects from form/action handlers.
	 */
	private function render_notices() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flags set by our own redirects, no state change here.
		if ( isset( $_GET['aswc_notice'] ) ) {
			$notice = sanitize_key( wp_unslash( $_GET['aswc_notice'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

			$messages = array(
				'settings_saved' => array( 'success', __( 'Settings saved.', 'attribution-survey-for-wc' ) ),
				'data_deleted'   => array( 'success', __( 'All remote survey data for this site has been deleted.', 'attribution-survey-for-wc' ) ),
				'delete_failed'  => array( 'error', __( 'Could not delete remote data. Please try again.', 'attribution-survey-for-wc' ) ),
				'not_connected'  => array( 'error', __( 'This site is not connected to the attribution API yet.', 'attribution-survey-for-wc' ) ),
			);

			if ( isset( $messages[ $notice ] ) ) {
				printf(
					'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
					esc_attr( $messages[ $notice ][0] ),
					esc_html( $messages[ $notice ][1] )
				);
			}
		}
	}

	/**
	 * Renders the Dashboard tab shell. Actual numbers/charts are fetched
	 * client-side (admin.js) from the aswc/v1/stats/* REST proxy so this
	 * page load never blocks on the external API.
	 */
	private function render_dashboard_tab() {
		$this->render_quota_notice();
		?>
		<div class="aswc-dashboard" data-aswc-connected="<?php echo esc_attr( Plugin::is_connected() ? '1' : '0' ); ?>">
			<div class="aswc-period-selector">
				<label for="aswc-period"><?php esc_html_e( 'Period', 'attribution-survey-for-wc' ); ?></label>
				<select id="aswc-period">
					<option value="7"><?php esc_html_e( 'Last 7 days', 'attribution-survey-for-wc' ); ?></option>
					<option value="30" selected="selected"><?php esc_html_e( 'Last 30 days', 'attribution-survey-for-wc' ); ?></option>
					<option value="90"><?php esc_html_e( 'Last 90 days', 'attribution-survey-for-wc' ); ?></option>
				</select>
			</div>

			<div class="aswc-cards">
				<div class="aswc-card">
					<span class="aswc-card-label"><?php esc_html_e( 'Total responses', 'attribution-survey-for-wc' ); ?></span>
					<span class="aswc-card-value" id="aswc-card-responses">&ndash;</span>
				</div>
				<div class="aswc-card">
					<span class="aswc-card-label"><?php esc_html_e( 'Response rate', 'attribution-survey-for-wc' ); ?></span>
					<span class="aswc-card-value" id="aswc-card-rate">&ndash;</span>
				</div>
				<div class="aswc-card">
					<span class="aswc-card-label"><?php esc_html_e( 'Top channel', 'attribution-survey-for-wc' ); ?></span>
					<span class="aswc-card-value" id="aswc-card-top-channel">&ndash;</span>
				</div>
			</div>

			<div class="aswc-charts">
				<div class="aswc-chart-box">
					<h2><?php esc_html_e( 'Responses by channel', 'attribution-survey-for-wc' ); ?></h2>
					<canvas id="aswc-chart-responses" role="img" aria-label="<?php esc_attr_e( 'Bar chart of survey responses by channel', 'attribution-survey-for-wc' ); ?>"></canvas>
				</div>
				<div class="aswc-chart-box">
					<h2><?php esc_html_e( 'Revenue by channel', 'attribution-survey-for-wc' ); ?></h2>
					<canvas id="aswc-chart-revenue" role="img" aria-label="<?php esc_attr_e( 'Bar chart of revenue by channel', 'attribution-survey-for-wc' ); ?>"></canvas>
				</div>
			</div>

			<table class="wp-list-table widefat striped aswc-channel-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Channel', 'attribution-survey-for-wc' ); ?></th>
						<th><?php esc_html_e( 'Responses', 'attribution-survey-for-wc' ); ?></th>
						<th><?php esc_html_e( 'Share', 'attribution-survey-for-wc' ); ?></th>
						<th><?php esc_html_e( 'Revenue', 'attribution-survey-for-wc' ); ?></th>
						<th><?php esc_html_e( 'AOV', 'attribution-survey-for-wc' ); ?></th>
					</tr>
				</thead>
				<tbody id="aswc-channel-table-body">
					<tr><td colspan="5"><?php esc_html_e( 'Loading…', 'attribution-survey-for-wc' ); ?></td></tr>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Shows a warning banner on the Dashboard tab when the Free plan's
	 * monthly response quota has been reached, with the reset date and
	 * an upgrade link.
	 */
	private function render_quota_notice() {
		$quota = $this->get_quota_status();
		if ( ! $quota || empty( $quota['quota_reached'] ) ) {
			return;
		}

		$reset_date = ! empty( $quota['resets_at'] )
			? date_i18n( get_option( 'date_format' ), strtotime( $quota['resets_at'] ) )
			: '';

		$upgrade_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( function_exists( __NAMESPACE__ . '\\aswc_fs' ) ? aswc_fs()->get_upgrade_url() : admin_url( 'admin.php?page=aswc-attribution-survey-pricing' ) ),
			esc_html__( 'Upgrade to Pro', 'attribution-survey-for-wc' )
		);

		printf(
			'<div class="notice notice-warning inline"><p>%s</p></div>',
			sprintf(
				/* translators: 1: monthly response limit, 2: quota reset date, 3: "Upgrade to Pro" link. */
				esc_html__( 'You\'ve reached your Free plan limit of %1$d responses this month. New responses won\'t be recorded until the quota resets on %2$s. %3$s for unlimited responses.', 'attribution-survey-for-wc' ),
				(int) $quota['monthly_limit'],
				esc_html( $reset_date ),
				$upgrade_link
			)
		);
	}

	/**
	 * Fetches (and caches for 15 minutes) this site's quota status from
	 * the attribution API.
	 *
	 * @return array|null Null if not connected or the API call failed.
	 */
	private function get_quota_status() {
		$cached = get_transient( 'aswc_quota_status' );
		if ( false !== $cached ) {
			return $cached;
		}

		if ( ! Plugin::is_connected() ) {
			return null;
		}

		$client = new Api_Client();
		$result = $client->get_quota();

		if ( is_wp_error( $result ) ) {
			return null;
		}

		set_transient( 'aswc_quota_status', $result, 15 * MINUTE_IN_SECONDS );
		return $result;
	}

	/**
	 * Renders the Settings tab form.
	 */
	private function render_settings_tab() {
		$settings    = Plugin::get_settings();
		$export_to   = gmdate( 'Y-m-d' );
		$export_from = gmdate( 'Y-m-d', strtotime( '-30 days' ) );
		$export_url  = wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'aswc_export_csv',
					'from'   => $export_from,
					'to'     => $export_to,
				),
				admin_url( 'admin-post.php' )
			),
			'aswc_export_csv'
		);
		$delete_url  = wp_nonce_url(
			add_query_arg( array( 'action' => 'aswc_delete_data' ), admin_url( 'admin-post.php' ) ),
			'aswc_delete_data'
		);
		?>
		<div class="aswc-settings-layout">
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="aswc-settings-form aswc-settings-form-col">
			<input type="hidden" name="action" value="aswc_save_settings" />
			<?php wp_nonce_field( 'aswc_save_settings' ); ?>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Enable survey', 'attribution-survey-for-wc' ); ?></th>
					<td>
						<label>
							<input type="checkbox" id="aswc_enabled" name="aswc_enabled" value="1" <?php checked( ! empty( $settings['enabled'] ) ); ?> />
							<?php esc_html_e( 'Show the survey to customers on the order confirmation page.', 'attribution-survey-for-wc' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="aswc_question"><?php esc_html_e( 'Question', 'attribution-survey-for-wc' ); ?></label></th>
					<td>
						<input type="text" id="aswc_question" name="aswc_question" class="regular-text" value="<?php echo esc_attr( $settings['question'] ); ?>" />
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Options', 'attribution-survey-for-wc' ); ?></th>
					<td>
						<div id="aswc-options-repeater">
							<?php foreach ( $settings['options'] as $index => $option ) : ?>
								<div class="aswc-option-row" data-row-key="<?php echo esc_attr( $index ); ?>">
									<input type="text" class="regular-text" name="aswc_options[<?php echo esc_attr( $index ); ?>][label]" value="<?php echo esc_attr( $option['label'] ); ?>" placeholder="<?php esc_attr_e( 'Label shown to customers', 'attribution-survey-for-wc' ); ?>" />
									<input type="hidden" name="aswc_options[<?php echo esc_attr( $index ); ?>][slug]" value="<?php echo esc_attr( $option['slug'] ); ?>" />
									<button type="button" class="button aswc-move-up" aria-label="<?php esc_attr_e( 'Move option up', 'attribution-survey-for-wc' ); ?>">&uarr;</button>
									<button type="button" class="button aswc-move-down" aria-label="<?php esc_attr_e( 'Move option down', 'attribution-survey-for-wc' ); ?>">&darr;</button>
									<button type="button" class="button aswc-remove-option" aria-label="<?php esc_attr_e( 'Remove option', 'attribution-survey-for-wc' ); ?>">&times;</button>
								</div>
							<?php endforeach; ?>
						</div>
						<p><button type="button" class="button" id="aswc-add-option"><?php esc_html_e( '+ Add option', 'attribution-survey-for-wc' ); ?></button></p>
						<p class="description"><?php esc_html_e( 'The slug for each option is generated automatically from its label and used to identify the channel in reports.', 'attribution-survey-for-wc' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( '"Other" option', 'attribution-survey-for-wc' ); ?></th>
					<td>
						<label>
							<input type="checkbox" id="aswc_other_enabled" name="aswc_other_enabled" value="1" <?php checked( ! empty( $settings['other_enabled'] ) ); ?> />
							<?php esc_html_e( 'Add an "Other" button with a free-text field.', 'attribution-survey-for-wc' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Position', 'attribution-survey-for-wc' ); ?></th>
					<td>
						<label>
							<input type="radio" name="aswc_position" value="hook" <?php checked( 'hook', $settings['position'] ); ?> />
							<?php esc_html_e( 'Automatic (order confirmation page)', 'attribution-survey-for-wc' ); ?>
						</label>
						<br />
						<label>
							<input type="radio" name="aswc_position" value="shortcode" <?php checked( 'shortcode', $settings['position'] ); ?> />
							<?php
							printf(
								/* translators: %s: [aswc_survey] shortcode tag. */
								esc_html__( 'Manual — I will place the %s shortcode myself.', 'attribution-survey-for-wc' ),
								'<code>[aswc_survey]</code>'
							);
							?>
						</label>
					</td>
				</tr>
			</table>

			<?php submit_button( __( 'Save settings', 'attribution-survey-for-wc' ) ); ?>
		</form>

		<div class="aswc-settings-preview-col">
			<h2><?php esc_html_e( 'Preview', 'attribution-survey-for-wc' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Updates as you edit the form. This is what customers will see on the order confirmation page — unsaved changes included.', 'attribution-survey-for-wc' ); ?></p>
			<div class="aswc-preview-frame">
				<div id="aswc-settings-preview" class="aswc-survey-widget"></div>
			</div>
		</div>
		</div>

		<hr />

		<h2><?php esc_html_e( 'Data export', 'attribution-survey-for-wc' ); ?></h2>
		<?php if ( Plugin::is_pro() ) : ?>
			<p>
				<a href="<?php echo esc_url( $export_url ); ?>" class="button">
					<?php esc_html_e( 'Download CSV (last 30 days)', 'attribution-survey-for-wc' ); ?>
				</a>
			</p>
		<?php else : ?>
			<p>
				<button type="button" class="button" disabled="disabled" aria-disabled="true">
					🔒 <?php esc_html_e( 'Download CSV (last 30 days)', 'attribution-survey-for-wc' ); ?>
				</button>
				<span class="aswc-pro-badge"><?php esc_html_e( 'PRO', 'attribution-survey-for-wc' ); ?></span>
			</p>
			<p class="description">
				<?php
				printf(
					/* translators: %s: link to the upgrade/pricing page. */
					esc_html__( 'CSV export is a Pro feature. %s to unlock it.', 'attribution-survey-for-wc' ),
					sprintf(
						'<a href="%s">%s</a>',
						esc_url( function_exists( __NAMESPACE__ . '\\aswc_fs' ) ? aswc_fs()->get_upgrade_url() : admin_url( 'admin.php?page=aswc-attribution-survey-pricing' ) ),
						esc_html__( 'Upgrade to Pro', 'attribution-survey-for-wc' )
					)
				);
				?>
			</p>
		<?php endif; ?>

		<h2><?php esc_html_e( 'Danger zone', 'attribution-survey-for-wc' ); ?></h2>
		<p><?php esc_html_e( 'Permanently deletes every survey response and daily rollup this site has sent to the attribution API. This cannot be undone.', 'attribution-survey-for-wc' ); ?></p>
		<p>
			<a href="<?php echo esc_url( $delete_url ); ?>" class="button button-link-delete aswc-delete-data" data-confirm="<?php esc_attr_e( 'Delete all attribution survey data for this site? This cannot be undone.', 'attribution-survey-for-wc' ); ?>">
				<?php esc_html_e( 'Delete all my data', 'attribution-survey-for-wc' ); ?>
			</a>
		</p>
		<?php
	}

	/**
	 * Handles the settings form submission.
	 */
	public function handle_save_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'attribution-survey-for-wc' ) );
		}
		check_admin_referer( 'aswc_save_settings' );

		$defaults = Plugin::default_settings();

		$question     = isset( $_POST['aswc_question'] ) ? sanitize_text_field( wp_unslash( $_POST['aswc_question'] ) ) : '';
		$position_raw = isset( $_POST['aswc_position'] ) ? sanitize_key( wp_unslash( $_POST['aswc_position'] ) ) : 'hook';
		$position     = ( 'shortcode' === $position_raw ) ? 'shortcode' : 'hook';

		$options = array();
		if ( isset( $_POST['aswc_options'] ) && is_array( $_POST['aswc_options'] ) ) {
			$raw_options = wp_unslash( $_POST['aswc_options'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each field is sanitized individually below; the array itself carries no directly-output value.
			foreach ( $raw_options as $row ) {
				if ( ! is_array( $row ) || empty( $row['label'] ) ) {
					continue;
				}
				$label = sanitize_text_field( $row['label'] );
				if ( '' === $label ) {
					continue;
				}
				$slug = ! empty( $row['slug'] ) ? sanitize_key( $row['slug'] ) : sanitize_key( $label );
				if ( '' === $slug ) {
					continue;
				}
				$options[] = array(
					'slug'  => $slug,
					'label' => $label,
				);
			}
		}
		if ( empty( $options ) ) {
			$options = $defaults['options'];
		}

		$settings = array(
			'enabled'       => ! empty( $_POST['aswc_enabled'] ),
			'question'      => '' !== $question ? $question : $defaults['question'],
			'options'       => $options,
			'other_enabled' => ! empty( $_POST['aswc_other_enabled'] ),
			'position'      => $position,
		);

		update_option( 'aswc_settings', $settings );

		wp_safe_redirect( $this->tab_url_with_notice( 'settings', 'settings_saved' ) );
		exit;
	}

	/**
	 * Handles the "Delete all my data" action.
	 */
	public function handle_delete_data() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'attribution-survey-for-wc' ) );
		}
		check_admin_referer( 'aswc_delete_data' );

		$site_id = get_option( 'aswc_site_id' );

		if ( ! $site_id ) {
			wp_safe_redirect( $this->tab_url_with_notice( 'settings', 'not_connected' ) );
			exit;
		}

		$client = new Api_Client();
		$result = $client->delete_site_data( $site_id );

		$this->clear_stats_cache();

		if ( is_wp_error( $result ) ) {
			wp_safe_redirect( $this->tab_url_with_notice( 'settings', 'delete_failed' ) );
			exit;
		}

		wp_safe_redirect( $this->tab_url_with_notice( 'settings', 'data_deleted' ) );
		exit;
	}

	/**
	 * Streams the CSV export from the API back to the browser.
	 */
	public function handle_export_csv() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'attribution-survey-for-wc' ) );
		}
		check_admin_referer( 'aswc_export_csv' );

		if ( ! Plugin::is_pro() ) {
			wp_die(
				sprintf(
					/* translators: %s: link to the upgrade/pricing page. */
					esc_html__( 'CSV export is a Pro feature. %s to unlock it.', 'attribution-survey-for-wc' ),
					sprintf(
						'<a href="%s">%s</a>',
						esc_url( function_exists( __NAMESPACE__ . '\\aswc_fs' ) ? aswc_fs()->get_upgrade_url() : admin_url( 'admin.php?page=aswc-attribution-survey-pricing' ) ),
						esc_html__( 'Upgrade to Pro', 'attribution-survey-for-wc' )
					)
				)
			);
		}

		$from = isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : gmdate( 'Y-m-d', strtotime( '-30 days' ) );
		$to   = isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : gmdate( 'Y-m-d' );

		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ) {
			$from = gmdate( 'Y-m-d', strtotime( '-30 days' ) );
		}
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ) {
			$to = gmdate( 'Y-m-d' );
		}

		$client   = new Api_Client();
		$response = $client->get_export_csv( $from, $to );

		if ( is_wp_error( $response ) ) {
			wp_die( esc_html( $response->get_error_message() ) );
		}

		$status = wp_remote_retrieve_response_code( $response );
		if ( 402 === $status ) {
			wp_die( esc_html__( 'The attribution API reports this site is not on a Pro plan. If you just upgraded, wait a minute and try again.', 'attribution-survey-for-wc' ) );
		}
		if ( $status < 200 || $status >= 300 ) {
			wp_die( esc_html__( 'The attribution API could not generate the export.', 'attribution-survey-for-wc' ) );
		}

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="attribution-survey-' . preg_replace( '/[^0-9A-Za-z_-]/', '', $from . '-to-' . $to ) . '.csv"' );
		echo wp_remote_retrieve_body( $response ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- streaming a CSV file body, not HTML.
		exit;
	}

	/**
	 * Builds a tab URL with a one-off notice query arg.
	 *
	 * @param string $tab    Tab slug.
	 * @param string $notice Notice key (see render_notices()).
	 * @return string
	 */
	private function tab_url_with_notice( $tab, $notice ) {
		return add_query_arg( array( 'aswc_notice' => $notice ), $this->tab_url( $tab ) );
	}

	/**
	 * Clears every cached aswc/v1/stats/* transient (they're keyed per
	 * date-range, so there's no fixed key to pass to delete_transient()).
	 */
	private function clear_stats_cache() {
		global $wpdb;

		// Direct query, no caching: this deletes cache entries themselves
		// (prefix-matched transients), so there is nothing to cache and no
		// Transients API call that can target a whole key prefix at once.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_aswc_stats_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_aswc_stats_' ) . '%'
			)
		);
	}
}
