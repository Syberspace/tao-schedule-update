<?php
final class TaxonomyTest extends ScheduledUpdateTestCase {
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
