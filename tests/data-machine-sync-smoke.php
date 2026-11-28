<?php
/** Standalone smoke test. Run with php tests/data-machine-sync-smoke.php. */

namespace DataMachine\Engine\AI\System\Tasks {
	abstract class SystemTask {
		public array $result = [];
		protected function completeJob( int $jobId, array $data ): void {
			$this->result = [ 'success' => true ] + $data;
		}
		protected function failJob( int $jobId, string $message ): void {
			$this->result = [ 'success' => false, 'error' => $message ];
		}
	}
}

namespace DataMachine\Abilities {
	class HandlerAbilities {
		public static bool $github = false;
		public function getHandler( string $slug, string $type ): ?array {
			return self::$github && $slug === 'github' && $type === 'fetch' ? [ 'slug' => $slug ] : null;
		}
	}
}

namespace DataMachine\Core\Database\Flows {
	class Flows {
		public function get_flow( int $id ): ?array {
			return $GLOBALS['flows'][ $id ] ?? null;
		}
	}
}

namespace DataMachine\Core\Database\Pipelines {
	class Pipelines {
		public function get_pipeline( int $id ): ?array {
			return $GLOBALS['pipelines'][ $id ] ?? null;
		}
	}
}

namespace {
	use DataMachine\Abilities\HandlerAbilities;
	use DocSync\Sync\ApplyGitHubFileTask;
	use DocSync\Sync\CronSync;
	use DocSync\Sync\DataMachineSync;

	define( 'ABSPATH', __DIR__ );
	require dirname( __DIR__ ) . '/vendor/autoload.php';

	class WP_Error {
		public function __construct( public string $code, public string $message ) {}
		public function get_error_message(): string {
			return $this->message;
		}
	}

	function check( bool $condition, string $message ): void {
		if ( ! $condition ) {
			throw new RuntimeException( $message );
		}
	}

	function add_filter( $hook, $callback ): void { $GLOBALS['filters'][ $hook ] = $callback; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function get_term( $id, $taxonomy ) { return $GLOBALS['terms'][ $id ] ?? null; }
	function get_term_meta( $id, $key, $single ) { return $GLOBALS['term_meta'][ $id ][ $key ] ?? ''; }
	function update_term_meta( $id, $key, $value ): void { $GLOBALS['term_meta'][ $id ][ $key ] = $value; }
	function delete_term_meta( $id, $key ): void { unset( $GLOBALS['term_meta'][ $id ][ $key ] ); }
	function get_option( $name, $default = false ) { return $GLOBALS['options'][ $name ] ?? $default; }
	function update_option( $name, $value, $autoload ): void { $GLOBALS['options'][ $name ] = $value; }
	function wp_next_scheduled( $hook ) { return $GLOBALS['cron'][ $hook ] ?? false; }
	function wp_schedule_event( $time, $interval, $hook ): void { $GLOBALS['cron'][ $hook ] = $time; }
	function wp_clear_scheduled_hook( $hook ): void { unset( $GLOBALS['cron'][ $hook ] ); }
	function wp_strip_all_tags( $html ): string { return strip_tags( $html ); }
	function wp_trim_words( $text, $count, $suffix ): string { return trim( $text ); }
	function sanitize_title( $text ): string { return str_replace( ' ', '-', strtolower( $text ) ); }
	function get_terms( $args ): array {
		return array_values( array_filter( $GLOBALS['terms'], fn( $term ) => ! isset( $args['parent'] ) || $args['parent'] === $term->parent ) );
	}
	function wp_insert_term( $name, $taxonomy, $args ): array {
		$id = count( $GLOBALS['terms'] ) + 1;
		$GLOBALS['terms'][ $id ] = (object) [ 'term_id' => $id, 'name' => $name, 'parent' => $args['parent'], 'slug' => $args['slug'] ];
		return [ 'term_id' => $id ];
	}
	function wp_insert_post( $post, $error ): int {
		$id = count( $GLOBALS['posts'] ) + 1;
		$GLOBALS['posts'][ $id ] = (object) ( $post + [ 'ID' => $id, 'post_name' => sanitize_title( $post['post_title'] ) ] );
		return $id;
	}
	function wp_update_post( $post, $error ): int {
		$id = $post['ID'];
		$GLOBALS['posts'][ $id ] = (object) ( $post + (array) $GLOBALS['posts'][ $id ] );
		return $id;
	}
	function wp_set_object_terms( $id, $term_id, $taxonomy ): void { $GLOBALS['post_terms'][ $id ] = $term_id; }
	function get_post_meta( $id, $key, $single ) { return $GLOBALS['post_meta'][ $id ][ $key ] ?? ''; }
	function update_post_meta( $id, $key, $value ): void { $GLOBALS['post_meta'][ $id ][ $key ] = $value; }
	function wp_delete_post( $id, $force ) {
		$post = $GLOBALS['posts'][ $id ] ?? null;
		unset( $GLOBALS['posts'][ $id ] );
		return $post;
	}
	function get_posts( $query ): array {
		return array_values( array_filter( $GLOBALS['posts'], function ( $post ) use ( $query ) {
			$term_id = $GLOBALS['post_terms'][ $post->ID ];
			while ( $term_id && $term_id !== $query['tax_query'][0]['terms'] ) {
				$term_id = $GLOBALS['terms'][ $term_id ]->parent;
			}
			return $term_id && get_post_meta( $post->ID, '_sync_source_file', true ) === $query['meta_query'][0]['value'];
		} ) );
	}

	function wp_get_ability( string $name ): object {
		return new class( $name ) {
			public function __construct( private string $name ) {}
			public function execute( array $input ): array {
				$GLOBALS['calls'][] = [ $this->name, $input ];
				switch ( $this->name ) {
					case 'datamachine/create-pipeline':
						$GLOBALS['pipelines'][10] = $input;
						return [ 'success' => true, 'pipeline_id' => 10 ];
					case 'datamachine/create-flow':
						$GLOBALS['flows'][20] = $input + [ 'flow_id' => 20, 'flow_config' => [
							[ 'flow_step_id' => 'fetch-20', 'step_type' => 'fetch' ],
							[ 'flow_step_id' => 'task-20', 'step_type' => 'system_task', 'flow_step_settings' => $input['step_configs']['system_task']['handler_config'] ],
						] ];
						return [ 'success' => true, 'flow_id' => 20 ];
					case 'datamachine/update-flow-step':
						return [ 'success' => true ];
					case 'datamachine/run-flow':
						check( $input === [ 'flow_id' => 20 ], 'Wrong flow triggered.' );
						return [ 'success' => true, 'job_id' => 30 ];
					default:
						throw new RuntimeException( 'Unexpected ability: ' . $this->name );
				}
			}
		};
	}

	function apply_packet( string $change, string $sha, string $body, int $term = 1 ): array {
		$task = new ApplyGitHubFileTask();
		$task->executeTask( 100, [
			'project_term_id' => $term,
			'data_packets' => [ [
				'data' => [ 'body' => $body ],
				'metadata' => [ 'github_change' => $change, 'github_commit_sha' => $sha, 'github_relative_file_path' => 'quick-start/install.md' ],
			] ],
		] );
		return $task->result;
	}

	$GLOBALS['terms'] = [
		1 => (object) [ 'term_id' => 1, 'parent' => 0, 'slug' => 'example', 'name' => 'Example' ],
		2 => (object) [ 'term_id' => 2, 'parent' => 0, 'slug' => 'other', 'name' => 'Other' ],
	];
	$GLOBALS['posts'] = [];
	$GLOBALS['calls'] = [];
	update_term_meta( 1, 'project_github_url', 'https://github.com/org/example.git' );
	check( DataMachineSync::fetch_config( 1 ) === [ 'repo' => 'org/example', 'branch' => '', 'file_path' => 'docs', 'file_pattern' => '*.md' ], 'Incorrect default fetch config.' );

	CronSync::schedule();
	check( wp_next_scheduled( CronSync::CRON_HOOK ) !== false, 'The legacy runner should be scheduled without the handler.' );
	check( CronSync::run()['error'] === 'GitHub PAT not configured', 'Legacy cron should still run.' );
	DataMachineSync::register_task();
	$tasks = ( $GLOBALS['filters']['datamachine_tasks'] )( [] );
	$task = new $tasks['docsync_apply_github_file']();
	check( $task->needsPipelineContext() && ! $task->requiresAgentContext(), 'Task should use fetch packets without an agent.' );

	HandlerAbilities::$github = true;
	CronSync::reconcile_ownership();
	CronSync::schedule();
	CronSync::reschedule( 'daily' );
	check( wp_next_scheduled( CronSync::CRON_HOOK ) === false, 'Data Machine should disable legacy cron.' );
	wp_schedule_event( time(), 'daily', CronSync::CRON_HOOK );
	check( CronSync::run()['success'] && wp_next_scheduled( CronSync::CRON_HOOK ) === false, 'A stale legacy event should exit and unschedule itself.' );
	check( ! CronSync::sync_term( 1 )['success'], 'An unprovisioned project must not fall back to a second owner.' );

	$plan = DataMachineSync::ensure( [ 'project' => 'example', 'dry_run' => true ] );
	check( $plan['projects'][0]['action'] === 'create' && $GLOBALS['calls'] === [], 'Dry run made changes.' );
	$provisioned = DataMachineSync::ensure( [] );
	check( $provisioned['success'] && get_term_meta( 1, 'project_dm_flow_id', true ) === 20, 'Flow was not provisioned.' );
	check( $GLOBALS['pipelines'][10]['steps'] === [ [ 'step_type' => 'fetch' ], [ 'step_type' => 'system_task' ] ], 'Wrong pipeline steps.' );
	check( $GLOBALS['flows'][20]['scheduling_config']['interval'] === 'daily', 'Flow should run daily.' );
	update_term_meta( 1, 'project_docs_path', '.' );
	update_term_meta( 1, 'project_github_url', 'https://github.com/org/moved' );
	check( DataMachineSync::ensure( [] )['success'], 'Re-ensuring the flow failed.' );
	check( count( $GLOBALS['calls'] ) === 4 && $GLOBALS['calls'][2][0] === 'datamachine/update-flow-step', 'Re-ensuring should update both steps, not recreate the flow.' );
	check( $GLOBALS['calls'][2][1]['handler_config']['file_path'] === '' && $GLOBALS['calls'][2][1]['handler_config']['repo'] === 'org/moved', 'New URL and root path were not applied.' );
	check( CronSync::sync_term( 1 )['job_id'] === 30, 'Manual sync should start the provisioned flow.' );

	check( apply_packet( 'added', 'sha1', "# First title\n\nFirst body" )['success'], 'Add failed.' );
	check( $GLOBALS['posts'][1]->post_title === 'First title' && trim( $GLOBALS['posts'][1]->post_content ) === '<p>First body</p>', 'Title extraction or body conversion failed.' );
	check( $GLOBALS['terms'][ $GLOBALS['post_terms'][1] ]->name === 'Quick Start', 'Subpath was not resolved.' );
	check( get_post_meta( 1, '_sync_source_file', true ) === 'quick-start/install.md', 'Incorrect source file identity.' );
	check( apply_packet( 'added', 'other', "# Other project\n\nOther body", 2 )['success'], 'Second project add failed.' );
	check( apply_packet( 'modified', 'sha2', "# New title\n\nNew body" )['success'], 'Modify failed.' );
	check( count( $GLOBALS['posts'] ) === 2 && $GLOBALS['posts'][1]->post_title === 'New title' && $GLOBALS['posts'][1]->post_name === 'first-title', 'Modified file changed the post ID or slug.' );
	check( ! apply_packet( 'modified', 'bad-sha', 'Missing H1' )['success'], 'Invalid markdown should fail the job.' );
	check( get_term_meta( 1, 'project_sync_status', true ) === 'failed' && get_term_meta( 1, 'project_last_sync_sha', true ) === 'sha2', 'A failed apply advanced the sync SHA.' );
	check( apply_packet( 'removed', 'sha3', '' )['success'] && ! isset( $GLOBALS['posts'][1] ) && isset( $GLOBALS['posts'][2] ), 'Removal did not respect the project boundary.' );
	check( get_term_meta( 1, 'project_sync_status', true ) === 'success' && get_term_meta( 1, 'project_last_sync_sha', true ) === 'sha3' && get_term_meta( 1, 'project_last_sync_time', true ) > 0, 'Missing success metadata.' );

	echo "Data Machine sync smoke test passed.\n";
}
