<?php
/**
 * Repository Sync Orchestrator
 *
 * Handles the complete sync process for a single GitHub repository,
 * including fetching files, processing content, and updating WordPress.
 */

namespace DocSync\Sync;

use DocSync\Core\Project;

class RepoSync {

	private GitHubClient $github;

	public function __construct( GitHubClient $github ) {
		$this->github = $github;
	}

	/**
	 * Sync documentation for a project term.
	 *
	 * @param int $term_id The project term ID (project level, depth 1).
	 * @return array Sync results with counts and details.
	 */
	public function sync( int $term_id ): array {
		$result = array(
			'success'       => false,
			'term_id'       => $term_id,
			'added'         => array(),
			'updated'       => array(),
			'removed'       => array(),
			'renamed'       => array(),
			'unchanged'     => array(),
			'terms_created' => array(),
			'error'         => null,
			'old_sha'       => null,
			'new_sha'       => null,
		);

		self::update_sync_status( $term_id, 'syncing' );

		$github_url = get_term_meta( $term_id, 'project_github_url', true );
		if ( empty( $github_url ) ) {
			$result['error'] = 'No GitHub URL configured';
			self::update_sync_status( $term_id, 'failed', $result['error'] );
			return $result;
		}

		$repo_info = GitHubClient::parse_repo_url( $github_url );
		if ( ! $repo_info ) {
			$result['error'] = 'Invalid GitHub URL format';
			self::update_sync_status( $term_id, 'failed', $result['error'] );
			return $result;
		}

		$owner = $repo_info['owner'];
		$repo  = $repo_info['repo'];

		$branch = $this->github->get_default_branch( $owner, $repo );
		if ( empty( $branch ) ) {
			$branch = 'main';
		}

		$new_sha = $this->github->get_latest_commit_sha( $owner, $repo, $branch );
		if ( is_wp_error( $new_sha ) ) {
			$result['error'] = 'GitHub API: ' . $new_sha->get_error_message();
			self::update_sync_status( $term_id, 'failed', $result['error'] );
			return $result;
		}

		if ( ! $new_sha ) {
			$result['error'] = 'Failed to fetch latest commit from GitHub';
			self::update_sync_status( $term_id, 'failed', $result['error'] );
			return $result;
		}

		$result['new_sha'] = $new_sha;
		$old_sha           = get_term_meta( $term_id, 'project_last_sync_sha', true );
		$result['old_sha'] = $old_sha ? $old_sha : null;

		// Sync repository description to term
		$description = $this->github->get_repo_description( $owner, $repo );
		if ( null !== $description ) {
			wp_update_term( $term_id, Project::TAXONOMY, array(
				'description' => $description,
			) );
		}

		if ( $old_sha === $new_sha ) {
			$result['success'] = true;
			$result['error']   = 'No changes detected';
			self::update_sync_status( $term_id, 'success' );
			return $result;
		}

		$docs_path = get_term_meta( $term_id, 'project_docs_path', true );
		if ( empty( $docs_path ) ) {
			$docs_path = 'docs';
		}

		if ( empty( $old_sha ) ) {
			$sync_result = $this->full_sync( $term_id, $owner, $repo, $new_sha, $docs_path );
		} else {
			$sync_result = $this->incremental_sync( $term_id, $owner, $repo, $old_sha, $new_sha, $docs_path );
		}

		$result = array_merge( $result, $sync_result );

		if ( $result['success'] ) {
			update_term_meta( $term_id, 'project_last_sync_sha', $new_sha );
			update_term_meta( $term_id, 'project_last_sync_time', time() );
			$files_synced = count( $result['added'] ) + count( $result['updated'] ) + count( $result['unchanged'] );
			update_term_meta( $term_id, 'project_files_synced', $files_synced );
			self::update_sync_status( $term_id, 'success' );
		} else {
			self::update_sync_status( $term_id, 'failed', $result['error'] ?? 'Unknown error' );
		}

		return $result;
	}

	/**
	 * Perform a full sync of all docs in the repository.
	 *
	 * @param int    $term_id Project term ID.
	 * @param string $owner   Repository owner.
	 * @param string $repo    Repository name.
	 * @param string $sha     Commit SHA.
	 * @return array Sync results.
	 */
	private function full_sync( int $term_id, string $owner, string $repo, string $sha, string $docs_path = 'docs' ): array {
		$result = array(
			'success'       => true,
			'added'         => array(),
			'updated'       => array(),
			'removed'       => array(),
			'unchanged'     => array(),
			'terms_created' => array(),
			'error'         => null,
		);

		$tree_path = '.' === $docs_path ? '' : $docs_path;
		$files     = $this->github->get_tree( $owner, $repo, $tree_path, $sha );
		if ( empty( $files ) ) {
			$path_label        = '.' === $docs_path ? 'repository root' : "{$docs_path}/";
			$result['error']   = "No documentation files found in {$path_label} directory";
			$result['success'] = false;
			return $result;
		}

		$synced_source_files = array();

		foreach ( $files as $relative_path => $file_info ) {
			$process_result = $this->process_file( $term_id, $owner, $repo, $relative_path, $sha, $docs_path );

			if ( $process_result['success'] ) {
				$synced_source_files[] = $relative_path;

				switch ( $process_result['action'] ) {
					case 'created':
						$result['added'][] = $relative_path;
						break;
					case 'updated':
						$result['updated'][] = $relative_path;
						break;
					case 'unchanged':
						$result['unchanged'][] = $relative_path;
						break;
				}

				if ( ! empty( $process_result['terms_created'] ) ) {
					$result['terms_created'] = array_merge( $result['terms_created'], $process_result['terms_created'] );
				}
			} else {
				$result['error']   = $process_result['error'];
				$result['success'] = false;
			}
		}

		$orphans = $this->find_orphaned_posts( $term_id, $synced_source_files );
		foreach ( $orphans as $orphan ) {
			if ( self::delete_post( $orphan['id'] ) ) {
				$result['removed'][] = $orphan['source_file'];
			}
		}

		return $result;
	}

	/**
	 * Perform an incremental sync based on changed files.
	 *
	 * @param int    $term_id   Project term ID.
	 * @param string $owner     Repository owner.
	 * @param string $repo      Repository name.
	 * @param string $old_sha   Previous commit SHA.
	 * @param string $new_sha   New commit SHA.
	 * @param string $docs_path Path to docs in the repository.
	 * @return array Sync results.
	 */
	private function incremental_sync( int $term_id, string $owner, string $repo, string $old_sha, string $new_sha, string $docs_path = 'docs' ): array {
		$result = array(
			'success'       => true,
			'added'         => array(),
			'updated'       => array(),
			'removed'       => array(),
			'renamed'       => array(),
			'unchanged'     => array(),
			'terms_created' => array(),
			'error'         => null,
		);

		$filter_path = '.' === $docs_path ? '' : $docs_path;
		$changes     = $this->github->compare_commits( $owner, $repo, $old_sha, $new_sha, $filter_path );

		$files_to_process = array_merge( $changes['added'], $changes['modified'] );

		foreach ( $files_to_process as $relative_path ) {
			$process_result = $this->process_file( $term_id, $owner, $repo, $relative_path, $new_sha, $docs_path );

			if ( $process_result['success'] ) {
				switch ( $process_result['action'] ) {
					case 'created':
						$result['added'][] = $relative_path;
						break;
					case 'updated':
						$result['updated'][] = $relative_path;
						break;
					case 'unchanged':
						$result['unchanged'][] = $relative_path;
						break;
				}

				if ( ! empty( $process_result['terms_created'] ) ) {
					$result['terms_created'] = array_merge( $result['terms_created'], $process_result['terms_created'] );
				}
			} else {
				$result['error']   = $process_result['error'];
				$result['success'] = false;
			}
		}

		foreach ( $changes['removed'] as $relative_path ) {
			if ( self::delete_by_source_file( $term_id, $relative_path ) ) {
				$result['removed'][] = $relative_path;
			}
		}

		foreach ( $changes['renamed'] ?? array() as $rename ) {
			$post_id = SyncManager::find_post_by_source( $rename['previous'], $term_id );
			if ( $post_id ) {
				update_post_meta( $post_id, '_sync_source_file', $rename['new'] );
				$process_result = $this->process_file( $term_id, $owner, $repo, $rename['new'], $new_sha, $docs_path );
				if ( $process_result['success'] ) {
					$result['renamed'][] = $rename['new'];
				} else {
					$result['error']   = $process_result['error'];
					$result['success'] = false;
				}
			}
		}

		return $result;
	}

	/**
	 * Process a single documentation file.
	 *
	 * @param int    $term_id       Project term ID.
	 * @param string $owner         Repository owner.
	 * @param string $repo          Repository name.
	 * @param string $relative_path Relative path within the docs directory.
	 * @param string $ref           Git reference.
	 * @param string $docs_path     Path to docs in the repository.
	 * @return array Process result.
	 */
	private function process_file( int $term_id, string $owner, string $repo, string $relative_path, string $ref, string $docs_path = 'docs' ): array {
		$full_path = '.' === $docs_path ? $relative_path : $docs_path . '/' . $relative_path;
		$content   = $this->github->get_file_content( $owner, $repo, $full_path, $ref );

		if ( null === $content ) {
			return array(
				'success' => false,
				'error'   => "Failed to fetch file content: {$relative_path}",
			);
		}

		return self::apply_file( $term_id, $relative_path, $content );
	}

	/**
	 * Apply fetched Markdown, using the docs-relative path as its identity.
	 */
	public static function apply_file( int $term_id, string $relative_path, string $content ): array {
		$title = self::extract_title( $content );
		if ( ! $title ) {
			return array(
				'success' => false,
				'error'   => "No H1 header found in: {$relative_path}",
			);
		}

		$content_body = self::strip_first_h1( $content );
		$subpath      = self::build_subpath( $relative_path );
		$filesize     = strlen( $content );
		$timestamp    = gmdate( 'c' );

		return SyncManager::sync_post(
			$relative_path,
			$title,
			$content_body,
			$term_id,
			$filesize,
			$timestamp,
			$subpath,
			'',
			true
		);
	}

	/**
	 * Extract the title from the first H1 header.
	 *
	 * @param string $markdown Markdown content.
	 * @return string|null Title or null if not found.
	 */
	private static function extract_title( string $markdown ): ?string {
		if ( preg_match( '/^#\s+(.+)/mu', $markdown, $matches ) ) {
			return trim( $matches[1] );
		}
		return null;
	}

	/**
	 * Strip the first H1 header from markdown content.
	 *
	 * @param string $markdown Markdown content.
	 * @return string Content without first H1.
	 */
	private static function strip_first_h1( string $markdown ): string {
		return preg_replace( '/^#\s+.+\n*/mu', '', $markdown, 1 );
	}

	/**
	 * Build subpath array from relative path.
	 * Converts directory structure to taxonomy term hierarchy.
	 *
	 * @param string $relative_path Relative path (e.g., 'guides/advanced/config.md').
	 * @return array Subpath array (e.g., ['Guides', 'Advanced']).
	 */
	private static function build_subpath( string $relative_path ): array {
		$subpath   = array();
		$dir_parts = explode( '/', dirname( $relative_path ) );

		foreach ( $dir_parts as $part ) {
			if ( '.' !== $part && ! empty( $part ) ) {
				$clean_part = str_replace( array( '-', '_' ), ' ', $part );
				$subpath[]  = mb_convert_case( $clean_part, MB_CASE_TITLE, 'UTF-8' );
			}
		}

		return $subpath;
	}

	/**
	 * Find orphaned posts that no longer exist in the source.
	 *
	 * @param int   $term_id           Project term ID.
	 * @param array $synced_source_files Array of source files that were synced.
	 * @return array Array of orphaned posts with 'id' and 'source_file'.
	 */
	private function find_orphaned_posts( int $term_id, array $synced_source_files ): array {
		$orphans = array();

		$term = get_term( $term_id, Project::TAXONOMY );
		if ( ! $term || is_wp_error( $term ) ) {
			return $orphans;
		}

		$posts = get_posts( array(
			'post_type'      => 'documentation',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'tax_query'      => array(
				array(
					'taxonomy'         => Project::TAXONOMY,
					'field'            => 'term_id',
					'terms'            => $term_id,
					'include_children' => true,
				),
			),
			'fields'         => 'ids',
		) );

		foreach ( $posts as $post_id ) {
			$source_file = get_post_meta( $post_id, '_sync_source_file', true );
			if ( $source_file && ! in_array( $source_file, $synced_source_files, true ) ) {
				$orphans[] = array(
					'id'          => $post_id,
					'source_file' => $source_file,
				);
			}
		}

		return $orphans;
	}

	/**
	 * Delete a post by its source file path.
	 *
	 * @param int    $term_id       Project term ID.
	 * @param string $source_file   Source file path.
	 * @param bool   $allow_missing Treat an already-absent post as success on retry.
	 */
	public static function delete_by_source_file( int $term_id, string $source_file, bool $allow_missing = false ): bool {
		$post_id = SyncManager::find_post_by_source( $source_file, $term_id );
		return $post_id ? self::delete_post( $post_id ) : $allow_missing;
	}

	/**
	 * Delete a post by ID.
	 *
	 * @param int $post_id Post ID.
	 * @return bool True if deleted, false otherwise.
	 */
	private static function delete_post( int $post_id ): bool {
		$result = wp_delete_post( $post_id, true );
		return false !== $result && null !== $result;
	}

	/**
	 * Update sync status for a term.
	 *
	 * @param int         $term_id Term ID.
	 * @param string      $status  Status: 'syncing', 'success', 'failed'.
	 * @param string|null $error   Error message if failed.
	 */
	public static function update_sync_status( int $term_id, string $status, ?string $error = null ): void {
		update_term_meta( $term_id, 'project_sync_status', $status );
		if ( $error ) {
			update_term_meta( $term_id, 'project_sync_error', $error );
		} elseif ( 'success' === $status ) {
			delete_term_meta( $term_id, 'project_sync_error' );
		}
	}
}
