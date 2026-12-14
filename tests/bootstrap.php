<?php
if ( PHP_SAPI !== 'cli' ) {
	exit;
}

require_once __DIR__ . '/Support/DeprecationReporter.php';
require_once __DIR__ . '/Support/WordPressTestCase.php';

error_reporting( E_ALL );
$site = getenv( 'TAO_WP_ROOT' );
if ( ! $site ) {
	return;
}

// PHPUnit loads this file in function scope. WordPress expects these globals.
global $wpdb, $table_prefix, $wp_version, $wp_db_version, $wp_local_package,
	$wp, $wp_query, $wp_the_query, $wp_rewrite, $wp_roles, $wp_filter,
	$wp_actions, $wp_current_filter, $wp_object_cache, $wp_post_types,
	$wp_taxonomies, $wp_locale, $blog_id, $wp_embed, $wp_widget_factory,
	$wp_registered_sidebars, $wp_theme_directories, $l10n, $current_user;

// Restrict coverage instrumentation before WordPress compiles its own files.
if ( function_exists( "xdebug_set_filter" ) ) {
	xdebug_set_filter( XDEBUG_FILTER_CODE_COVERAGE, XDEBUG_PATH_INCLUDE, [
		dirname( __DIR__ ) . "/tao-schedule-update.php",
		dirname( __DIR__ ) . "/options.php",
	] );
}

$_SERVER['HTTP_HOST'] = 'example.test';
$report = new DeprecationReporter( realpath( $site ), dirname( __DIR__ ) );
WordPressTestCase::$report = $report;
register_shutdown_function( $report->report(...) );
set_error_handler( $report->handle(...) );
try {
	require $site . '/wp-load.php';
	require_once ABSPATH . 'wp-admin/includes/admin.php';
	if ( ! class_exists( 'TAO_ScheduleUpdate' ) || ! WP_DEBUG || ! defined( 'DISABLE_WP_CRON' ) || ! DISABLE_WP_CRON ) {
		throw new RuntimeException( 'Activate TAO and enable WP_DEBUG and DISABLE_WP_CRON on the disposable site.' );
	}
	echo "WordPress $wp_version / PHP " . PHP_VERSION . "\n";
} finally {
	restore_error_handler();
}
