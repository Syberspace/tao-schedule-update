<?php
final class LockingTest extends ScheduledUpdateTestCase {
	private function claim( int $seconds = HOUR_IN_SECONDS ): string {
		return ( time() + $seconds ) . ':' . wp_generate_uuid4();
	}

	public function test_siblings_respect_the_same_lock_without_copying_it(): void {
		$owner = $this->claim();
		add_post_meta( $this->original, self::LOCK, $owner );
		$sibling = $this->createCopy();

		self::assertFalse( metadata_exists( 'post', $sibling, self::LOCK ) );
		self::assertFalse( TAO_ScheduleUpdate::publish_post( $this->copy ) );
		self::assertFalse( TAO_ScheduleUpdate::publish_post( $sibling ) );
		self::assertNotNull( get_post( $this->copy ) );
		self::assertSame( [ $owner ], get_post_meta( $this->original, self::LOCK ) );
	}

	public function test_simultaneous_claim_releases_only_our_token(): void {
		$other = $this->claim();
		// Insert between the uniqueness check and ownership verification.
		$this->hook( 'added_post_meta', function ( $mid, $object, $key, $value ) use ( $other ) {
			if ( $this->original === $object && self::LOCK === $key && $value !== $other ) {
				add_post_meta( $object, $key, $other );
			}
		}, 4 );

		self::assertFalse( TAO_ScheduleUpdate::publish_post( $this->copy ) );
		self::assertNotNull( get_post( $this->copy ) );
		self::assertSame( [ $other ], get_post_meta( $this->original, self::LOCK ) );
	}

	public function test_stale_lock_recovery_blocks_reentrant_publication(): void {
		add_post_meta( $this->original, self::LOCK, $this->claim( -1 ) );
		$nested = null;
		$hook = 'TAO_ScheduleUpdate\before_publish_post';
		$callback = function () use ( &$nested, &$callback, $hook ) {
			remove_action( $hook, $callback );
			$nested = TAO_ScheduleUpdate::publish_post( $this->copy );
		};
		$this->hook( $hook, $callback );

		self::assertSame( $this->original, TAO_ScheduleUpdate::publish_post( $this->copy ) );
		self::assertFalse( $nested );
		self::assertFalse( metadata_exists( 'post', $this->original, self::LOCK ) );
	}

	public function test_malformed_claim_is_never_treated_as_expired(): void {
		add_post_meta( $this->original, self::LOCK, 'invalid' );
		self::assertFalse( TAO_ScheduleUpdate::publish_post( $this->copy ) );
		self::assertSame( 'invalid', get_post_meta( $this->original, self::LOCK, true ) );
	}

	public function test_lock_write_failure_retains_copy(): void {
		$this->hook( 'add_post_metadata', static fn( $pre, $id, $key ) => self::LOCK === $key ? false : $pre, 3 );
		self::assertFalse( TAO_ScheduleUpdate::publish_post( $this->copy ) );
		self::assertNotNull( get_post( $this->copy ) );
	}

	public function test_destination_lost_during_claim_aborts_publication(): void {
		$this->hook( 'added_post_meta', function ( $mid, $id, $key ) {
			if ( self::LOCK === $key ) {
				delete_post_meta( $this->copy, 'tao_sc_publish_original' );
			}
		}, 3 );
		self::assertFalse( TAO_ScheduleUpdate::publish_post( $this->copy ) );
		self::assertNotNull( get_post( $this->copy ) );
		self::assertFalse( metadata_exists( 'post', $this->original, self::LOCK ) );
	}
}
