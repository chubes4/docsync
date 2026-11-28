<?php
/**
 * Plugin Name: DocSync
 * Plugin URI: https://github.com/chubes4/docsync
 * Description: GitHub-to-WordPress documentation sync system with REST API, WP-CLI, and hierarchical project organization.
 * Version: 1.2.1
 * Author: Chris Huber
 * Author URI: https://chubes.net
 * License: GPL v2 or later
 * Text Domain: docsync
 * Requires at least: 6.9
 * Requires PHP: 8.0
 * Requires Plugins: data-machine, data-machine-github
 */

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'DOCSYNC_VERSION', '1.2.1' );
define( 'DOCSYNC_PATH', plugin_dir_path( __FILE__ ) );
define( 'DOCSYNC_URL', plugin_dir_url( __FILE__ ) );

require_once DOCSYNC_PATH . 'vendor/autoload.php';

use DocSync\Api\Routes;
use DocSync\Abilities\Abilities;
use DocSync\Blocks\NavigationBlock;
use DocSync\Core\Assets;
use DocSync\Core\Documentation;
use DocSync\Core\Project;
use DocSync\Core\RewriteRules;
use DocSync\Core\Breadcrumbs;
use DocSync\Fields\RepositoryFields;
use DocSync\Fields\InstallTracker;
use DocSync\Templates\DocumentationLayout;
use DocSync\Templates\RelatedPosts;
use DocSync\Templates\Archive;
use DocSync\Templates\ProjectCard;
use DocSync\Templates\Homepage;
use DocSync\Templates\SearchBar;
use DocSync\Templates\TableOfContents;
use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Pipelines\Pipelines;
use DataMachine\Engine\AI\System\Tasks\SystemTask;
use DataMachine\Engine\Scheduling\FlowRoutines;
use DataMachineGitHub\Handlers\GitHub\GitHubFetch;
use DocSync\Sync\DataMachineSync;
use DocSync\Sync\SyncUpgrade;
use DocSync\Abilities\SyncAbilities;
use DocSync\Sync\SyncNotifier;
use DocSync\Admin\SettingsPage;
use DocSync\Admin\ProjectColumns;
use DocSync\Admin\DocumentationColumns;

Documentation::init();
Project::init();
RewriteRules::init();
Assets::init();

add_action( 'docsync_project_registered', function() {
	RepositoryFields::init();
	InstallTracker::init();
	ProjectColumns::init();
} );

SettingsPage::init();
DocumentationColumns::init();

/**
 * Block registration — always available regardless of theme support.
 *
 * The docsync/navigation block is a standalone Gutenberg block that can
 * be used in any context. Theme templates use do_blocks() to render it
 * in the sidebar, and editors can drop it into any page.
 */
NavigationBlock::init();

/**
 * Template layer — only loads when the active theme declares support.
 *
 * Themes opt in with: add_theme_support( 'docsync-templates' );
 *
 * Without theme support, DocSync registers the CPT, taxonomy, sync engine,
 * REST API, WP-CLI, Abilities, and admin — but produces zero frontend output.
 * The theme handles all rendering via standard WordPress template hierarchy.
 */
add_action( 'after_setup_theme', function() {
	if ( ! current_theme_supports( 'docsync-templates' ) ) {
		return;
	}

	add_action( 'init', function() {
		DocumentationLayout::init();
		RelatedPosts::init();
		Breadcrumbs::init();
		Archive::init();
		Homepage::init();
		SearchBar::init();
		TableOfContents::init();
	} );
}, 20 );

Abilities::init();

add_action( 'rest_api_init', function() {
	Routes::register();
} );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once DOCSYNC_PATH . 'inc/WPCLI/CLI.php';
	\DocSync\WPCLI\CLI::register();
}

add_filter( 'html_to_blocks_supported_post_types', function( $post_types ) {
	$post_types[] = 'documentation';
	return $post_types;
} );

add_filter( 'docsync_search_post_types', function( $post_types ) {
	$post_types[] = 'documentation';
	return $post_types;
} );

/**
 * Sync layer — Data Machine owns scheduling, fetch and job history.
 *
 * The content layer above works without it; syncing does not exist without it.
 */
add_action( 'plugins_loaded', static function (): void {
	if ( ! class_exists( SystemTask::class ) || ! class_exists( Flows::class ) || ! class_exists( Pipelines::class ) || ! class_exists( FlowRoutines::class ) || ! class_exists( GitHubFetch::class ) ) {
		add_action( 'admin_notices', static function (): void {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'DocSync sync requires Data Machine and Data Machine GitHub to be active.', 'docsync' ) . '</p></div>';
		} );
		return;
	}

	DataMachineSync::register_task();
	SyncNotifier::init();
	add_action( 'admin_init', array( SyncUpgrade::class, 'run' ) );
	add_action( 'wp_abilities_api_init', array( SyncAbilities::class, 'register' ) );
	add_action( 'rest_api_init', array( Routes::class, 'register_sync_trigger_route' ) );

	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		add_action( 'init', array( SyncUpgrade::class, 'run' ) );
		\DocSync\WPCLI\CLI::register_sync();
	}
}, 30 );

register_activation_hook( __FILE__, function() {
	flush_rewrite_rules();
} );

register_deactivation_hook( __FILE__, function() {
	flush_rewrite_rules();
} );

/**
 * Global wrapper for Project::get_repository_info()
 *
 * Provides theme templates with access to repository metadata (GitHub URL, WP.org URL, installs)
 * for a given project term without requiring direct class access.
 *
 * @param WP_Term|array $term_or_terms Single term object or array of term objects
 * @return array Repository info with github_url, wp_url, and installs keys
 */
function docsync_get_repository_info( $term_or_terms ) {
	return Project::get_repository_info( $term_or_terms );
}

/**
 * Generate URL for viewing content of specific type for a project
 *
 * @param string  $post_type The post type
 * @param WP_Term $term      The project term
 * @return string The URL to view this content type for this project
 */
function docsync_generate_content_type_url( $post_type, $term ) {
	return ProjectCard::generate_content_type_url( $post_type, $term );
}
