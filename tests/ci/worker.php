<?php
// Run from the disposable WordPress root in a separate process for each role.
if ( PHP_SAPI !== 'cli' ) {
	exit;
}
$_SERVER['HTTP_HOST'] = 'example.test';
require getcwd() . '/wp-load.php';
wp_set_current_user( 1 );

function verify_worker( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

$role = $argv[1];
$dir = getenv( 'RUNNER_TEMP' );
if ( 'seed' === $role ) {
	$id = wp_insert_post( array(
		'post_title'   => 'Original',
		'post_content' => '<!-- wp:paragraph --><p>Before</p><!-- /wp:paragraph -->',
		'post_status'  => 'publish',
	) );
	$copy = TAO_ScheduleUpdate::create_publishing_post( get_post( $id ) );
	verify_worker( $copy, 'Could not create copy' );
	wp_update_post( array( 'ID' => $copy, 'post_title' => 'Scheduled change' ) );
	file_put_contents( "$dir/original", $id );
	file_put_contents( "$dir/copy", $copy );
} else {
	$id = (int) file_get_contents( "$dir/original" );
	$copy = (int) file_get_contents( "$dir/copy" );
}

switch ( $role ) {
	case 'redirect-create':
	case 'redirect-publish':
		$create = 'redirect-create' === $role;
		$action = $create ? 'workflow_copy_to_publish' : 'workflow_publish_now';
		$target = $create ? $id : $copy;
		$_REQUEST = [ 'post' => (string) $target, 'n' => wp_create_nonce( $action . $target ) ];
		add_filter( 'wp_redirect', static function ( $url, $status ) use ( $role, $create ) {
			$prefix = admin_url( $create ? 'post.php?action=edit&post=' : 'edit.php?post_type=post' );
			verify_worker( 302 === $status && str_starts_with( $url, $prefix ), 'Unexpected redirect' );
			// Only mark success if the handler reached the redirect and exited cleanly.
			register_shutdown_function( static function () use ( $role ) {
				echo "PASS $role\n";
			} );
			return $url;
		}, 10, 2 );
		do_action( 'admin_action_' . $action );
		throw new RuntimeException( 'Redirect handler returned without terminating' );

	case 'schedule':
		$due = (int) ( ceil( ( time() + 5 ) / 60 ) * 60 );
		$_POST = array(
			'tao_sc_publish_nonce'             => wp_create_nonce( 'tao_schedule_' . $copy ),
			'tao_sc_publish_pubdate'           => wp_date( 'd.m.Y', $due ),
			'tao_sc_publish_pubdate_time_hrs'  => wp_date( 'H', $due ),
			'tao_sc_publish_pubdate_time_mins' => wp_date( 'i', $due ),
		);
		TAO_ScheduleUpdate::save_meta( $copy, get_post( $copy ) );
		verify_worker( $due === wp_next_scheduled( 'tao_publish_post', array( 'ID' => $copy ) ), 'Cron event missing' );
		verify_worker( 'Original' === get_the_title( $id ), 'Published before due time' );
		file_put_contents( "$dir/due", $due );
		break;

	case 'owner':
		add_action( 'TAO_ScheduleUpdate\before_publish_post', static function () use ( $dir ) {
			touch( "$dir/locked" );
			$deadline = time() + 30;
			while ( ! file_exists( "$dir/contended" ) ) {
				verify_worker( time() < $deadline, 'Competing process timed out' );
				usleep( 50000 );
			}
		} );
		verify_worker( $id === TAO_ScheduleUpdate::publish_post( $copy ), 'Lock owner failed' );
		break;

	case 'contender':
		add_action( 'TAO_ScheduleUpdate\before_publish_post', static function () {
			throw new RuntimeException( 'Two workers reached publication' );
		} );
		verify_worker( get_post( $copy ) && 'Original' === get_the_title( $id ), 'Expected an active copy' );
		verify_worker( false === TAO_ScheduleUpdate::publish_post( $copy ), 'Second worker acquired lock' );
		touch( "$dir/contended" );
		break;

	case 'verify':
		verify_worker( 'Scheduled change' === get_the_title( $id ) && ! get_post( $copy ), 'Publication incomplete' );
		verify_worker( ! get_post_meta( $id, '_tao_sc_publish_lock' ), 'Lock left behind' );
		verify_worker( ! wp_next_scheduled( 'tao_publish_post', array( 'ID' => $copy ) ), 'Event left behind' );
		break;
}
echo "PASS $role\n";
