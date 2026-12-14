<?php
final class AdminInterfaceTest extends ScheduledUpdateTestCase {
	public function test_actions_include_post_scoped_nonces(): void {
		$original = apply_filters( 'post_row_actions', [], get_post( $this->original ) );
		$copy = apply_filters( 'post_row_actions', [], get_post( $this->copy ) );
		self::assertStringContainsString( wp_create_nonce( 'workflow_copy_to_publish' . $this->original ), $original['copy_to_publish'] );
		self::assertStringContainsString( wp_create_nonce( 'workflow_publish_now' . $this->copy ), $copy['publish_now'] );
		self::assertArrayNotHasKey( 'copy_to_publish', $copy );

		update_option( 'tsu_options', [ 'tsu_recursive' => 'on' ] );
		TAO_ScheduleUpdate_Options::load_options();
		$actions = TAO_ScheduleUpdate::page_row_actions( [], get_post( $this->copy ) );
		self::assertArrayHasKey( 'copy_to_publish', $actions );
		$id = TAO_ScheduleUpdate::create_publishing_post( get_post( $this->copy ) );
		self::assertIsInt( $id );
		$this->trackPost( $id );
		self::assertSame( $this->original, (int) get_post_meta( $id, 'tao_sc_publish_original', true ) );
	}

	public function test_draft_page_and_trash_actions(): void {
		$id = wp_insert_post( [ 'post_type' => 'page', 'post_title' => 'Draft' ] );
		$this->trackPost( $id );
		$actions = apply_filters( 'page_row_actions', [], get_post( $id ) );
		self::assertArrayHasKey( 'copy_to_publish', $actions );
		wp_trash_post( $id );
		self::assertSame( [], TAO_ScheduleUpdate::page_row_actions( [], get_post( $id ) ) );
		wp_set_current_user( $this->contributor() );
		self::assertSame( [], TAO_ScheduleUpdate::page_row_actions( [], get_post( $this->copy ) ) );
	}

	public function test_list_table_column_and_states(): void {
		$columns = apply_filters( 'manage_edit-post_columns', [ 'title' => 'Title', 'date' => 'Date' ] );
		self::assertSame( [ 'title', 'tao_publish', 'date' ], array_keys( $columns ) );
		$render = fn() => do_action( 'manage_post_posts_custom_column', 'tao_publish', $this->copy );
		self::assertSame( '', $this->renderHtml( $render ) );
		$stamp = $this->schedule();
		self::assertSame( esc_html( TAO_ScheduleUpdate::get_pubdate( $stamp ) ), $this->renderHtml( $render ) );
		$states = TAO_ScheduleUpdate::display_post_states( [], get_post( $this->copy ) );
		self::assertSame( [ TAO_ScheduleUpdate::$tao_publish_label, 'Original: Original' ], $states );
		self::assertSame( [ 'keep' ], TAO_ScheduleUpdate::display_post_states( [ 'keep' ], PHP_INT_MAX ) );
	}

	public function test_parent_selector_preserves_existing_statuses(): void {
		$defaults = TAO_ScheduleUpdate::parent_dropdown_status( [] );
		self::assertSame( [ 'publish', 'tao_sc_publish' ], $defaults['post_status'] );
		$args = TAO_ScheduleUpdate::parent_dropdown_status( [ 'post_status' => [ 'draft' ] ] );
		self::assertSame( [ 'draft', 'tao_sc_publish' ], $args['post_status'] );
	}

	public function test_editor_controls_follow_post_and_fallback_policy(): void {
		global $wp_meta_boxes;
		$before = $wp_meta_boxes;
		TAO_ScheduleUpdate::add_meta_boxes_page( 'post', get_post( $this->original ) );
		self::assertSame( $before, $wp_meta_boxes );
		$this->noDatePolicy( 'publish' );
		$html = $this->renderHtml( fn() => TAO_ScheduleUpdate::create_meta_box( get_post( $this->copy ) ) );
		self::assertStringNotContainsString( 'tao-clear-date', $html );
		self::assertStringContainsString( '5 minutes', $html );
	}
}
