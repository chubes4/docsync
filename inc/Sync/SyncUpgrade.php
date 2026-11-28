<?php
/** Migrate settings from DocSync's former GitHub sync engine. */

namespace DocSync\Sync;

class SyncUpgrade {

	private const VERSION = 1;

	public static function run(): void {
		if ( (int) get_option( 'docsync_db_version' ) >= self::VERSION ) {
			return;
		}

		$pat = trim( (string) get_option( 'docsync_github_pat' ) );
		if ( '' === $pat ) {
			$pat = trim( (string) get_option( 'chubes_docs_github_pat' ) );
		}

		if ( '' !== $pat ) {
			$providers = apply_filters( 'datamachine_auth_providers', array() );
			$github    = $providers['github'] ?? null;
			// Preserve the saved token so the next request can retry a failed migration.
			if ( ! $github ) {
				return;
			}
			$config = $github->get_config();
			if ( empty( $config['access_token'] ) && ! $github->save_config( array( 'access_token' => $pat ) ) ) {
				return;
			}
		}

		foreach ( array( 'docsync_github_sync', 'chubes_docs_github_sync' ) as $hook ) {
			if ( false === wp_clear_scheduled_hook( $hook ) ) {
				return;
			}
		}

		foreach ( array( 'docsync_github_pat', 'docsync_sync_interval', 'chubes_docs_github_pat', 'chubes_docs_sync_interval', 'docsync_last_cron_sync' ) as $option ) {
			delete_option( $option );
		}

		update_option( 'docsync_db_version', self::VERSION, false );
	}
}
