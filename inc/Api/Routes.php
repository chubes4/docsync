<?php

namespace DocSync\Api;

use DocSync\Api\Controllers\DocsController;
use DocSync\Api\Controllers\ProjectController;
use DocSync\Api\Controllers\SyncController;
use DocSync\Api\Controllers\SyncTriggerController;

class Routes {

    public const NAMESPACE = 'docsync/v1';

    public static function register(): void {
        self::register_docs_routes();
        self::register_project_routes();
        self::register_sync_management_routes();
    }

    private static function register_docs_routes(): void {
        register_rest_route(self::NAMESPACE, '/docs', [
            [
                'methods'             => 'GET',
                'callback'            => [DocsController::class, 'list_items'],
                'permission_callback' => '__return_true',
                'args'                => self::get_docs_list_args(),
            ],
            [
                'methods'             => 'POST',
                'callback'            => [DocsController::class, 'create_item'],
                'permission_callback' => [self::class, 'check_edit_permission'],
                'args'                => self::get_docs_create_args(),
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/docs/(?P<id>\d+)', [
            [
                'methods'             => 'GET',
                'callback'            => [DocsController::class, 'get_item'],
                'permission_callback' => '__return_true',
                'args'                => [
                    'id' => [
                        'type'              => 'integer',
                        'required'          => true,
                        'sanitize_callback' => 'absint',
                    ],
                ],
            ],
            [
                'methods'             => 'PUT',
                'callback'            => [DocsController::class, 'update_item'],
                'permission_callback' => [self::class, 'check_edit_permission'],
                'args'                => self::get_docs_update_args(),
            ],
            [
                'methods'             => 'DELETE',
                'callback'            => [DocsController::class, 'delete_item'],
                'permission_callback' => [self::class, 'check_delete_permission'],
                'args'                => [
                    'id' => [
                        'type'              => 'integer',
                        'required'          => true,
                        'sanitize_callback' => 'absint',
                    ],
                    'force' => [
                        'type'    => 'boolean',
                        'default' => false,
                    ],
                ],
            ],
        ]);
    }

    private static function register_project_routes(): void {
        register_rest_route(self::NAMESPACE, '/project', [
            'methods'             => 'GET',
            'callback'            => [ProjectController::class, 'list_terms'],
            'permission_callback' => '__return_true',
            'args'                => [
                'parent' => [
                    'type'              => 'integer',
                    'default'           => 0,
                    'sanitize_callback' => 'absint',
                ],
                'hide_empty' => [
                    'type'    => 'boolean',
                    'default' => false,
                ],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/project/tree', [
            'methods'             => 'GET',
            'callback'            => [ProjectController::class, 'get_tree'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route(self::NAMESPACE, '/project/resolve', [
            'methods'             => 'POST',
            'callback'            => [ProjectController::class, 'resolve_path'],
            'permission_callback' => [self::class, 'check_resolve_permission'],
            'args'                => [
                'path' => [
                    'type'     => 'array',
                    'required' => true,
                    'items'    => ['type' => 'string'],
                ],
                'create_missing' => [
                    'type'    => 'boolean',
                    'default' => false,
                ],
                'project_meta' => [
                    'type'    => 'object',
                    'default' => [],
                ],
            ],
        ]);

        register_rest_route( self::NAMESPACE, '/project/(?P<slug>[a-z0-9-]+)/tree', [
            'methods'             => 'GET',
            'callback'            => [ ProjectController::class, 'get_doc_tree' ],
            'permission_callback' => '__return_true',
            'args'                => [
                'slug' => [
                    'type'              => 'string',
                    'required'          => true,
                    'sanitize_callback' => 'sanitize_title',
                ],
            ],
        ] );

        register_rest_route(self::NAMESPACE, '/project/(?P<id>\d+)', [
            [
                'methods'             => 'GET',
                'callback'            => [ProjectController::class, 'get_term'],
                'permission_callback' => '__return_true',
                'args'                => [
                    'id' => [
                        'type'              => 'integer',
                        'required'          => true,
                        'sanitize_callback' => 'absint',
                    ],
                ],
            ],
            [
                'methods'             => 'PUT',
                'callback'            => [ProjectController::class, 'update_term'],
                'permission_callback' => [self::class, 'check_manage_terms_permission'],
                'args'                => [
                    'id' => [
                        'type'              => 'integer',
                        'required'          => true,
                        'sanitize_callback' => 'absint',
                    ],
                    'name' => [
                        'type' => 'string',
                    ],
                    'description' => [
                        'type' => 'string',
                    ],
                    'meta' => [
                        'type'    => 'object',
                        'default' => [],
                    ],
                ],
            ],
        ]);
    }

    /**
     * Register the generic sync trigger endpoint.
     *
     * POST /docsync/v1/sync — triggers a project sync. Accepts project
     * slug, repo URL, or GitHub push payload. Authenticated via Bearer
     * token or GitHub webhook signature (no WordPress login required).
     */
    public static function register_sync_trigger_route(): void {
        register_rest_route( self::NAMESPACE, '/sync', [
            'methods'             => 'POST',
            'callback'            => [ SyncTriggerController::class, 'handle' ],
            'permission_callback' => [ SyncTriggerController::class, 'check_auth' ],
        ] );
    }

    private static function register_sync_management_routes(): void {
        register_rest_route(self::NAMESPACE, '/sync/setup', [
            'methods'             => 'POST',
            'callback'            => [SyncController::class, 'setup_project'],
            'permission_callback' => [self::class, 'check_manage_terms_permission'],
            'args'                => [
                'project_slug' => [
                    'type'     => 'string',
                    'required' => true,
                ],
                'project_name' => [
                    'type'     => 'string',
                    'required' => true,
                ],
                'category_slug' => [
                    'type'     => 'string',
                    'required' => true,
                ],
                'category_name' => [
                    'type'     => 'string',
                    'required' => true,
                ],
                'github_url' => [
                    'type'              => 'string',
                    'required'          => false,
                    'sanitize_callback' => 'esc_url_raw',
                ],
                'wp_url' => [
                    'type'              => 'string',
                    'required'          => false,
                    'sanitize_callback' => 'esc_url_raw',
                ],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/sync/status', [
            'methods'             => 'GET',
            'callback'            => [SyncController::class, 'get_status'],
            'permission_callback' => [self::class, 'check_edit_permission'],
            'args'                => [
                'project' => [
                    'type' => 'string',
                ],
            ],
        ]);
    }

    public static function check_edit_permission(): bool {
        return current_user_can('edit_posts');
    }

    public static function check_delete_permission(): bool {
        return current_user_can('delete_posts');
    }

    public static function check_manage_terms_permission(): bool {
        return current_user_can('manage_categories');
    }

    public static function check_resolve_permission(\WP_REST_Request $request): bool {
        $create_missing = $request->get_param('create_missing');
        if ($create_missing) {
            return current_user_can('manage_categories');
        }
        return true;
    }

    private static function get_docs_list_args(): array {
        return [
            'project' => [
                'type' => 'string',
            ],
            'status' => [
                'type'    => 'string',
                'default' => 'publish',
            ],
            'per_page' => [
                'type'              => 'integer',
                'default'           => 10,
                'sanitize_callback' => 'absint',
            ],
            'page' => [
                'type'              => 'integer',
                'default'           => 1,
                'sanitize_callback' => 'absint',
            ],
            'search' => [
                'type' => 'string',
            ],
        ];
    }

    private static function get_docs_create_args(): array {
        return [
            'title' => [
                'type'     => 'string',
                'required' => true,
            ],
            'content' => [
                'type'     => 'string',
                'required' => true,
            ],
            'excerpt' => [
                'type' => 'string',
            ],
            'status' => [
                'type'    => 'string',
                'default' => 'publish',
            ],
            'project_path' => [
                'type'  => 'array',
                'items' => ['type' => 'string'],
            ],
            'meta' => [
                'type'    => 'object',
                'default' => [],
            ],
        ];
    }

    private static function get_docs_update_args(): array {
        return [
            'id' => [
                'type'              => 'integer',
                'required'          => true,
                'sanitize_callback' => 'absint',
            ],
            'title' => [
                'type' => 'string',
            ],
            'content' => [
                'type' => 'string',
            ],
            'excerpt' => [
                'type' => 'string',
            ],
            'status' => [
                'type' => 'string',
            ],
            'project_path' => [
                'type'  => 'array',
                'items' => ['type' => 'string'],
            ],
            'meta' => [
                'type'    => 'object',
                'default' => [],
            ],
        ];
    }
}
