<?php

namespace DocSync\WPCLI;

use DocSync\WPCLI\Commands\DocsGetCommand;
use DocSync\WPCLI\Commands\DocsListCommand;
use DocSync\WPCLI\Commands\DocsSearchCommand;
use DocSync\WPCLI\Commands\DocsSyncCommand;
use DocSync\WPCLI\Commands\ProjectEnsureCommand;
use DocSync\WPCLI\Commands\ProjectFlowsEnsureCommand;
use DocSync\WPCLI\Commands\ProjectTreeCommand;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLI {
	public static function register(): void {
		\WP_CLI::add_command( 'docsync project ensure', array( ProjectEnsureCommand::class, 'run' ) );
		\WP_CLI::add_command( 'docsync project tree', array( ProjectTreeCommand::class, 'run' ) );
		\WP_CLI::add_command( 'docsync docs list', array( DocsListCommand::class, 'run' ) );
		\WP_CLI::add_command( 'docsync docs get', array( DocsGetCommand::class, 'run' ) );
		\WP_CLI::add_command( 'docsync docs search', array( DocsSearchCommand::class, 'run' ) );
	}

	/** Sync commands; registered only when Data Machine is active. */
	public static function register_sync(): void {
		\WP_CLI::add_command( 'docsync project flows ensure', array( ProjectFlowsEnsureCommand::class, 'run' ) );
		\WP_CLI::add_command( 'docsync docs sync', array( DocsSyncCommand::class, 'run' ) );
	}
}
