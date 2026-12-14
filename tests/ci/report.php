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

if ( 'xdebug' !== ( $argv[1] ?? '' ) ) {
	exit;
}

// Zero-context diffs describe each changed range in the new file.
function changedLines( string $path ): array {
	$changed = [];
	foreach ( file( $path, FILE_IGNORE_NEW_LINES ) as $line ) {
		if ( str_starts_with( $line, '+++ b/' ) ) {
			$file = substr( $line, 6 );
		} elseif ( preg_match( '/^@@ -[0-9,]+ \+([0-9]+)(?:,([0-9]+))? @@/', $line, $match ) ) {
			$start = (int) $match[1];
			$count = (int) ( $match[2] ?? 1 );
			for ( $i = $start; $i < $start + $count; ++$i ) {
				$changed[ $file ][ $i ] = true;
			}
		}
	}
	return $changed;
}

if ( ! is_file( "$dir/plugin.diff" ) || ! is_file( "$dir/clover.xml" ) ) {
	throw new RuntimeException( 'Missing diff or coverage report.' );
}
$changed = changedLines( "$dir/plugin.diff" );
$project = simplexml_load_file( "$dir/clover.xml" )->project;
$metrics = $project->metrics;
$coverage = 100 * (int) $metrics['coveredstatements'] / (int) $metrics['statements'];
summaryLine( sprintf( 'Plugin line coverage %.2f%%. Fully covered methods %d/%d.', $coverage, $metrics['coveredmethods'], $metrics['methods'] ) );

$added = 0;
$covered = 0;
$required = [ 'options.php', 'tao-schedule-update.php' ];
foreach ( $project->file as $source ) {
	$name = basename( (string) $source['name'] );
	$required = array_diff( $required, [ $name ] );
	$missing = [];
	$method = 'bootstrap';
	foreach ( $source->line as $line ) {
		if ( 'method' === (string) $line['type'] ) {
			$method = (string) $line['name'];
			continue;
		}
		$number = (int) $line['num'];
		$hit = (int) $line['count'] > 0;
		if ( ! $hit ) {
			$missing[] = "$method() L$number";
		}
		if ( isset( $changed[ $name ][ $number ] ) ) {
			++$added;
			$covered += (int) $hit;
		}
	}
	$rate = 100 * (int) $source->metrics['coveredstatements'] / (int) $source->metrics['statements'];
	summaryLine( sprintf( '%s %.2f%%. Uncovered lines — %s', $name, $rate, implode( ', ', $missing ) ?: 'none' ) );
}

summaryLine( $added ? "Changed executable lines covered $covered/$added." : 'No changed executable lines.' );
if ( $required || $coverage < 99.63 || $covered * 100 < $added * 95 ) {
	throw new RuntimeException( 'Both plugin files, the overall baseline and 95% of changed executable lines are required.' );
}
