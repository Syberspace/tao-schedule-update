<?php
if ( PHP_SAPI !== 'cli' ) {
	exit;
}
$_SERVER['HTTP_HOST'] = 'example.test';
require getcwd() . '/wp-load.php';
wp_set_current_user( 1 );

function verify_integration( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

$scenario = $argv[1];
$type = 'post';
if ( 'multisite' === $scenario ) {
	verify_integration( is_multisite(), 'Expected a network' );
	$site = get_sites( array( 'site__not_in' => array( get_current_blog_id() ), 'fields' => 'ids' ) )[0];
	switch_to_blog( $site );
} elseif ( 'custom-post-type' === $scenario ) {
	$type = 'tao_book';
	register_post_type( $type, array( 'public' => true, 'capability_type' => 'page' ) );
	register_taxonomy( 'tao_genre', $type, array( 'hierarchical' => true ) );
} elseif ( 'acf' === $scenario ) {
	acf_add_local_field_group( array(
		'key' => 'group_tao',
		'title' => 'TAO',
		'fields' => array( array( 'key' => 'field_tao', 'name' => 'subtitle', 'type' => 'text', 'label' => 'Subtitle' ) ),
		'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
	) );
} elseif ( 'localization' === $scenario ) {
	verify_integration( 'de_DE' === get_locale(), 'German locale missing' );
	update_option( 'date_format', 'j. F Y' );
	$stamp = strtotime( '2030-03-01 12:00 UTC' );
	foreach ( array( 'Europe/Berlin' => '+0100', 'Asia/Kathmandu' => '+0545', 'America/St_Johns' => '-0330' ) as $zone => $offset ) {
		update_option( 'timezone_string', $zone );
		$label = TAO_ScheduleUpdate::get_pubdate( $stamp );
		verify_integration( str_contains( $label, 'März' ) && str_contains( $label, $offset ), $zone . ' ' . $label );
	}
}

if ( 'woocommerce' === $scenario ) {
	$product = new WC_Product_Simple();
	$product->set_name( 'TAO product' );
	$product->set_regular_price( '10' );
	$product->set_status( 'publish' );
	$id = $product->save();
} else {
	$id = wp_insert_post( array( 'post_title' => 'Original', 'post_status' => 'publish', 'post_type' => $type ) );
}
if ( 'acf' === $scenario ) {
	update_field( 'field_tao', 'Before', $id );
}
$copy = TAO_ScheduleUpdate::create_publishing_post( get_post( $id ) );
verify_integration( $copy && ! is_wp_error( $copy ), 'Copy failed' );
wp_update_post( array( 'ID' => $copy, 'post_title' => 'Updated' ) );
switch ( $scenario ) {
	case 'acf':
		verify_integration( 'Before' === get_field( 'subtitle', $copy ), 'ACF field missing from copy' );
		update_field( 'field_tao', 'After', $copy );
		break;
	case 'woocommerce':
		$updated = wc_get_product( $copy );
		verify_integration( $updated && 10.0 === (float) $updated->get_regular_price(), 'Missing product data' );
		$updated->set_regular_price( '15' );
		$updated->save();
		break;
	case 'custom-post-type':
		$term = wp_insert_term( 'Mystery', 'tao_genre' );
		wp_set_object_terms( $copy, array( $term['term_id'] ), 'tao_genre' );
		$author = wp_insert_user( array( 'user_login' => 'bookauthor', 'user_pass' => wp_generate_password(), 'role' => 'author' ) );
		wp_set_current_user( $author );
		verify_integration( ! TAO_ScheduleUpdate::publish_post( $copy ), 'Author could publish a page-capability type' );
		wp_set_current_user( 1 );
		break;
	case 'multisite':
		$args = array( 'ID' => $copy );
		wp_schedule_single_event( time() + 600, 'tao_publish_post', $args );
		restore_current_blog();
		verify_integration( ! wp_next_scheduled( 'tao_publish_post', $args ), 'Event leaked to main site' );
		verify_integration( ! TAO_ScheduleUpdate::publish_post( $copy ), 'Published from wrong site' );
		switch_to_blog( $site );
		verify_integration( wp_next_scheduled( 'tao_publish_post', $args ), 'Missing subsite event' );
		break;
}
verify_integration( $id === TAO_ScheduleUpdate::publish_post( $copy ), 'Publication failed' );
verify_integration( 'Updated' === get_the_title( $id ) && ! get_post( $copy ), 'Wrong post state' );
switch ( $scenario ) {
	case 'acf':
		verify_integration( 'After' === get_field( 'subtitle', $id ), 'ACF update missing' );
		break;
	case 'woocommerce':
		verify_integration( 15.0 === (float) wc_get_product( $id )->get_regular_price(), 'Price update missing' );
		break;
	case 'custom-post-type':
		verify_integration( has_term( $term['term_id'], 'tao_genre', $id ), 'Genre missing' );
		break;
	case 'multisite':
		verify_integration( ! wp_next_scheduled( 'tao_publish_post', $args ), 'Subsite event not cleared' );
		restore_current_blog();
		break;
}
echo "PASS $scenario\n";
