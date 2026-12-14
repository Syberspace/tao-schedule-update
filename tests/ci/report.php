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

	// Clover calls branches conditionals.
	if ( ! (int) $metrics['conditionals'] ) {
		throw new RuntimeException( 'Missing branch coverage. Enable --path-coverage.' );
	}
	writeBadge( $dir, 'line', $coverage );
	writeBadge( $dir, 'branch', 100 * (int) $metrics['coveredconditionals'] / (int) $metrics['conditionals'] );
}

function writeBadge( string $dir, string $kind, float $percent ): void {
	$value = number_format( $percent, 2 ) . '%';
	$color = $percent >= 90 ? '#22863a' : ( $percent >= 75 ? '#986400' : '#b42318' );
	$label = "PHP $kind coverage";
	$svg = <<<SVG
	<svg xmlns="http://www.w3.org/2000/svg" width="192" height="22" role="img" aria-label="$label $value">
	  <title>$label $value</title>
	  <rect width="192" height="22" rx="4" fill="#424952"/>
	  <path fill="$color" d="M132 0h56q4 0 4 4v14q0 4-4 4h-56z"/>
	  <g fill="white" text-anchor="middle" font-family="DejaVu Sans,Verdana,sans-serif" font-size="11">
	    <text x="66" y="15">$label</text>
	    <text x="162" y="15">$value</text>
	  </g>
	</svg>
	SVG;
	if ( false === file_put_contents( "$dir/$kind.svg", $svg . "\n" ) ) {
		throw new RuntimeException( "Failed to write $kind badge." );
	}
}
