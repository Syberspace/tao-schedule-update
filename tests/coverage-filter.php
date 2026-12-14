<?php
// Prepend before PHPUnit compiles any files. Path tracing the runner exhausts memory.
if ( function_exists( 'xdebug_set_filter' ) ) {
	xdebug_set_filter( XDEBUG_FILTER_CODE_COVERAGE, XDEBUG_PATH_INCLUDE, [
		dirname( __DIR__ ) . '/tao-schedule-update.php',
		dirname( __DIR__ ) . '/options.php',
	] );
}
