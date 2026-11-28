<?php
/** Provision daily GitHub sync flows. */

namespace DocSync\WPCLI\Commands;

use DocSync\Sync\DataMachineSync;
use WP_CLI;
use WP_CLI\Utils;

class ProjectFlowsEnsureCommand {

	/**
	 * Ensure daily Data Machine flows for DocSync projects.
	 *
	 * ## OPTIONS
	 *
	 * [--project=<slug>]
	 * : Only provision the given top-level project.
	 *
	 * [--dry-run]
	 * : Show the planned flow configuration without saving changes.
	 */
	public static function run( array $args, array $assoc_args ): void {
		$result = DataMachineSync::ensure( array(
			'project' => $assoc_args['project'] ?? '',
			'dry_run' => Utils\get_flag_value( $assoc_args, 'dry-run', false ),
		) );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}

		foreach ( $result['projects'] as $project ) {
			WP_CLI::log( sprintf(
				'%s: %s flow %s (%s, path: %s)',
				$project['project'],
				$project['action'],
				$project['flow_id'] ? $project['flow_id'] : '(new)',
				$project['fetch']['repo'],
				'' !== $project['fetch']['file_path'] ? $project['fetch']['file_path'] : '(repo root)'
			) );
		}
		foreach ( $result['errors'] as $error ) {
			WP_CLI::warning( $error );
		}
		if ( ! $result['success'] ) {
			WP_CLI::error( 'Could not ensure all requested flows.' );
		}
		WP_CLI::success( $result['dry_run'] ? 'Dry run complete; no changes saved.' : 'DocSync flows ensured.' );
	}
}
