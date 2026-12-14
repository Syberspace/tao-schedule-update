<?php
final class MetadataTest extends ScheduledUpdateTestCase {
	public function test_creation_filter_excludes_keys_from_the_deletion_baseline(): void {
		add_post_meta( $this->original, 'live', 'keep' );
		$this->hook( 'TAO_ScheduleUpdate\can_copy_metadata', function ( $allow, $key, $from, $to ) {
			self::assertNotSame( $from, $to );
			return $allow && ( $this->original !== $from || 'live' !== $key );
		}, 4 );
		$copy = $this->createCopy();
		self::assertFalse( metadata_exists( 'post', $copy, 'live' ) );
		self::assertNotContains( 'live', get_post_meta( $copy, '_tao_sc_meta_keys', true ) );
		self::assertSame( $this->original, TAO_ScheduleUpdate::publish_post( $copy ) );
		self::assertSame( 'keep', get_post_meta( $this->original, 'live', true ) );
	}

	public function test_publication_filter_blocks_replacement_and_tracked_deletion(): void {
		foreach ( [ 'replace', 'remove', 'normal' ] as $key ) {
			add_post_meta( $this->original, $key, 'live' );
		}
		$copy = $this->createCopy();
		delete_post_meta( $copy, 'remove' );
		update_post_meta( $copy, 'replace', 'edited' );
		update_post_meta( $copy, 'normal', 'edited' );
		$this->hook( 'TAO_ScheduleUpdate\can_copy_metadata', function ( $allow, $key, $from, $to ) use ( $copy ) {
			self::assertSame( [ $copy, $this->original ], [ $from, $to ] );
			return $allow && 'normal' === $key;
		}, 4 );
		self::assertSame( $this->original, TAO_ScheduleUpdate::publish_post( $copy ) );
		self::assertSame( 'live', get_post_meta( $this->original, 'replace', true ) );
		self::assertSame( 'live', get_post_meta( $this->original, 'remove', true ) );
		self::assertSame( 'edited', get_post_meta( $this->original, 'normal', true ) );
	}

	public function test_incomplete_copy_is_removed_when_pointer_write_fails(): void {
		$this->hook( 'add_post_metadata', static function ( $pre, $id, $key ) use ( &$partial ) {
			if ( 'tao_sc_publish_original' === $key ) {
				$partial = $id;
				return false;
			}
			return $pre;
		}, 3 );

		self::assertFalse( TAO_ScheduleUpdate::create_publishing_post( get_post( $this->original ) ) );
		self::assertIsInt( $partial );
		self::assertNull( get_post( $partial ) );
	}

	public function test_failed_delete_rolls_back_earlier_writes(): void {
		foreach ( [ 'alpha', 'beta' ] as $key ) {
			add_post_meta( $this->original, $key, 'old' );
			add_post_meta( $this->copy, $key, 'new' );
		}
		$attempts = 0;
		$this->hook( 'delete_post_metadata', static function ( $pre, $id, $key ) use ( &$attempts ) {
			if ( in_array( $key, [ 'alpha', 'beta' ], true ) && 2 === ++$attempts ) {
				return false;
			}
			return $pre;
		}, 3 );

		self::assertFalse( TAO_ScheduleUpdate::publish_post( $this->copy ) );
		self::assertSame( [ 'old' ], get_post_meta( $this->original, 'alpha' ) );
		self::assertSame( [ 'old' ], get_post_meta( $this->original, 'beta' ) );
		self::assertNotNull( get_post( $this->copy ) );
	}

	public function test_nested_values_and_empty_strings_survive_publication(): void {
		$value = [ 'path' => [ 'a\b', '', 0, false ] ];
		add_post_meta( $this->copy, 'details', wp_slash( $value ) );
		add_post_meta( $this->copy, 'details', '' );
		self::assertSame( $this->original, TAO_ScheduleUpdate::publish_post( $this->copy ) );
		self::assertSame( [ $value, '' ], get_post_meta( $this->original, 'details' ) );
	}

	public function test_sync_rejects_invalid_endpoints(): void {
		self::assertFalse( TAO_ScheduleUpdate::copy_meta_and_terms( 0, $this->original ) );
		self::assertFalse( TAO_ScheduleUpdate::copy_meta_and_terms( $this->original, $this->original ) );
		self::assertFalse( TAO_ScheduleUpdate::copy_meta_and_terms( $this->copy, PHP_INT_MAX ) );
	}
}
