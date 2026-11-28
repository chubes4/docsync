<?php
/** WordPress abilities for provisioning and queuing DocSync flows. */

namespace DocSync\Abilities;

use DocSync\Sync\DataMachineSync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SyncAbilities {

	public static function register(): void {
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

		wp_register_ability( 'docsync/sync-docs', array(
			'label'               => __( 'Sync Documentation', 'docsync' ),
			'description'         => __( 'Queue Data Machine flows. Pass term_id for one project, term_ids for several, or neither for all syncable projects.', 'docsync' ),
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
					'success'      => array( 'type' => 'boolean' ),
					'repos_queued' => array( 'type' => 'integer' ),
					'errors'       => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'results'      => array(
						'type'  => 'array',
						'items' => array( 'type' => 'object' ),
					),
				),
			),
			'execute_callback'    => array( self::class, 'sync_callback' ),
			'permission_callback' => fn() => current_user_can( 'manage_options' ),
			'meta'                => array( 'show_in_rest' => true ),
		) );
	}

	public static function sync_callback( array $input ): array {
		$term_ids = isset( $input['term_id'] )
			? array( $input['term_id'] )
			: ( $input['term_ids'] ?? wp_list_pluck( DataMachineSync::get_syncable_terms(), 'term_id' ) );

		$results      = array();
		$repos_queued = 0;
		$errors       = array();

		foreach ( array_unique( $term_ids ) as $term_id ) {
			$result    = DataMachineSync::run( (int) $term_id );
			$results[] = $result + array( 'term_id' => (int) $term_id );
			if ( $result['success'] ) {
				++$repos_queued;
			} else {
				$term     = get_term( $term_id );
				$name     = $term instanceof \WP_Term ? $term->name : "Term {$term_id}";
				$errors[] = "{$name}: {$result['error']}";
			}
		}

		return array(
			'success'      => ! $errors,
			'repos_queued' => $repos_queued,
			'errors'       => $errors,
			'results'      => $results,
		);
	}
}
