<?php
final class BlockEditorTest extends ScheduledUpdateTestCase {
	private function request( array $changes = [], bool $editor = true ): WP_REST_Response {
		$request = new WP_REST_Request( $changes ? 'POST' : 'GET', rest_get_route_for_post( $this->copy ) );
		$request->set_query_params( [ 'context' => 'edit' ] );
		$request->set_body_params( $changes );
		if ( $editor ) {
			$request->set_header( 'X-TAO-Editor', '1' );
		}
		return rest_do_request( $request );
	}

	private function future(): array {
		return [ 'status' => 'future', 'date' => ( (int) gmdate( 'Y' ) + 1 ) . '-07-10T14:25:00' ];
	}

	public function test_native_schedule_edit_and_cancel_keep_the_original_live(): void {
		$first = $this->future();
		self::assertSame( 'draft', $this->request()->get_data()['status'] );
		$result = $this->request( $first + [ 'title' => 'Updated' ] );
		self::assertSame( 200, $result->get_status() );
		self::assertSame( 'future', $result->get_data()['status'] );
		self::assertSame( $first['date'], $this->request()->get_data()['date'] );
		self::assertStringEndsWith( '18:25:00', $result->get_data()['date_gmt'] );
		self::assertSame( strtotime( $result->get_data()['date_gmt'] . ' UTC' ), $this->nextEvent() );
		self::assertSame( 'tao_sc_publish', $this->request( [], false )->get_data()['status'] );
		self::assertFalse( wp_next_scheduled( 'publish_future_post', [ $this->copy ] ) );
		self::assertSame( 'publish', get_post_status( $this->original ) );
		self::assertSame( 'Original', get_the_title( $this->original ) );
		self::assertSame( 'Updated', get_the_title( $this->copy ) );

		$next = $this->nextEvent() + 3600;
		$this->request( [ 'date' => wp_date( 'Y-m-d\TH:i:s', $next ) ] );
		$this->request( [ 'content' => 'Keep the release time' ] );
		self::assertSame( $next, $this->nextEvent() );
		self::assertSame( 'draft', $this->request( [ 'status' => 'draft', 'date' => null ] )->get_data()['status'] );
		self::assertFalse( $this->nextEvent() );
		self::assertNull( $this->request()->get_data()['date'] );
		self::assertSame( 'tao_sc_publish', get_post_status( $this->copy ) );
	}

	public function test_tentative_draft_date_requires_confirmation(): void {
		$date = $this->future()['date'];
		$this->request( [ 'date' => $date, 'status' => 'draft' ] );
		self::assertFalse( $this->nextEvent() );
		self::assertSame( $date, $this->request()->get_data()['date'] );
		self::assertSame( 'future', $this->request( [ 'status' => 'future' ] )->get_data()['status'] );
		self::assertSame( $date, wp_date( 'Y-m-d\TH:i:s', $this->nextEvent() ) );
		$this->request( [ 'status' => 'draft' ] );
		self::assertNull( $this->request()->get_data()['date'] );
		self::assertFalse( $this->nextEvent() );
	}

	public function test_undated_save_honors_the_five_minute_policy_but_cancel_wins(): void {
		$this->noDatePolicy( 'publish' );
		$before = time();
		$this->request( [ 'title' => 'Edited without a date' ] );
		self::assertGreaterThanOrEqual( $before + 300, $this->nextEvent() );
		$this->request( [ 'status' => 'draft' ] );
		self::assertFalse( $this->nextEvent() );
	}

	public function test_schedule_is_not_written_if_content_save_fails(): void {
		$this->hook( 'wp_insert_post_empty_content', static fn() => true );
		self::assertGreaterThanOrEqual( 400, $this->request( $this->future() )->get_status() );
		self::assertFalse( $this->nextEvent() );
	}

	public function test_only_copy_gets_native_editor_assets(): void {
		global $post, $wp_scripts, $current_screen;
		$before = [ $post, $wp_scripts, $current_screen ];
		$wp_scripts = null;
		try {
			set_current_screen( 'post' );
			$wasBlockEditor = $current_screen->is_block_editor();
			$current_screen->is_block_editor( true );
			$post = get_post( $this->original );
			TAO_ScheduleUpdate::block_editor();
			self::assertFalse( wp_script_is( 'tao-block-editor' ) );
			$post = get_post( $this->copy );
			TAO_ScheduleUpdate::block_editor();
			TAO_ScheduleUpdate::add_meta_boxes_page( 'post', $post );
			self::assertTrue( wp_script_is( 'tao-block-editor' ) );
			self::assertFalse( wp_script_is( 'tao_sc_publish-datepicker.js' ) );
		} finally {
			$current_screen->is_block_editor( $wasBlockEditor );
			[ $post, $wp_scripts, $current_screen ] = $before;
		}
	}

	public function test_invalid_or_failed_changes_keep_the_existing_event(): void {
		$old = $this->schedule();
		$_POST = [];
		$gap = strtotime( 'second sunday of March ' . ( (int) gmdate( 'Y' ) + 1 ) . ' 12:00 UTC' );
		foreach ( [ gmdate( 'Y-m-d', $gap ) . 'T02:30:00', '2000-01-01T10:00:00' ] as $date ) {
			self::assertSame( 400, $this->request( [ 'date' => $date, 'title' => 'Invalid' ] )->get_status() );
			self::assertSame( $old, $this->nextEvent() );
		}
		self::assertSame( 'Original', get_the_title( $this->copy ) );
		$this->hook( 'pre_schedule_event', static fn( $pre, $event ) => $event->timestamp === $old ? $pre : false, 2 );
		self::assertSame( 500, $this->request( $this->future() )->get_status() );
		self::assertSame( $old, $this->nextEvent() );
		self::assertSame( $old, (int) get_post_meta( $this->copy, self::DATE, true ) );
	}

	public function test_editor_marker_never_grants_permission_or_publishes_a_duplicate(): void {
		self::assertSame( 400, $this->request( [ 'status' => 'publish' ] )->get_status() );
		wp_set_current_user( $this->contributor() );
		self::assertSame( 403, $this->request( $this->future() )->get_status() );
		self::assertFalse( $this->nextEvent() );
		self::assertSame( 'tao_sc_publish', get_post_status( $this->copy ) );
	}
}
