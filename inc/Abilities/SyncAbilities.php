<?php
/**
 * Sync Abilities
 *
 * Provides WP Abilities API integration for documentation synchronization.
 * Supports both single-term and batch sync operations via GitHub.
 */

namespace DocSync\Abilities;

use DocSync\Sync\CronSync;
use DocSync\Sync\DataMachineSync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SyncAbilities {

	public static function register(): void {
		if ( DataMachineSync::is_available() ) {
			wp_register_ability( 'docsync/ensure-sync-flows', array(
				'label'               => __( 'Ensure DocSync Flows', 'docsync' ),
				'description'         => __( 'Provision daily Data Machine flows for top-level projects with GitHub URLs.', 'docsync' ),
				'category'            => 'docsync',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'project' => array( 'type' => 'string' ),
						'dry_run' => array( 'type' => 'boolean' ),
					),
				),
				'execute_callback'    => array( DataMachineSync::class, 'ensure' ),
				'permission_callback' => fn() => current_user_can( 'manage_options' ),
				'meta'                => array( 'show_in_rest' => true ),
			) );
		} elseif ( ! get_option( CronSync::OPTION_PAT ) ) {
			return;
		}

		wp_register_ability( 'docsync/sync-docs', array(
			'label'               => __( 'Sync Documentation', 'docsync' ),
			'description'         => __( 'Sync documentation from GitHub. Pass term_id for single sync, term_ids for batch, or neither for all syncable terms.', 'docsync' ),
			'category'            => 'docsync',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'term_id'  => array( 'type' => 'integer' ),
					'term_ids' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'integer' ),
					),
				),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'success'       => array( 'type' => 'boolean' ),
					'term_id'       => array( 'type' => 'integer' ),
					'queued'        => array( 'type' => 'boolean' ),
					'flow_id'       => array( 'type' => 'integer' ),
					'job_id'        => array( 'type' => 'integer' ),
					'repos_queued'  => array( 'type' => 'integer' ),
					'repos_synced'  => array( 'type' => 'integer' ),
					'total_added'   => array( 'type' => 'integer' ),
					'total_updated' => array( 'type' => 'integer' ),
					'total_removed' => array( 'type' => 'integer' ),
					'added'         => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'updated'       => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'removed'       => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'renamed'       => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'unchanged'     => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'errors'        => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'results'       => array( 'type' => 'object' ),
					'error'         => array( 'type' => array( 'string', 'null' ) ),
				),
			),
			'execute_callback'    => array( self::class, 'sync_callback' ),
			'permission_callback' => fn() => current_user_can( 'manage_options' ),
			'meta'                => array( 'show_in_rest' => true ),
		) );
	}

	public static function sync_callback( array $input ): array {
		if ( isset( $input['term_id'] ) ) {
			return CronSync::sync_term( (int) $input['term_id'], false );
		}

		if ( ! DataMachineSync::is_available() && ! get_option( CronSync::OPTION_PAT ) ) {
			return array(
				'success' => false,
				'error'   => 'GitHub PAT not configured',
			);
		}

		$term_ids = $input['term_ids'] ?? array();
		if ( empty( $term_ids ) ) {
			$term_ids = wp_list_pluck( CronSync::get_syncable_terms(), 'term_id' );
		}

		$results = array();
		foreach ( $term_ids as $term_id ) {
			$results[ $term_id ] = CronSync::sync_term( (int) $term_id );
		}

		$total_added   = 0;
		$total_updated = 0;
		$total_removed = 0;
		$repos_synced  = 0;
		$repos_queued  = 0;
		$errors        = array();

		foreach ( $results as $term_id => $result ) {
			if ( ! empty( $result['queued'] ) ) {
				++$repos_queued;
			} elseif ( $result['success'] ) {
				++$repos_synced;
				$total_added   += count( $result['added'] ?? array() );
				$total_updated += count( $result['updated'] ?? array() );
				$total_removed += count( $result['removed'] ?? array() );
			} elseif ( ! empty( $result['error'] ) ) {
				$term     = get_term( $term_id );
				$name     = $term instanceof \WP_Term ? $term->name : "Term {$term_id}";
				$errors[] = "{$name}: {$result['error']}";
			}
		}

		return array(
			'success'       => true,
			'repos_synced'  => $repos_synced,
			'repos_queued'  => $repos_queued,
			'total_added'   => $total_added,
			'total_updated' => $total_updated,
			'total_removed' => $total_removed,
			'errors'        => $errors,
			'results'       => $results,
		);
	}
}
