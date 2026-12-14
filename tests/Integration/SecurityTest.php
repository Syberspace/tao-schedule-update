<?php
final class SecurityTest extends WordPressTestCase {
	public function test_settings_discard_invalid_and_unrecognized_values(): void {
		$input = [ 'tsu_visible' => [], 'tsu_nodate' => 'bogus', 'extra' => 'bad' ];
		self::assertSame( [ 'tsu_nodate' => 'nothing' ], TAO_ScheduleUpdate_Options::sanitize( $input ) );
	}

	public function test_copy_cannot_be_used_as_another_destination(): void {
		self::assertTrue( is_protected_meta( 'tao_sc_publish_original', 'post' ) );
		self::assertFalse( TAO_ScheduleUpdate::create_publishing_post( get_post( $this->copy ) ) );
	}

	public function test_schedule_nonce_is_required_and_scoped_to_copy(): void {
		$this->fillScheduleForm();
		unset( $_POST['tao_sc_publish_nonce'] );
		$this->save();
		self::assertFalse( $this->nextEvent() );

		$_POST['tao_sc_publish_nonce'] = wp_create_nonce( 'tao_schedule_' . $this->original );
		$this->save();
		self::assertFalse( $this->nextEvent() );
	}

	public function test_direct_publish_cannot_bypass_workflow(): void {
		wp_update_post( [ 'ID' => $this->copy, 'post_status' => 'publish' ] );
		self::assertSame( 'tao_sc_publish', get_post_status( $this->copy ) );
	}

	public function test_ajax_rejects_missing_nonce(): void {
		$_REQUEST = [ 'postid' => (string) $this->copy ];
		self::assertSame( '', $this->captureExit( TAO_ScheduleUpdate::load_pubdate(...), 403 ) );
	}

	public function test_malformed_admin_nonce_is_forbidden(): void {
		$_REQUEST = [ 'post' => (string) $this->copy, 'n' => [] ];
		$this->captureExit( TAO_ScheduleUpdate::admin_action_workflow_publish_now(...), 403 );
	}

	public function test_contributor_cannot_manage_own_pending_publication(): void {
		$user = $this->contributor();
		wp_update_post( [ 'ID' => $this->copy, 'post_author' => $user ] );
		wp_set_current_user( $user );
		$_REQUEST = [
			'postid' => (string) $this->copy,
			'_ajax_nonce' => wp_create_nonce( 'load_pubdate' ),
		];

		self::assertFalse( current_user_can( 'edit_post', $this->copy ) );
		$this->captureExit( TAO_ScheduleUpdate::load_pubdate(...), 403 );
		$this->fillScheduleForm();
		$this->save();
		self::assertFalse( $this->nextEvent() );
		self::assertFalse( TAO_ScheduleUpdate::publish_post( $this->copy ) );
		self::assertFalse( TAO_ScheduleUpdate::create_publishing_post( get_post( $this->original ) ) );
	}
}
