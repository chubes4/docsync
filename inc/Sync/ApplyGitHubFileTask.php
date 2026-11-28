<?php
/** Apply GitHub fetch packets to a DocSync project. */

namespace DocSync\Sync;

use DataMachine\Core\JobStatus;
use DataMachine\Engine\AI\System\Tasks\SystemTask;
use DocSync\Core\Project;

class ApplyGitHubFileTask extends SystemTask {

	public const TYPE = 'docsync_apply_github_file';

	public static function registerTask( array $tasks ): array {
		$tasks[ self::TYPE ] = self::class;
		return $tasks;
	}

	public function getTaskType(): string {
		return self::TYPE;
	}

	public function needsPipelineContext(): bool {
		return true;
	}

	public function requiresAgentContext(): bool {
		return false;
	}

	public function executeTask( int $jobId, array $params ): void {
		$term_id = (int) ( $params['project_term_id'] ?? 0 );
		$term    = $term_id > 0 ? get_term( $term_id, Project::TAXONOMY ) : null;
		if ( ! $term || is_wp_error( $term ) || 0 !== (int) $term->parent ) {
			$this->fail_apply( $jobId, 'A top-level DocSync project_term_id is required.' );
			return;
		}

		$packets = $params['data_packets'] ?? array();
		if ( array() === $packets ) {
			RepoSync::update_sync_status( $term_id, 'success' );
			$this->completeJob( $jobId, array( 'files_synced' => 0 ) );
			return;
		}

		RepoSync::update_sync_status( $term_id, 'syncing' );
		$file_sha     = '';
		$removal_sha  = '';
		$files_synced = 0;
		$changes      = array( 'added' => array(), 'updated' => array(), 'removed' => array() );

		try {
			if ( ! is_array( $packets ) ) {
				throw new \RuntimeException( 'GitHub data_packets must be an array.' );
			}
			foreach ( $packets as $packet ) {
				$metadata = $packet['metadata'] ?? array();
				$path     = $metadata['github_relative_file_path'] ?? '';
				$change   = $metadata['github_change'] ?? '';
				$sha      = $metadata['github_commit_sha'] ?? '';
				if ( ! is_string( $path ) || '' === $path || ! is_string( $sha ) || '' === $sha ) {
					throw new \RuntimeException( 'GitHub packet is missing its relative file path or commit SHA.' );
				}

				if ( 'removed' === $change ) {
					if ( ! RepoSync::delete_by_source_file( $term_id, $path, true ) ) {
						throw new \RuntimeException( "Failed to delete documentation: {$path}" );
					}
					$removal_sha = $sha;
					$changes['removed'][] = $path;
					continue;
				}

				$content = $packet['data']['body'] ?? $packet['data']['content'] ?? null;
				if ( ! in_array( $change, array( 'added', 'modified' ), true ) || ! is_string( $content ) ) {
					throw new \RuntimeException( "Invalid GitHub change or content for: {$path}" );
				}

				$result = RepoSync::apply_file( $term_id, $path, $content );
				if ( ! $result['success'] ) {
					throw new \RuntimeException( $result['error'] ?? "Failed to sync: {$path}" );
				}
				$bucket = 'created' === $result['action'] ? 'added' : 'updated';
				$changes[ $bucket ][] = $path;
				$file_sha = $sha;
				++$files_synced;
			}
		} catch ( \Throwable $error ) {
			RepoSync::update_sync_status( $term_id, 'failed', $error->getMessage() );
			$this->fail_apply( $jobId, $error->getMessage() );
			return;
		}

		$old_sha = get_term_meta( $term_id, 'project_last_sync_sha', true );
		// Pending removals can belong to an older commit than the fetched files.
		$new_sha = '' !== $file_sha ? $file_sha : $removal_sha;
		update_term_meta( $term_id, 'project_last_sync_time', time() );
		update_term_meta( $term_id, 'project_last_sync_sha', $new_sha );
		update_term_meta( $term_id, 'project_files_synced', $files_synced );
		RepoSync::update_sync_status( $term_id, 'success' );
		( new SyncNotifier() )->queue( $term_id, $changes + array(
			'success' => true,
			'old_sha' => $old_sha,
			'new_sha' => $new_sha,
		) );
		$this->completeJob( $jobId, array(
			'files_synced' => $files_synced,
			'removed'      => count( $changes['removed'] ),
		) );
	}

	private function fail_apply( int $job_id, string $message ): void {
		// SystemTaskStep propagates a child job_status override to its parent.
		if ( function_exists( 'datamachine_merge_engine_data' ) ) {
			datamachine_merge_engine_data( $job_id, array( 'job_status' => JobStatus::failed( self::TYPE )->toString() ) );
		}
		$this->failJob( $job_id, $message );
	}
}
