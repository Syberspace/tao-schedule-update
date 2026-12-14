<?php
use PHPUnit\Framework\Attributes\DataProvider;

final class PublishingTest extends ScheduledUpdateTestCase {
	protected function prepareOriginal(): void {
		add_post_meta( $this->original, '_edit_lock', 'keep' );
		add_post_meta( $this->original, 'remove_me', 'old' );
		add_post_meta( $this->original, 'multi', wp_slash( [ 'a\b' ] ) );
		add_post_meta( $this->original, 'multi', 'second' );
	}

	public function test_copy_preserves_slashes_and_multiple_values_but_omits_edit_lock(): void {
		self::assertSame( 'a\b', get_post( $this->copy )->post_content );
		self::assertSame( [ [ 'a\b' ], 'second' ], get_post_meta( $this->copy, 'multi' ) );
		self::assertFalse( metadata_exists( 'post', $this->copy, '_edit_lock' ) );
	}

	private function editCopy(): int {
		$this->schedule();
		$_POST = [];
		wp_update_post( [ 'ID' => $this->copy, 'post_title' => 'Updated' ] );
		delete_post_meta( $this->copy, 'remove_me' );
		add_post_meta( $this->copy, 'copied', 'yes' );
		add_post_meta( $this->original, 'new_field', 'keep' );
		$category = $this->category();
		self::assertIsArray( wp_set_object_terms( $this->copy, [ $category ], 'category' ) );
		return $category;
	}

	public function test_publish_applies_edits_and_preserves_original_only_fields(): void {
		$category = $this->editCopy();

		self::assertSame( $this->original, TAO_ScheduleUpdate::publish_post( $this->copy ) );

		self::assertSame( 'Updated', get_the_title( $this->original ) );
		self::assertTrue( has_term( $category, 'category', $this->original ) );
		self::assertSame( 'keep', get_post_meta( $this->original, 'new_field', true ) );
		self::assertSame( 'keep', get_post_meta( $this->original, '_edit_lock', true ) );
		self::assertSame( 'yes', get_post_meta( $this->original, 'copied', true ) );
		self::assertSame( [ [ 'a\b' ], 'second' ], get_post_meta( $this->original, 'multi' ) );
		self::assertFalse( metadata_exists( 'post', $this->original, 'remove_me' ) );
		self::assertFalse( metadata_exists( 'post', $this->original, self::DATE ) );
		self::assertNull( get_post( $this->copy ) );
		self::assertFalse( $this->nextEvent() );
	}

	public static function publicationPreferences(): iterable {
		yield 'legacy settings' => [ [], true, true ];
		yield 'combined opt-out' => [ [ 'tsu_preserve_original' => 'off' ], false, false ];
		foreach ( [ 'on', 'off' ] as $author ) {
			foreach ( [ 'on', 'off' ] as $date ) {
				yield "author $author, date $date" => [
					[ 'tsu_preserve_author' => $author, 'tsu_preserve_date' => $date ],
					'on' === $author,
					'on' === $date,
				];
			}
		}
	}

	#[DataProvider( 'publicationPreferences' )]
	public function test_publication_uses_current_author_and_date_preference( array $settings, bool $keepAuthor, bool $keepDate ): void {
		update_option( 'tsu_options', $settings );
		TAO_ScheduleUpdate_Options::load_options();
		$author = $this->contributor();
		// The second 01:30 in New York after daylight saving time ends.
		wp_update_post( [
			'ID' => $this->original,
			'post_author' => $author,
			'post_date' => '2021-11-07 01:30:00',
			'post_date_gmt' => '2021-11-07 06:30:00',
		] );
		$start = time();
		self::assertSame( $this->original, TAO_ScheduleUpdate::publish_post( $this->copy ) );
		$post = get_post( $this->original );
		self::assertSame( $keepAuthor ? $author : 1, (int) $post->post_author );
		if ( $keepDate ) {
			self::assertSame( '2021-11-07 01:30:00', $post->post_date );
			self::assertSame( '2021-11-07 06:30:00', $post->post_date_gmt );
		} else {
			self::assertGreaterThanOrEqual( $start, strtotime( $post->post_date_gmt . ' UTC' ) );
			self::assertSame( get_date_from_gmt( $post->post_date_gmt ), $post->post_date );
		}
	}

	public static function failures(): iterable {
		yield 'taxonomy read' => [ 'get_object_terms', static fn() => new WP_Error( 'read_failed' ) ];
		yield 'post update' => [ 'wp_insert_post_empty_content', static fn() => true ];
		yield 'metadata write' => [
			'add_post_metadata',
			static fn( $value, $object, $key ) => 'copied' === $key ? false : $value,
		];
	}

	#[DataProvider( 'failures' )]
	public function test_failed_publication_preserves_retry_and_rolls_back( string $hook, Closure $failure ): void {
		$category = $this->editCopy();
		$event = $this->nextEvent();
		self::assertIsInt( $event );
		$this->hook( $hook, $failure, 3 );

		$result = TAO_ScheduleUpdate::publish_post( $this->copy );
		remove_filter( $hook, $failure );

		self::assertFalse( $result );
		self::assertNotNull( get_post( $this->copy ) );
		self::assertSame( $event, $this->nextEvent() );
		self::assertSame( 'old', get_post_meta( $this->original, 'remove_me', true ) );
		self::assertFalse( has_term( $category, 'category', $this->original ) );
		self::assertFalse( metadata_exists( 'post', $this->original, self::LOCK ) );
	}

	public function test_missing_original_leaves_copy_available_for_recovery(): void {
		wp_delete_post( $this->original, true );
		self::assertIsArray( TAO_ScheduleUpdate::display_post_states( [], get_post( $this->copy ) ) );
		self::assertFalse( TAO_ScheduleUpdate::publish_post( $this->copy ) );
		self::assertNotNull( get_post( $this->copy ) );
	}

	public static function invalidDates(): iterable {
		yield 'non-string' => [ [] ];
		yield 'null byte' => [ "2025-01-01\0" ];
		yield 'impossible day' => [ '2025-02-30 15:00:00' ];
	}

	#[DataProvider( 'invalidDates' )]
	public function test_invalid_filtered_date_preserves_copy( mixed $value ): void {
		$this->hook( 'TAO_ScheduleUpdate\publish_post_date', static fn() => $value );
		self::assertFalse( TAO_ScheduleUpdate::publish_post( $this->copy ) );
		self::assertNotNull( get_post( $this->copy ) );
	}

	public function test_filtered_local_date_converts_to_gmt(): void {
		$this->hook( 'TAO_ScheduleUpdate\publish_post_date', static fn() => '2025-01-15 09:00:00' );
		self::assertSame( $this->original, TAO_ScheduleUpdate::publish_post( $this->copy ) );
		self::assertSame( '2025-01-15 14:00:00', get_post( $this->original )->post_date_gmt );
	}

	public function test_cleanup_failure_is_reported_after_original_changes(): void {
		$this->editCopy();
		$this->hook( 'pre_delete_post', fn( $pre, $post ) => $post->ID === $this->copy ? false : $pre, 2 );
		self::assertFalse( TAO_ScheduleUpdate::publish_post( $this->copy ) );
		self::assertSame( 'Updated', get_the_title( $this->original ) );
		self::assertNotNull( get_post( $this->copy ) );
		self::assertFalse( metadata_exists( 'post', $this->original, self::LOCK ) );
	}
}
