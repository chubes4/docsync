<?php
/** WP-CLI command for queuing DocSync project flows. */

namespace DocSync\WPCLI\Commands;

use DocSync\Abilities\SyncAbilities;
use WP_CLI;
use WP_CLI\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DocsSyncCommand {

	/**
	 * Queue Data Machine flows to sync documentation from GitHub.
	 *
	 * ## OPTIONS
	 *
	 * [<term_id>]
	 * : Project term ID to sync (required unless --all is used)
	 *
	 * [--all]
	 * : Sync all top-level projects with GitHub URLs configured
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
	 *     wp docsync docs sync 42 --user=admin
	 *     wp docsync docs sync --all --user=admin
	 */
	public static function run( array $args, array $assoc_args ): void {
		$format = sanitize_key( $assoc_args['format'] ?? 'table' );
		if ( ! in_array( $format, array( 'table', 'json', 'yaml' ), true ) ) {
			WP_CLI::error( '--format must be one of: table, json, yaml' );
		}

		$input = array();
		if ( ! Utils\get_flag_value( $assoc_args, 'all', false ) ) {
			$input['term_id'] = absint( $args[0] ?? 0 );
			if ( ! $input['term_id'] ) {
				WP_CLI::error( 'Project term ID required (e.g. wp docsync docs sync 123) or use --all' );
			}
		}

		$result = SyncAbilities::sync_callback( $input );
		$queued = array_filter( $result['results'], static fn( $project ) => $project['success'] );
		Utils\format_items( $format, array_values( $queued ), array( 'term_id', 'flow_id', 'job_id' ) );

		foreach ( $result['errors'] as $error ) {
			WP_CLI::warning( $error );
		}
		if ( ! $result['success'] ) {
			WP_CLI::error( sprintf( 'Queued %d Data Machine flows; some projects could not be queued.', $result['repos_queued'] ) );
		}
		if ( 'table' === $format ) {
			WP_CLI::success( sprintf( 'Queued %d Data Machine flows.', $result['repos_queued'] ) );
		}
	}
}
