<?php
if ( PHP_SAPI !== 'cli' ) {
	exit;
}

// PHPUnit handles failures. Also catch an early WordPress exit with status zero.
$dir = dirname( __DIR__, 2 ) . '/quality-reports';
$expected = (int) file_get_contents( "$dir/expected" );
$junit = simplexml_load_file( "$dir/junit.xml" );
if ( ! $junit || ! $expected || count( $junit->xpath( '//testcase' ) ) !== $expected ) {
	throw new RuntimeException( "Incomplete PHPUnit report. Expected $expected cases." );
}

$suite = $junit->testsuite;
printf( "PHPUnit completed %d cases with %d assertions, %d failures, %d errors and %d skipped.\n",
	$expected, $suite['assertions'], $suite['failures'], $suite['errors'], $suite['skipped']
);

if ( 'xdebug' === ( $argv[1] ?? '' ) ) {
	$project = simplexml_load_file( "$dir/clover.xml" )->project;
	$metrics = $project->metrics;
	$coverage = 100 * (int) $metrics['coveredstatements'] / (int) $metrics['statements'];
	printf( "\nPlugin line coverage %.2f%% (%d/%d).\n", $coverage, $metrics['coveredstatements'], $metrics['statements'] );
	if ( (int) $metrics['files'] < 2 || $coverage < 95 ) {
		throw new RuntimeException( 'Both plugin files and at least 95% line coverage are required.' );
	}
}
