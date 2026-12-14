<?php
final class TaxonomyTest extends ScheduledUpdateTestCase {
	public function test_excluded_categories_survive_creation_failure_and_retry(): void {
		$category = $this->category();
		wp_set_object_terms( $this->original, [ $category ], 'category' );
		$pairs = [];
		$this->hook( 'TAO_ScheduleUpdate\can_copy_taxonomy', static function ( $allow, $name, $from, $to ) use ( &$pairs ) {
			if ( 'category' !== $name ) {
				return $allow;
			}
			$pairs[] = [ $from, $to ];
			return false;
		}, 4 );
		$copy = $this->createCopy();
		self::assertFalse( has_term( $category, 'category', $copy ) );
		$this->hook( 'set_object_terms', function ( $id, $terms, $ids, $name ) use ( $category ) {
			// WordPress reapplies the live categories on wp_update_post().
			if ( $this->original === $id && 'category' === $name ) {
				self::assertSame( [ $category ], array_map( 'intval', $terms ) );
			}
		}, 4 );
		$reject = static fn() => true;
		$this->hook( 'wp_insert_post_empty_content', $reject );
		self::assertFalse( TAO_ScheduleUpdate::publish_post( $copy ) );
		remove_filter( 'wp_insert_post_empty_content', $reject );
		self::assertSame( $this->original, TAO_ScheduleUpdate::publish_post( $copy ) );
		self::assertTrue( has_term( $category, 'category', $this->original ) );
		self::assertSame( [ [ $this->original, $copy ], [ $copy, $this->original ], [ $copy, $this->original ] ], $pairs );
	}

	public function test_removal_and_assignment_across_taxonomies(): void {
		$category = $this->category();
		$tag = wp_insert_term( wp_generate_uuid4(), 'post_tag' )['term_id'];
		try {
			wp_set_object_terms( $this->original, [ $tag ], 'post_tag' );
			wp_set_object_terms( $this->copy, [ $category ], 'category' );
			self::assertSame( $this->original, TAO_ScheduleUpdate::publish_post( $this->copy ) );
			self::assertTrue( has_term( $category, 'category', $this->original ) );
			self::assertFalse( has_term( $tag, 'post_tag', $this->original ) );
		} finally {
			wp_delete_term( $tag, 'post_tag' );
		}
	}

	public function test_term_disappearing_before_assignment_restores_previous_categories(): void {
		$old = $this->category();
		wp_set_object_terms( $this->original, [ $old ], 'category' );
		// Simulate a stale snapshot referring to an ID WordPress can no longer assign.
		$this->hook( 'get_object_terms', function ( $terms, $objects, $taxonomies, $args ) {
			if ( 'ids' === ( $args['fields'] ?? null ) && in_array( $this->copy, (array) $objects )
				&& in_array( 'category', (array) $taxonomies, true ) ) {
				return [ PHP_INT_MAX ];
			}
			return $terms;
		}, 4 );

		self::assertFalse( TAO_ScheduleUpdate::publish_post( $this->copy ) );
		self::assertTrue( has_term( $old, 'category', $this->original ) );
		self::assertNotNull( get_post( $this->copy ) );
	}
}
