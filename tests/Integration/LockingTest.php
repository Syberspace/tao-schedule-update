<?php
final class LockingTest extends WordPressTestCase {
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
}
