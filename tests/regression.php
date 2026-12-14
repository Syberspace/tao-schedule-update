<?php
// Run from the root of a disposable, installed WordPress site.
if ( PHP_SAPI !== 'cli' ) {
	exit;
}
require_once __DIR__ . '/regression-report.php';
$tao_report = new TaoRegressionReport( getcwd(), realpath( getcwd() . '/wp-content/plugins/tao-schedule-update' ) ?: dirname( __DIR__ ) );
register_shutdown_function( array( $tao_report, 'report' ) );
set_error_handler( array( $tao_report, 'handle' ) );

$_SERVER['HTTP_HOST'] = 'example.test';
require getcwd() . '/wp-load.php';
if ( ! class_exists( 'TAO_ScheduleUpdate' ) ) {
	require dirname( __DIR__ ) . '/tao-schedule-update.php';
	TAO_ScheduleUpdate::init();
}
echo "WordPress $wp_version / PHP " . PHP_VERSION . "\n";
function expect_tao( $condition, $case ) {
	global $tao_report;
	$tao_report->check( $condition, $case );
}
class TaoTestStop extends Exception {}
add_filter( 'wp_die_handler', static fn() => static function ( $message ) {
	throw new TaoTestStop( (string) $message );
} );
function expect_stop( $callback, $case ) {
	try {
		$callback();
	} catch ( TaoTestStop $stop ) {
		expect_tao( true, $case );
		return;
	}
	expect_tao( false, $case );
}

wp_set_current_user( 1 );
update_option( 'timezone_string', 'America/New_York' );
update_option( 'tsu_options', array( 'tsu_nodate' => 'nothing' ) );
TAO_ScheduleUpdate_Options::load_options();
expect_tao( array( 'tsu_nodate' => 'nothing' ) === TAO_ScheduleUpdate_Options::sanitize(
	array( 'tsu_visible' => array(), 'tsu_nodate' => 'bogus', 'extra' => 'bad' )
), 'restrict settings' );
$id = wp_insert_post( array( 'post_title' => 'Original', 'post_status' => 'publish', 'post_content' => wp_slash( 'a\b' ) ) );
add_post_meta( $id, '_edit_lock', 'keep' );
add_post_meta( $id, 'remove_me', 'old' );
add_post_meta( $id, 'multi', wp_slash( array( 'a\b' ) ) );
add_post_meta( $id, 'multi', 'second' );
$copy = TAO_ScheduleUpdate::create_publishing_post( get_post( $id ) );
expect_tao( $copy && 'a\b' === get_post( $copy )->post_content, 'create and preserve slashes' );
expect_tao( ! TAO_ScheduleUpdate::create_publishing_post( get_post( $copy ) ), 'recursive option enforced' );
expect_tao( is_protected_meta( 'tao_sc_publish_original', 'post' ), 'protect destination pointer' );
expect_tao( ! get_post_meta( $copy, '_edit_lock', true ) && get_post_meta( $id, 'multi' ) === get_post_meta( $copy, 'multi' ), 'multi-value data without locks' );
$nonce = 'tao_sc_publish_nonce';
$pub = 'tao_sc_publish_pubdate';
$args = array( 'ID' => $copy );
$next = static fn() => wp_next_scheduled( 'tao_publish_post', $args );
$save = static fn() => TAO_ScheduleUpdate::save_meta( $copy, get_post( $copy ) );
$_POST = array( $pub => '06.11.2039', $pub . '_time_hrs' => '01', $pub . '_time_mins' => '30' );
$save();
expect_tao( ! $next(), 'missing nonce' );
$_POST[ $nonce ] = wp_create_nonce( 'tao_schedule_' . $id );
$save();
expect_tao( ! $next(), 'wrong nonce scope' );
$_POST[ $nonce ] = wp_create_nonce( 'tao_schedule_' . $copy );
$save();
$stamp = strtotime( '2039-11-06 05:30 UTC' );
expect_tao( $stamp === $next(), 'first occurrence in repeated hour' );
foreach ( array( '31.02.2039', '13.03.2039', 'bad' ) as $bad ) {
	$_POST[ $pub ] = $bad;
	$_POST[ $pub . '_time_hrs' ] = '02';
	expect_stop( $save, "reject $bad" );
	expect_tao( $stamp === $next(), 'preserve schedule' );
}
$_POST[ $pub ] = '06.11.2039';
$_POST[ $pub . '_time_hrs' ] = '01';
$_POST[ $pub . '_time_mins' ] = '99';
expect_stop( $save, 'invalid minute' );
$_POST[ $pub . '_time_mins' ] = '35';
$fail_new = static fn( $pre, $event ) => $event->timestamp === $stamp ? $pre : false;
add_filter( 'pre_schedule_event', $fail_new, 10, 2 );
expect_stop( $save, 'schedule write failure' );
remove_filter( 'pre_schedule_event', $fail_new );
expect_tao( $stamp === $next() && $stamp === (int) get_post_meta( $copy, $pub, true ), 'failed reschedule keeps timestamp' );
$save();
expect_tao( $next() === $stamp + 300, 'reschedule after failure' );
$_POST[ $pub ] = '';
$save();
expect_tao( ! $next() && ! get_post_meta( $copy, $pub, true ), 'no-date preference clears event and timestamp' );
update_option( 'tsu_options', array( 'tsu_nodate' => 'publish' ) );
TAO_ScheduleUpdate_Options::load_options();
$_POST[ $pub ] = '<b></b>';
$save();
expect_tao( ! $next(), 'invalid input cannot trigger blank-date fallback' );
$_POST[ $pub ] = '';
$before = time();
$save();
expect_tao( $next() >= $before + 300 && $next() <= time() + 300, 'publish fallback is five minutes' );
$_POST[ $pub ] = '06.11.2039';
$_POST[ $pub . '_time_mins' ] = '30';
$save();
update_post_meta( $copy, $pub, $stamp + 3600 );
$save();
expect_tao( $next() === $stamp + 3600, 'retain existing second occurrence' );
update_post_meta( $copy, $pub, $stamp );
$save();
$_POST = array();
update_option( 'tsu_options', array( 'tsu_nodate' => 'nothing' ) );
TAO_ScheduleUpdate_Options::load_options();
wp_update_post( array( 'ID' => $copy, 'post_status' => 'publish' ) );
expect_tao( 'tao_sc_publish' === get_post_status( $copy ), 'direct publish cannot change status' );
wp_trash_post( $copy );
expect_tao( ! $next(), 'trash clears event' );
wp_untrash_post( $copy );
expect_tao( $stamp === $next() && 'tao_sc_publish' === get_post_status( $copy ), 'untrash restores event' );
require_once ABSPATH . 'wp-admin/includes/admin.php';
set_current_screen( 'post' );
ob_start();
do_action( 'add_meta_boxes', 'post', get_post( $copy ) );
ob_end_clean();
expect_tao( wp_script_is( 'tao_sc_publish-datepicker.js' ), 'datepicker registered' );
ob_start();
TAO_ScheduleUpdate::create_meta_box( get_post( $copy ) );
$html = ob_get_clean();
expect_tao( str_contains( $html, 'tao-clear-date' ) && str_contains( $html, 'America/New_York' ) && str_contains( $html, '06.11.2039' ), 'render local date and zone' );
update_option( 'timezone_string', '' );
update_option( 'gmt_offset', -3.5 );
expect_tao( str_contains( TAO_ScheduleUpdate::get_pubdate( $stamp ), 'UTC-0330' ), 'negative fractional timezone' );
update_option( 'timezone_string', 'America/New_York' );
$_REQUEST = array( 'postid' => (string) $copy );
expect_stop( array( 'TAO_ScheduleUpdate', 'load_pubdate' ), 'reject AJAX without nonce' );
$_REQUEST['_ajax_nonce'] = wp_create_nonce( 'load_pubdate' );
ob_start();
expect_stop( array( 'TAO_ScheduleUpdate', 'load_pubdate' ), 'AJAX exit' );
expect_tao( str_contains( ob_get_clean(), 'UTC-0400' ), 'authenticated AJAX and date-specific offset' );
$_REQUEST = array( 'post' => (string) $copy, 'n' => array() );
expect_stop( array( 'TAO_ScheduleUpdate', 'admin_action_workflow_publish_now' ), 'reject malformed request' );
$_REQUEST = array();
$user = wp_insert_user( array( 'user_login' => wp_generate_uuid4(), 'user_pass' => wp_generate_password(), 'role' => 'contributor' ) );
wp_update_post( array( 'ID' => $copy, 'post_author' => $user ) );
wp_set_current_user( $user );
expect_tao( ! current_user_can( 'edit_post', $copy ), 'contributor cannot edit a pending publication' );
$_REQUEST = array( 'postid' => (string) $copy, '_ajax_nonce' => wp_create_nonce( 'load_pubdate' ) );
expect_stop( array( 'TAO_ScheduleUpdate', 'load_pubdate' ), 'deny AJAX with insufficient permissions' );
$_REQUEST = array();
expect_tao( ! TAO_ScheduleUpdate::publish_post( $copy ) && ! TAO_ScheduleUpdate::create_publishing_post( get_post( $id ) ), 'reject unauthorized workflow' );
wp_set_current_user( 1 );
wp_update_post( array( 'ID' => $copy, 'post_title' => 'Updated', 'post_author' => 1 ) );
delete_post_meta( $copy, 'remove_me' );
add_post_meta( $id, 'new_field', 'keep' );
add_post_meta( $copy, 'copied', 'yes' );
$term = wp_insert_term( wp_generate_uuid4(), 'category' );
wp_set_object_terms( $copy, array( $term['term_id'] ), 'category' );
$fail_terms = static fn() => new WP_Error( 'read_failed' );
add_filter( 'get_object_terms', $fail_terms );
expect_tao( ! TAO_ScheduleUpdate::publish_post( $copy ) && get_post( $copy ), 'term read failure' );
remove_filter( 'get_object_terms', $fail_terms );
add_filter( 'wp_insert_post_empty_content', '__return_true' );
expect_tao( ! TAO_ScheduleUpdate::publish_post( $copy ), 'post update failure' );
remove_filter( 'wp_insert_post_empty_content', '__return_true' );
expect_tao( get_post( $copy ) && $next() && 'old' === get_post_meta( $id, 'remove_me', true ) && ! has_term( $term['term_id'], 'category', $id ), 'retain copy and restore fields and terms' );
$block = static fn( $value, $object, $key ) => 'copied' === $key ? false : $value;
add_filter( 'add_post_metadata', $block, 10, 3 );
expect_tao( ! TAO_ScheduleUpdate::publish_post( $copy ) && get_post( $copy ), 'metadata write failure' );
remove_filter( 'add_post_metadata', $block, 10 );
$lock = '_tao_sc_publish_lock';
expect_tao( ! metadata_exists( 'post', $id, $lock ), 'failed publication released the lock' );
$other = ( time() + HOUR_IN_SECONDS ) . ':' . wp_generate_uuid4();
add_post_meta( $id, $lock, $other );
expect_tao( ! TAO_ScheduleUpdate::publish_post( $copy ) && get_post( $copy ), 'respect a held lock' );
expect_tao( array( $other ) === get_post_meta( $id, $lock ), 'contender leaves the existing lock intact' );
$second = TAO_ScheduleUpdate::create_publishing_post( get_post( $id ) );
expect_tao( $second && ! metadata_exists( 'post', $second, $lock ), 'never copy a publishing lock' );
expect_tao( ! TAO_ScheduleUpdate::publish_post( $second ), 'sibling copies share the original lock' );
wp_delete_post( $second, true );
delete_post_meta( $id, $lock, $other );

// Simulate another worker inserting between the uniqueness check and verification.
$collide = static function ( $mid, $object, $key, $value ) use ( $id, $lock, $other ) {
	if ( $id === $object && $key === $lock && $value !== $other ) {
		add_post_meta( $id, $lock, $other );
	}
};
add_action( 'added_post_meta', $collide, 10, 4 );
expect_tao( ! TAO_ScheduleUpdate::publish_post( $copy ) && get_post( $copy ), 'overlapping claims fail safely' );
remove_action( 'added_post_meta', $collide, 10 );
expect_tao( array( $other ) === get_post_meta( $id, $lock ), 'release only our own claim' );
delete_post_meta( $id, $lock, $other );
add_post_meta( $id, $lock, ( time() - 1 ) . ':' . wp_generate_uuid4() );
$nested = static function () use ( $copy ) {
	remove_all_actions( 'TAO_ScheduleUpdate\before_publish_post' );
	expect_tao( ! TAO_ScheduleUpdate::publish_post( $copy ), 'lock blocks overlapping publication' );
};
add_action( 'TAO_ScheduleUpdate\before_publish_post', $nested );
expect_tao( TAO_ScheduleUpdate::publish_post( $copy ) === $id && ! get_post( $copy ) && ! $next(), 'recover stale lock, publish and clear event' );
expect_tao( ! metadata_exists( 'post', $id, $lock ), 'successful publication released the lock' );
expect_tao( 'Updated' === get_the_title( $id ) && has_term( $term['term_id'], 'category', $id ), 'title and taxonomy synchronized' );
expect_tao( 'keep' === get_post_meta( $id, 'new_field', true ) && ! get_post_meta( $id, 'remove_me', true )
	&& 'keep' === get_post_meta( $id, '_edit_lock', true ) && ! get_post_meta( $id, $pub, true ), 'intentional deletions and original-only fields' );
$orphan = TAO_ScheduleUpdate::create_publishing_post( get_post( $id ) );
wp_delete_post( $id, true );
expect_tao( is_array( TAO_ScheduleUpdate::display_post_states( array(), get_post( $orphan ) ) ), 'orphan list rendering' );
expect_tao( ! TAO_ScheduleUpdate::publish_post( $orphan ) && get_post( $orphan ), 'orphan retained' );
$id = wp_insert_post( array( 'post_title' => 'Cron', 'post_status' => 'publish' ) );
$copy = TAO_ScheduleUpdate::create_publishing_post( get_post( $id ) );
delete_post_meta( $copy, '_tao_sc_meta_keys' );
update_post_meta( $copy, $pub, time() + 600 );
wp_set_current_user( 0 );
add_filter( 'wp_doing_cron', '__return_true' );
$kses = has_filter( 'content_save_pre', 'wp_filter_post_kses' );
do_action_ref_array( 'tao_publish_post', array( 'ID' => $copy ) );
expect_tao( get_post( $copy ), 'stale event cannot publish early' );
update_post_meta( $copy, $pub, time() - 10 );
update_post_meta( $copy, '_edit_last', $user );
do_action_ref_array( 'tao_publish_post', array( 'ID' => $copy ) );
expect_tao( get_post( $copy ), 'cron rejects revoked publishing authority' );
delete_post_meta( $copy, '_edit_last' );
do_action_ref_array( 'tao_publish_post', array( 'ID' => $copy ) );
expect_tao( ! get_post( $copy ) && $kses === has_filter( 'content_save_pre', 'wp_filter_post_kses' ), 'legacy cron arguments and KSES policy' );

$tao_report->complete = true;
echo "TAO regression suite complete\n";
