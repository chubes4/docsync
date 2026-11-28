<?php
/**
 * WP-CLI command for documentation synchronization.
 * Supports single term sync and batch sync via --all flag.
 */

namespace DocSync\WPCLI\Commands;

use DocSync\Abilities\SyncAbilities;
use DocSync\Sync\CronSync;
use WP_CLI;
use WP_CLI\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DocsSyncCommand {

	/**
	 * Sync documentation from GitHub.
	 *
	 * ## OPTIONS
	 *
	 * [<term_id>]
	 * : Project term ID to sync (required unless --all is used)
	 *
	 * [--all]
	 * : Sync all projects with GitHub URLs configured
	 *
	 * [--force]
	 * : Legacy flag; does not reset Data Machine's fetch history.
	 *
	 * [--format=<format>]
	 * : Output format (table, json, yaml)
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # Sync single project
	 *     wp docsync docs sync 42
	 *
	 *     # Sync all projects
	 *     wp docsync docs sync --all
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public static function run( array $args, array $assoc_args ): void {
		$sync_all = Utils\get_flag_value( $assoc_args, 'all', false );
		$format   = sanitize_key( $assoc_args['format'] ?? 'table' );

		if ( ! in_array( $format, array( 'table', 'json', 'yaml' ), true ) ) {
			WP_CLI::error( '--format must be one of: table, json, yaml' );
		}

		if ( $sync_all ) {
			self::sync_all( $format );
			return;
		}

		$term_id = absint( $args[0] ?? 0 );
		if ( empty( $term_id ) ) {
			WP_CLI::error( 'Project term ID required (e.g. wp docsync docs sync 123) or use --all' );
		}

		self::sync_single( $term_id, $format );
	}

	private static function sync_single( int $term_id, string $format ): void {
		$result = CronSync::sync_term( $term_id );

		if ( empty( $result['success'] ) ) {
			WP_CLI::error( $result['error'] ?? 'Sync failed' );
		}

		if ( ! empty( $result['queued'] ) ) {
			WP_CLI::success( 'Data Machine sync queued.' );
			Utils\format_items( $format, array( $result ), array( 'term_id', 'flow_id', 'job_id' ) );
			return;
		}

		$rows = array(
			array(
				'term_id'   => (string) $term_id,
				'added'     => (string) count( $result['added'] ?? array() ),
				'updated'   => (string) count( $result['updated'] ?? array() ),
				'removed'   => (string) count( $result['removed'] ?? array() ),
				'unchanged' => (string) count( $result['unchanged'] ?? array() ),
				'error'     => (string) ( $result['error'] ?? '' ),
			),
		);

		WP_CLI::success( 'Docs sync complete.' );
		Utils\format_items( $format, $rows, array_keys( $rows[0] ) );
	}

	private static function sync_all( string $format ): void {
		WP_CLI::log( 'Syncing all projects with GitHub URLs...' );

		$result = SyncAbilities::sync_callback( array() );

		if ( empty( $result['success'] ) ) {
			WP_CLI::error( $result['error'] ?? 'Sync failed' );
		}

		$rows = array();
		foreach ( $result['results'] as $term_id => $term_result ) {
			$term   = get_term( $term_id );
			$status = ! empty( $term_result['queued'] ) ? 'QUEUED' : ( $term_result['success'] ? 'OK' : 'FAIL' );
			$error  = $term_result['error'] ?? '';

			// Show inline warning for failed projects
			if ( ! $term_result['success'] && ! empty( $error ) ) {
				$project_name = $term instanceof \WP_Term ? $term->name : "term {$term_id}";
				WP_CLI::warning( "{$project_name}: {$error}" );
			}

			$rows[] = array(
				'term_id'   => (string) $term_id,
				'project'   => $term instanceof \WP_Term ? $term->name : '',
				'added'     => (string) count( $term_result['added'] ?? array() ),
				'updated'   => (string) count( $term_result['updated'] ?? array() ),
				'removed'   => (string) count( $term_result['removed'] ?? array() ),
				'unchanged' => (string) count( $term_result['unchanged'] ?? array() ),
				'status'    => $status,
			);
		}

		if ( ! empty( $result['errors'] ) ) {
			foreach ( $result['errors'] as $error ) {
				WP_CLI::warning( $error );
			}
		}

		WP_CLI::success( sprintf(
			'Queued %d Data Machine flows; synced %d repos directly: %d added, %d updated, %d removed',
			$result['repos_queued'],
			$result['repos_synced'],
			$result['total_added'],
			$result['total_updated'],
			$result['total_removed']
		) );

		if ( ! empty( $rows ) ) {
			Utils\format_items( $format, $rows, array_keys( $rows[0] ) );
		}
	}
}
