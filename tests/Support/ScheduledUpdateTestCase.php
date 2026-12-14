<?php
abstract class ScheduledUpdateTestCase extends WordPressTestCase {
	protected const DATE = 'tao_sc_publish_pubdate';
	protected const LOCK = '_tao_sc_publish_lock';
	protected int $original;
	protected int $copy;

	protected function setUp(): void {
		parent::setUp();
		$id = wp_insert_post( [
			'post_title' => 'Original',
			'post_status' => 'publish',
			'post_content' => wp_slash( 'a\b' ),
		], true );
		self::assertIsInt( $id );
		$this->original = $id;
		$this->trackPost( $id );
		$this->prepareOriginal();
		$this->copy = $this->createCopy();
	}

	protected function prepareOriginal(): void {}

	protected function createCopy(): int {
		$id = TAO_ScheduleUpdate::create_publishing_post( get_post( $this->original ) );
		self::assertIsInt( $id );
		$this->trackPost( $id );
		return $id;
	}

	protected function trackPost( int $id ): void {
		$this->cleanup[] = static function () use ( $id ) {
			wp_clear_scheduled_hook( 'tao_publish_post', [ 'ID' => $id ] );
			wp_delete_post( $id, true );
		};
	}

	protected function category(): int {
		$term = wp_insert_term( wp_generate_uuid4(), 'category' );
		self::assertIsArray( $term );
		$id = $term['term_id'];
		$this->cleanup[] = static fn() => wp_delete_term( $id, 'category' );
		return $id;
	}

	protected function nextEvent(): int|false {
		return wp_next_scheduled( 'tao_publish_post', [ 'ID' => $this->copy ] );
	}

	protected function fillScheduleForm(): int {
		$stamp = strtotime( 'first sunday of November ' . ( (int) gmdate( 'Y' ) + 1 ) . ' 05:30 UTC' );
		$_POST = [
			self::DATE => gmdate( 'd.m.Y', $stamp ),
			self::DATE . '_time_hrs' => '01',
			self::DATE . '_time_mins' => '30',
			'tao_sc_publish_nonce' => wp_create_nonce( 'tao_schedule_' . $this->copy ),
		];
		return $stamp;
	}

	protected function schedule(): int {
		$stamp = $this->fillScheduleForm();
		$this->save();
		return $stamp;
	}

	protected function save(): void {
		TAO_ScheduleUpdate::save_meta( $this->copy, get_post( $this->copy ) );
	}

	protected function captureExit( callable $action, int $status = 0 ): string {
		return $this->renderHtml( static function () use ( $action, $status ) {
			try {
				$action();
				self::fail( 'Expected wp_die()' );
			} catch ( WordPressExit $exit ) {
				self::assertSame( $status, $exit->getCode(), $exit->getMessage() );
			}
		} );
	}
}
