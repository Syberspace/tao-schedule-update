<?php
if ( PHP_SAPI !== 'cli' ) {
	exit;
}

function summaryLine( string $message ): void {
	echo $message . PHP_EOL;
	if ( getenv( 'GITHUB_STEP_SUMMARY' ) ) {
		file_put_contents( getenv( 'GITHUB_STEP_SUMMARY' ), $message . "\n\n", FILE_APPEND );
	}
}

$dir = dirname( __DIR__, 2 ) . '/quality-reports';
if ( ! is_file( "$dir/junit.xml" ) || ! ( $xml = simplexml_load_file( "$dir/junit.xml" ) ) ) {
	summaryLine( 'PHPUnit did not produce a complete JUnit report.' );
	exit( 1 );
}

$suite = $xml->testsuite;
$expected = (int) file_get_contents( "$dir/expected" );
$cases = $xml->xpath( '//testcase' );
$failed = (int) $suite['failures'] + (int) $suite['errors'];
$skipped = (int) $suite['skipped'];
summaryLine( sprintf(
	'PHPUnit completed %d/%d cases in %.2fs with %d assertions, %d failed or errored and %d skipped.',
	count( $cases ), $expected, (float) $suite['time'], (int) $suite['assertions'], $failed, $skipped
) );
foreach ( $cases as $case ) {
	if ( isset( $case->failure ) || isset( $case->error ) ) {
		printf( "::error file=%s,line=%d::%s %s\n", $case['file'], $case['line'], $case['class'], $case['name'] );
	}
}
if ( ! $expected || count( $cases ) !== $expected || $failed || $skipped ) {
	exit( 1 );
}

if ( 'xdebug' === ( $argv[1] ?? '' ) ) {
	$metrics = simplexml_load_file( "$dir/clover.xml" )->project->metrics;
	$coverage = 100 * (int) $metrics['coveredstatements'] / (int) $metrics['statements'];
	summaryLine( sprintf( 'Plugin line coverage %.2f%%. Fully covered methods %d/%d.', $coverage, $metrics['coveredmethods'], $metrics['methods'] ) );
	if ( $coverage < 68.16 ) {
		throw new RuntimeException( 'Coverage dropped below the initial line coverage baseline.' );
	}
}
