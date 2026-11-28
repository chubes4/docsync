<?php
/** Provision and run DocSync workflows using Data Machine's abilities. */

namespace DocSync\Sync;

use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Pipelines\Pipelines;
use DataMachine\Engine\Scheduling\FlowRoutines;
use DocSync\Core\Project;
use WP_Error;

class DataMachineSync {

	public const FLOW_META        = 'project_dm_flow_id';
	private const PIPELINE_OPTION = 'docsync_dm_pipeline_id';

	public static function register_task(): void {
		add_filter( 'datamachine_tasks', array( ApplyGitHubFileTask::class, 'registerTask' ) );
	}

	/** Get top-level projects with a configured GitHub URL. */
	public static function get_syncable_terms(): array {
		$terms = get_terms( array(
			'taxonomy'   => Project::TAXONOMY,
			'hide_empty' => false,
			'parent'     => 0,
		) );

		if ( is_wp_error( $terms ) ) {
			return array();
		}

		return array_values( array_filter( $terms, static fn( $term ) => ! empty( get_term_meta( $term->term_id, 'project_github_url', true ) ) ) );
	}

	/** Parse an HTTPS or SSH GitHub repository URL into its owner and name. */
	public static function parse_repo_url( string $url ): ?array {
		$pattern = '#^(?:(?:https?://|ssh://(?:git@)?)github\.com/|git@github\.com:)([a-z0-9-]+)/([a-z0-9_.-]+?)(?:\.git)?(?:/|$)#i';
		if ( ! preg_match( $pattern, trim( $url ), $matches ) ) {
			return null;
		}

		return array( 'owner' => $matches[1], 'repo' => $matches[2] );
	}

	public static function fetch_config( int $term_id ): array|WP_Error {
		$url  = (string) get_term_meta( $term_id, 'project_github_url', true );
		$repo = self::parse_repo_url( $url );
		if ( ! $repo ) {
			return new WP_Error( 'docsync_invalid_repo', 'Invalid GitHub repository URL.' );
		}

		$path = (string) get_term_meta( $term_id, 'project_docs_path', true );
		return array(
			'repo'         => $repo['owner'] . '/' . $repo['repo'],
			'branch'       => '',
			'file_path'    => '.' === $path ? '' : ( '' !== $path ? $path : 'docs' ),
			'file_pattern' => '*.md',
		);
	}

	public static function ensure( array $input ): array|WP_Error {
		$slug     = $input['project'] ?? '';
		$dry_run  = ! empty( $input['dry_run'] );
		$terms    = self::get_syncable_terms();
		$projects = array();
		$errors   = array();

		foreach ( $terms as $term ) {
			if ( '' !== $slug && $term->slug !== $slug ) {
				continue;
			}
			$config = self::fetch_config( $term->term_id );
			if ( is_wp_error( $config ) ) {
				$errors[] = $term->slug . ': ' . $config->get_error_message();
				continue;
			}
			$projects[] = array(
				'project'   => $term->slug,
				'term_id'   => (int) $term->term_id,
				'flow_name' => $term->name,
				'flow_id'   => (int) get_term_meta( $term->term_id, self::FLOW_META, true ),
				'fetch'     => $config,
			);
		}

		if ( '' !== $slug && ! $projects && ! $errors ) {
			return new WP_Error( 'docsync_project_not_found', 'No top-level project with that slug and a GitHub URL was found.' );
		}

		$pipeline_id = (int) get_option( self::PIPELINE_OPTION );
		$pipeline    = $pipeline_id ? ( new Pipelines() )->get_pipeline( $pipeline_id ) : null;
		$pipeline_id = $pipeline ? $pipeline_id : 0;
		$flows       = new Flows();

		if ( $projects && ! $dry_run && ! $pipeline_id ) {
			$created = self::execute( 'create-pipeline', array(
				'pipeline_name' => 'DocSync',
				'steps'         => array( array( 'step_type' => 'fetch' ), array( 'step_type' => 'system_task' ) ),
			) );
			if ( is_wp_error( $created ) ) {
				return $created;
			}
			$pipeline_id = (int) $created['pipeline_id'];
			update_option( self::PIPELINE_OPTION, $pipeline_id, false );
		}

		foreach ( $projects as &$project ) {
			$flow              = $project['flow_id'] ? $flows->get_flow( $project['flow_id'] ) : null;
			$project['action'] = $flow ? 'update' : 'create';
			if ( $flow && (int) $flow['pipeline_id'] !== $pipeline_id ) {
				$errors[]          = $project['project'] . ': Stored flow belongs to a different pipeline.';
				$project['action'] = 'failed';
				continue;
			}
			if ( $dry_run ) {
				continue;
			}

			$result = self::ensure_project_flow( $pipeline_id, $project, $flow );
			if ( is_wp_error( $result ) ) {
				$errors[]          = $project['project'] . ': ' . $result->get_error_message();
				$project['action'] = 'failed';
				continue;
			}
			$project['flow_id'] = $result;
		}
		unset( $project );

		return array(
			'success'     => ! $errors,
			'dry_run'     => $dry_run,
			'pipeline_id' => $pipeline_id,
			'projects'    => $projects,
			'errors'      => $errors,
		);
	}

	private static function ensure_project_flow( int $pipeline_id, array $project, ?array $flow ): int|WP_Error {
		$term_id  = $project['term_id'];
		$settings = array(
			'fetch'       => array(
				'handler_slug'   => 'github',
				'handler_config' => $project['fetch'],
			),
			'system_task' => array(
				'handler_config' => array(
					'task_type' => ApplyGitHubFileTask::TYPE,
					'params'    => array( 'project_term_id' => $term_id ),
				),
			),
		);

		if ( ! $flow ) {
			// create-flow takes handler_config for both kinds of step and writes
			// the handler-free system task settings to flow_step_settings.
			$result = self::execute( 'create-flow', array(
				'pipeline_id'       => $pipeline_id,
				'flow_name'         => $project['flow_name'],
				'scheduling_config' => array( 'interval' => 'daily' ),
				'step_configs'      => $settings,
			) );
			if ( is_wp_error( $result ) ) {
				return $result;
			}

			$flow_id = (int) $result['flow_id'];
			update_term_meta( $term_id, self::FLOW_META, $flow_id );
			return $flow_id;
		}

		$step_ids = array_column( $flow['flow_config'], 'flow_step_id', 'step_type' );
		if ( empty( $step_ids['fetch'] ) || empty( $step_ids['system_task'] ) ) {
			return new WP_Error( 'docsync_dm_missing_steps', 'The flow is missing the DocSync fetch or system task step.' );
		}
		foreach ( $settings as $type => $config ) {
			$result = self::execute( 'update-flow-step', array( 'flow_step_id' => $step_ids[ $type ] ) + $config );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		return (int) $flow['flow_id'];
	}

	public static function run( int $term_id, bool $webhook = false ): array {
		$term    = get_term( $term_id, Project::TAXONOMY );
		$flow_id = (int) get_term_meta( $term_id, self::FLOW_META, true );
		if ( ! $term || is_wp_error( $term ) || 0 !== (int) $term->parent || ! $flow_id ) {
			return array(
				'success' => false,
				'error'   => 'No Data Machine flow provisioned for this project. Run wp docsync project flows ensure first.',
			);
		}

		$flow  = ( new Flows() )->get_flow( $flow_id );
		$valid = false;
		if ( $flow && (int) get_option( self::PIPELINE_OPTION ) === (int) $flow['pipeline_id'] ) {
			foreach ( $flow['flow_config'] as $step ) {
				$settings = $step['flow_step_settings'] ?? array();
				if ( ( $settings['task_type'] ?? '' ) === ApplyGitHubFileTask::TYPE && (int) ( $settings['params']['project_term_id'] ?? 0 ) === $term_id ) {
					$valid = true;
					break;
				}
			}
		}
		if ( ! $valid ) {
			return array(
				'success' => false,
				'error'   => 'Invalid DocSync flow mapping. Run wp docsync project flows ensure.',
			);
		}

		if ( $webhook ) {
			// The authenticated DocSync webhook has no WordPress user. Use Data
			// Machine's one-off scheduler hook rather than granting it ability permissions.
			$action_id = function_exists( 'as_enqueue_async_action' )
				? as_enqueue_async_action( FlowRoutines::ONE_TIME_HOOK, array( $flow_id ), FlowRoutines::LEGACY_GROUP )
				: 0;
			return $action_id
				? array(
					'success' => true,
					'term_id' => $term_id,
					'flow_id' => $flow_id,
					'queued'  => true,
				)
				: array(
					'success' => false,
					'error'   => 'Could not enqueue the Data Machine flow.',
				);
		}

		$result = self::execute( 'run-flow', array( 'flow_id' => $flow_id ) );
		if ( is_wp_error( $result ) ) {
			return array(
				'success' => false,
				'error'   => $result->get_error_message(),
			);
		}
		if ( empty( $result['job_id'] ) ) {
			return array(
				'success' => false,
				'error'   => $result['reason'] ?? 'Data Machine did not start a job.',
			);
		}
		return array(
			'success' => true,
			'term_id' => $term_id,
			'flow_id' => $flow_id,
			'job_id'  => (int) $result['job_id'],
			'queued'  => true,
		);
	}

	private static function execute( string $name, array $input ): array|WP_Error {
		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'datamachine/' . $name ) : null;
		if ( ! $ability ) {
			return new WP_Error( 'docsync_dm_missing_ability', "Missing Data Machine ability: {$name}." );
		}
		$result = $ability->execute( $input );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( empty( $result['success'] ) ) {
			return new WP_Error( 'docsync_dm_ability_failed', $result['error'] ?? "Data Machine {$name} failed." );
		}
		return $result;
	}
}
