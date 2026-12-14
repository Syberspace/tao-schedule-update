<?php
final class InitializationTest extends WordPressTestCase {
	public function test_public_type_registration_and_status_visibility(): void {
		$type = 'tao_test_book';
		$columns = [ TAO_ScheduleUpdate::class, 'manage_pages_columns' ];
		$content = [ TAO_ScheduleUpdate::class, 'manage_pages_custom_column' ];
		$status = get_post_status_object( 'tao_sc_publish' );
		self::assertFalse( $status->public );
		self::assertTrue( $status->protected );
		self::assertTrue( $status->show_in_admin_all_list );
		self::assertSame( PHP_INT_MAX, has_action( 'init', [ TAO_ScheduleUpdate::class, 'init' ] ) );

		register_post_type( $type, [ 'public' => true ] );
		try {
			update_option( 'tsu_options', [ 'tsu_visible' => 'on' ] );
			TAO_ScheduleUpdate_Options::load_options();
			TAO_ScheduleUpdate::init();

			$visible = get_post_status_object( 'tao_sc_publish' );
			self::assertTrue( $visible->public );
			self::assertTrue( $visible->publicly_queryable );
			self::assertSame( ! is_admin(), $visible->exclude_from_search );
			self::assertSame( TAO_ScheduleUpdate::$tao_publish_label, $visible->label );
			self::assertSame( 10, has_filter( "manage_edit-{$type}_columns", $columns ) );
			self::assertSame( 10, has_action( "manage_{$type}_posts_custom_column", $content ) );
		} finally {
			remove_filter( "manage_edit-{$type}_columns", $columns );
			remove_action( "manage_{$type}_posts_custom_column", $content );
			unregister_post_type( $type );
			$this->noDatePolicy( 'nothing' );
			TAO_ScheduleUpdate::register_post_status();
		}
	}
}
