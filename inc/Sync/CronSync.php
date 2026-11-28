<?php
/**
 * Cron Sync Runner
 *
 * Handles scheduled sync of all GitHub repositories with documentation.
 * Loops through project terms with GitHub URLs and syncs each one.
 */

namespace DocSync\Sync;

use DocSync\Core\Project;

class CronSync {

	const CRON_HOOK       = 'docsync_github_sync';
	const OPTION_INTERVAL = 'docsync_sync_interval';
	const OPTION_PAT      = 'docsync_github_pat';

	public static function init(): void {
		add_action( self::CRON_HOOK, array( __CLASS__, 'run' ) );
		add_action( 'plugins_loaded', array( DataMachineSync::class, 'register_task' ) );
		add_action( 'init', array( __CLASS__, 'reconcile_ownership' ) );
		add_action( 'admin_init', array( __CLASS__, 'schedule' ) );
		register_deactivation_hook( DOCSYNC_PATH . 'docsync.php', array( __CLASS__, 'unschedule' ) );
	}

	public static function reconcile_ownership(): void {
		if ( wp_next_scheduled( self::CRON_HOOK ) && DataMachineSync::is_available() ) {
			self::unschedule();
		}
	}

	/**
	 * Schedule the cron event if not already scheduled.
	 */
	public static function schedule(): void {
		if ( DataMachineSync::is_available() || wp_next_scheduled( self::CRON_HOOK ) ) {
			return;
		}

		$interval = get_option( self::OPTION_INTERVAL, 'twicedaily' );
		wp_schedule_event( time(), $interval, self::CRON_HOOK );
	}

	/**
	 * Unschedule the cron event.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Reschedule with new interval.
	 *
	 * @param string $interval New interval (hourly, twicedaily, daily).
	 */
	public static function reschedule( string $interval ): void {
		self::unschedule();
		if ( ! DataMachineSync::is_available() ) {
			wp_schedule_event( time(), $interval, self::CRON_HOOK );
		}
	}

	/**
	 * Run the sync for all projects with GitHub URLs.
	 *
	 * @return array Results for each synced project.
	 */
	public static function run(): array {
		if ( DataMachineSync::is_available() ) {
			self::unschedule();
			return array(
				'success' => true,
				'error'   => null,
				'results' => array(),
			);
		}

		$pat = get_option( self::OPTION_PAT );
		if ( empty( $pat ) ) {
			return array(
				'success' => false,
				'error'   => 'GitHub PAT not configured',
				'results' => array(),
			);
		}

		$terms = self::get_syncable_terms();
		if ( empty( $terms ) ) {
			return array(
				'success' => true,
				'error'   => null,
				'results' => array(),
			);
		}

		$github    = new GitHubClient( $pat );
		$repo_sync = new RepoSync( $github );
		$notifier  = new SyncNotifier();

		$results = array();

		foreach ( $terms as $term ) {
			$result                    = $repo_sync->sync( $term->term_id );
			$results[ $term->term_id ] = $result;

			if ( $result['success'] ) {
				$notifier->send( $term->term_id, $result );
			}
		}

		return array(
			'success' => true,
			'error'   => null,
			'results' => $results,
		);
	}

	/**
	 * Sync a single term by ID.
	 *
	 * @param int $term_id Term ID.
	 * @return array Sync result.
	 */
	public static function sync_term( int $term_id, bool $notify = true ): array {
		if ( DataMachineSync::is_available() ) {
			return DataMachineSync::run( $term_id );
		}

		$pat = get_option( self::OPTION_PAT );
		if ( empty( $pat ) ) {
			return array(
				'success' => false,
				'error'   => 'GitHub PAT not configured',
			);
		}

		$github    = new GitHubClient( $pat );
		$repo_sync = new RepoSync( $github );
		$notifier  = new SyncNotifier();

		$result = $repo_sync->sync( $term_id );

		if ( $notify && $result['success'] ) {
			$notifier->send( $term_id, $result );
		}

		return $result;
	}

	/**
	 * Get all project terms that have a GitHub URL configured.
	 * Only returns depth-0 terms (top-level projects).
	 *
	 * @return array Array of WP_Term objects.
	 */
	public static function get_syncable_terms(): array {
		$all_terms = get_terms( array(
			'taxonomy'   => Project::TAXONOMY,
			'hide_empty' => false,
		) );

		if ( is_wp_error( $all_terms ) ) {
			return array();
		}

		$syncable = array();

		foreach ( $all_terms as $term ) {
			if ( 0 !== (int) $term->parent ) {
				continue;
			}

			$github_url = get_term_meta( $term->term_id, 'project_github_url', true );
			if ( empty( $github_url ) ) {
				continue;
			}

			$syncable[] = $term;
		}

		return $syncable;
	}

	/**
	 * Get next scheduled sync time.
	 *
	 * @return int|false Timestamp or false if not scheduled.
	 */
	public static function get_next_scheduled(): int|false {
		return wp_next_scheduled( self::CRON_HOOK );
	}

	/**
	 * Get current sync interval.
	 *
	 * @return string Interval name.
	 */
	public static function get_interval(): string {
		return get_option( self::OPTION_INTERVAL, 'twicedaily' );
	}
}
