<?php
/** Apply repository file changes to WordPress documentation. */

namespace DocSync\Sync;

class RepoSync {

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
