<?php
final class CronTest extends ScheduledUpdateTestCase {
	protected function setUp(): void {
		parent::setUp();
		delete_post_meta( $this->copy, '_tao_sc_meta_keys' );
		wp_set_current_user( 0 );
		$this->hook( 'wp_doing_cron', static fn() => true );
	}

	private function runLegacyEvent( int $timestamp ): void {
		update_post_meta( $this->copy, self::DATE, $timestamp );
		do_action_ref_array( 'tao_publish_post', [ 'ID' => $this->copy ] );
	}

	public function test_stale_event_cannot_publish_early(): void {
		$this->runLegacyEvent( time() + 600 );
		self::assertNotNull( get_post( $this->copy ) );
	}

	public function test_revoked_authority_blocks_publication(): void {
		update_post_meta( $this->copy, '_edit_last', $this->contributor() );
		$this->runLegacyEvent( time() - 10 );
		self::assertNotNull( get_post( $this->copy ) );
	}

	public function test_due_legacy_event_publishes_and_preserves_kses(): void {
		$kses = has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		$this->runLegacyEvent( time() - 10 );
		self::assertNull( get_post( $this->copy ) );
		self::assertSame( $kses, has_filter( 'content_save_pre', 'wp_filter_post_kses' ) );
	}
}
