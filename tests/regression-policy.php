<?php
// Self-test the test harness without booting WordPress.
if ( PHP_SAPI !== 'cli' ) {
	exit;
}
require_once __DIR__ . '/regression-report.php';
error_reporting( E_ALL );
$plugin = '/site/wp-content/plugins/tao-schedule-update';
$core = '/site/wp-includes/plugin.php';
$report = new TaoRegressionReport( '/site', $plugin );
$report->handle( E_DEPRECATED, 'repeated', $core, 10 );
$report->handle( E_DEPRECATED, 'repeated', $core, 10 );
$report->handle( E_USER_DEPRECATED, 'other', '/site/wp-content/plugins/other/main.php', 20 );
if ( ! str_contains( $report->summary(), '2 unique / 3 occurrences' ) ) {
	throw new RuntimeException( 'External deprecation counts are incorrect' );
}
foreach ( array(
	array( E_WARNING, $core ),
	array( E_USER_NOTICE, $core ),
	array( E_USER_WARNING, '/site/wp-content/plugins/other/main.php' ),
	array( E_DEPRECATED, "$plugin/options.php" ),
	array( E_USER_DEPRECATED, "$plugin/tao-schedule-update.php" ),
	array( E_DEPRECATED, __FILE__ ),
	array( E_DEPRECATED, '/unknown.php' ),
) as list( $level, $file ) ) {
	try {
		$report->handle( $level, 'strict', $file, 42 );
	} catch ( ErrorException $error ) {
		if ( $level === $error->getSeverity() ) {
			continue;
		}
	}
	throw new RuntimeException( "Expected failure for $file at level $level" );
}
try {
	$report->check( false, 'deliberate test failure' );
} catch ( RuntimeException $error ) {
	if ( str_contains( $report->summary(), 'incomplete — 0 passed / 1 executed' ) ) {
		echo "PASS regression error policy\n";
		exit( 0 );
	}
}
throw new RuntimeException( 'Failed assertion was not reported' );
