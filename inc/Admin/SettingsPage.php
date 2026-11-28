<?php
/**
 * Settings Page
 *
 * Admin settings page for GitHub sync configuration.
 * Located under Documentation → Settings.
 */

namespace DocSync\Admin;

use DocSync\Api\Controllers\SyncTriggerController;

class SettingsPage {

	const PAGE_SLUG    = 'docsync-settings';
	const OPTION_GROUP = 'docsync_settings';

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
	}

	/**
	 * Add settings submenu under Documentation.
	 */
	public static function add_menu(): void {
		add_submenu_page(
			'edit.php?post_type=documentation',
			__( 'Docs Settings', 'docsync' ),
			__( 'Settings', 'docsync' ),
			'manage_options',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Register settings fields.
	 */
	public static function register_settings(): void {
		register_setting(
			self::OPTION_GROUP,
			SyncTriggerController::OPTION_SYNC_TOKEN,
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			)
		);

		register_setting(
			self::OPTION_GROUP,
			SyncTriggerController::OPTION_WEBHOOK_SECRET,
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			)
		);

		add_settings_section(
			'docsync_github_section',
			__( 'Sync', 'docsync' ),
			array( __CLASS__, 'render_section' ),
			self::PAGE_SLUG
		);

		// Sync Trigger section.
		add_settings_section(
			'docsync_sync_trigger_section',
			__( 'Sync Trigger', 'docsync' ),
			array( __CLASS__, 'render_sync_trigger_section' ),
			self::PAGE_SLUG
		);

		add_settings_field(
			'docsync_sync_token',
			__( 'Sync Token', 'docsync' ),
			array( __CLASS__, 'render_sync_token_field' ),
			self::PAGE_SLUG,
			'docsync_sync_trigger_section'
		);

		add_settings_field(
			'docsync_webhook_secret',
			__( 'Webhook Secret', 'docsync' ),
			array( __CLASS__, 'render_webhook_secret_field' ),
			self::PAGE_SLUG,
			'docsync_sync_trigger_section'
		);
	}

	/**
	 * Describe where project flows and GitHub credentials are managed.
	 */
	public static function render_section(): void {
		echo '<p>' . esc_html__( 'Syncing runs as Data Machine flows, one per project. Manage your flows and GitHub authentication in Data Machine.', 'docsync' ) . '</p>';
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=datamachine-pipelines' ) ) . '">' . esc_html__( 'Open Data Machine', 'docsync' ) . '</a></p>';
	}

	/**
	 * Render sync trigger section description.
	 */
	public static function render_sync_trigger_section(): void {
		$endpoint = rest_url( 'docsync/v1/sync' );
		echo '<p>';
		printf(
			/* translators: %s: REST endpoint URL */
			esc_html__( 'Configure authentication for the sync trigger endpoint. Any HTTP client can POST to %s to trigger a project sync.', 'docsync' ),
			'<code>' . esc_html( $endpoint ) . '</code>'
		);
		echo '</p>';
		echo '<p class="description">';
		esc_html_e( 'Configure at least one of the options below. Bearer token works with any caller. Webhook secret validates GitHub push event signatures.', 'docsync' );
		echo '</p>';
	}

	/**
	 * Render sync token field.
	 */
	public static function render_sync_token_field(): void {
		$value  = get_option( SyncTriggerController::OPTION_SYNC_TOKEN, '' );
		$masked = ! empty( $value ) ? str_repeat( '*', 8 ) . substr( $value, -4 ) : '';
		?>
		<input
			type="password"
			id="<?php echo esc_attr( SyncTriggerController::OPTION_SYNC_TOKEN ); ?>"
			name="<?php echo esc_attr( SyncTriggerController::OPTION_SYNC_TOKEN ); ?>"
			value="<?php echo esc_attr( $value ); ?>"
			class="regular-text"
			autocomplete="new-password"
		/>
		<?php if ( ! empty( $masked ) ) : ?>
			<p class="description">
				<?php
				printf(
					/* translators: %s: masked token */
					esc_html__( 'Current token: %s', 'docsync' ),
					'<code>' . esc_html( $masked ) . '</code>'
				);
				?>
			</p>
		<?php endif; ?>
		<p class="description">
			<?php esc_html_e( 'Bearer token for authenticating sync requests. Use with: Authorization: Bearer <token>', 'docsync' ); ?>
		</p>
		<?php
	}

	/**
	 * Render webhook secret field.
	 */
	public static function render_webhook_secret_field(): void {
		$value  = get_option( SyncTriggerController::OPTION_WEBHOOK_SECRET, '' );
		$masked = ! empty( $value ) ? str_repeat( '*', 8 ) . substr( $value, -4 ) : '';
		?>
		<input
			type="password"
			id="<?php echo esc_attr( SyncTriggerController::OPTION_WEBHOOK_SECRET ); ?>"
			name="<?php echo esc_attr( SyncTriggerController::OPTION_WEBHOOK_SECRET ); ?>"
			value="<?php echo esc_attr( $value ); ?>"
			class="regular-text"
			autocomplete="new-password"
		/>
		<?php if ( ! empty( $masked ) ) : ?>
			<p class="description">
				<?php
				printf(
					/* translators: %s: masked secret */
					esc_html__( 'Current secret: %s', 'docsync' ),
					'<code>' . esc_html( $masked ) . '</code>'
				);
				?>
			</p>
		<?php endif; ?>
		<p class="description">
			<?php esc_html_e( 'GitHub webhook secret for validating x-hub-signature-256 headers. Set the same value in your GitHub repo webhook settings.', 'docsync' ); ?>
		</p>
		<?php
	}

	/**
	 * Render settings page.
	 */
	public static function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

			<?php settings_errors( 'docsync_messages' ); ?>

			<form action="options.php" method="post">
				<?php
				settings_fields( self::OPTION_GROUP );
				do_settings_sections( self::PAGE_SLUG );
				submit_button( __( 'Save Settings', 'docsync' ) );
				?>
			</form>

			<hr />

			<h2><?php esc_html_e( 'Manual Sync', 'docsync' ); ?></h2>
			<p><?php esc_html_e( 'Queue the Data Machine flows for all configured projects.', 'docsync' ); ?></p>
			<button type="button" class="button button-secondary" id="docsync-sync-all">
				<?php esc_html_e( 'Sync All Now', 'docsync' ); ?>
			</button>
			<span id="docsync-sync-status"></span>
		</div>
		<?php
	}
}
