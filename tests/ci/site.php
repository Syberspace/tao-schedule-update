<?php
// Shared bootstrap for standalone CI processes running from the disposable site root.
if ( PHP_SAPI !== 'cli' ) {
	exit;
}
$_SERVER['HTTP_HOST'] = 'example.test';
require getcwd() . '/wp-load.php';
wp_set_current_user( 1 );

function verify_scenario( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}
