<?php

namespace DocSync\Api\Controllers;

use DocSync\Core\Project;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

class SyncController {

    public static function setup_project(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $project_slug = sanitize_title($request->get_param('project_slug'));
        $project_name = sanitize_text_field($request->get_param('project_name'));
        $category_slug = sanitize_title($request->get_param('category_slug'));
        $category_name = sanitize_text_field($request->get_param('category_name'));
        $github_url = esc_url_raw( $request->get_param( 'github_url' ) ?? '' );
        $wp_url = esc_url_raw( $request->get_param( 'wp_url' ) ?? '' );

        $category_term = get_term_by('slug', $category_slug, Project::TAXONOMY);
        
        if (!$category_term) {
            $result = wp_insert_term($category_name, Project::TAXONOMY, [
                'slug' => $category_slug,
            ]);
            
            if (is_wp_error($result)) {
                return new WP_Error('category_creation_failed', $result->get_error_message(), ['status' => 500]);
            }
            
            $category_term = get_term($result['term_id'], Project::TAXONOMY);
        }

        $project_term = get_term_by('slug', $project_slug, Project::TAXONOMY);
        
        if (!$project_term) {
            $result = wp_insert_term($project_name, Project::TAXONOMY, [
                'slug'   => $project_slug,
                'parent' => $category_term->term_id,
            ]);
            
            if (is_wp_error($result)) {
                return new WP_Error('project_creation_failed', $result->get_error_message(), ['status' => 500]);
            }
            
            $project_term = get_term($result['term_id'], Project::TAXONOMY);
        } elseif ($project_term->parent !== $category_term->term_id) {
            wp_update_term($project_term->term_id, Project::TAXONOMY, [
                'parent' => $category_term->term_id,
            ]);
            $project_term = get_term($project_term->term_id, Project::TAXONOMY);
        }

        if ( ! empty( $github_url ) ) {
            update_term_meta( $project_term->term_id, 'project_github_url', $github_url );
        }

        if ( ! empty( $wp_url ) ) {
            update_term_meta( $project_term->term_id, 'project_wp_url', $wp_url );
        }

        return rest_ensure_response([
            'success'          => true,
            'category_term_id' => $category_term->term_id,
            'category_slug'    => $category_term->slug,
            'project_term_id'  => $project_term->term_id,
            'project_slug'     => $project_term->slug,
        ]);
    }

    public static function get_status(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $project = $request->get_param('project');

        if ( ! $project ) {
            return new WP_Error(
                'missing_project',
                'project parameter is required',
                ['status' => 400]
            );
        }

        $term = get_term_by( 'slug', sanitize_text_field( $project ), Project::TAXONOMY );

        if ( ! $term ) {
            return new WP_Error(
                'project_not_found',
                "Project '{$project}' not found",
                ['status' => 404]
            );
        }

        $args = [
            'post_type'      => 'documentation',
            'post_status'    => 'any',
            'posts_per_page' => -1,
            'meta_query'     => [
                [
                    'key'     => '_sync_source_file',
                    'compare' => 'EXISTS',
                ],
            ],
            'tax_query'      => [
                [
                    'taxonomy'         => Project::TAXONOMY,
                    'field'            => 'term_id',
                    'terms'            => $term->term_id,
                    'include_children' => true,
                ],
            ],
        ];

        $query = new \WP_Query($args);
        $docs = [];

        foreach ($query->posts as $post) {
            $docs[] = [
                'post_id'        => $post->ID,
                'title'          => $post->post_title,
                'source_file'    => get_post_meta($post->ID, '_sync_source_file', true),
                'sync_filesize'  => get_post_meta($post->ID, '_sync_filesize', true),
                'sync_timestamp' => get_post_meta($post->ID, '_sync_timestamp', true),
                'status'         => 'synced',
            ];
        }

        return rest_ensure_response([
            'total_docs'    => count($docs),
            'synced_docs'   => count($docs),
            'project_slug'  => $project,
            'project_term'  => $term->term_id,
            'docs'          => $docs,
        ]);
    }
}
