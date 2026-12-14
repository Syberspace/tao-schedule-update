<?php
use PHPUnit\Framework\Attributes\DataProvider;

final class SchedulingTest extends ScheduledUpdateTestCase {
	public function test_new_schedule_uses_first_occurrence_of_repeated_hour(): void {
		$first = $this->schedule();
		self::assertSame( $first, $this->nextEvent() );
	}

	public function test_edit_keeps_second_occurrence_of_repeated_hour(): void {
		$second = $this->schedule() + HOUR_IN_SECONDS;
		update_post_meta( $this->copy, self::DATE, $second );

		$this->save();

		self::assertSame( $second, $this->nextEvent() );
	}

	public static function invalidTimes(): iterable {
		$year = (int) gmdate( 'Y' ) + 1;
		$gap = strtotime( "second sunday of March $year 12:00 UTC" );
		yield 'impossible date' => [ "31.02.$year", '02', '30' ];
		yield 'spring forward gap' => [ gmdate( 'd.m.Y', $gap ), '02', '30' ];
		yield 'malformed' => [ 'bad', '02', '30' ];
		yield 'invalid minute' => [ "01.09.$year", '01', '99' ];
	}

	#[DataProvider( 'invalidTimes' )]
	public function test_invalid_time_preserves_schedule( string $date, string $hour, string $minute ): void {
		$previous = $this->schedule();
		$_POST[ self::DATE ] = $date;
		$_POST[ self::DATE . '_time_hrs' ] = $hour;
		$_POST[ self::DATE . '_time_mins' ] = $minute;

		$this->captureExit( $this->save(...) );

		self::assertSame( $previous, $this->nextEvent() );
		self::assertSame( $previous, (int) get_post_meta( $this->copy, self::DATE, true ) );
	}

	public function test_failed_reschedule_restores_timestamp_and_can_be_retried(): void {
		$previous = $this->schedule();
		$_POST[ self::DATE . '_time_mins' ] = '35';
		$reject = static fn( $pre, $event ) => $event->timestamp === $previous ? $pre : false;
		$this->hook( 'pre_schedule_event', $reject, 2 );

		$this->captureExit( $this->save(...) );
		self::assertSame( $previous, $this->nextEvent() );
		self::assertSame( $previous, (int) get_post_meta( $this->copy, self::DATE, true ) );

		remove_filter( 'pre_schedule_event', $reject );
		$this->save();
		self::assertSame( $previous + 300, $this->nextEvent() );
	}

	public function test_blank_date_clears_event_and_timestamp(): void {
		$this->schedule();
		$_POST[ self::DATE ] = '';
		$this->save();

		self::assertFalse( $this->nextEvent() );
		self::assertEmpty( get_post_meta( $this->copy, self::DATE, true ) );
	}

	public function test_publish_fallback_requires_a_genuinely_blank_date(): void {
		$this->noDatePolicy( 'publish' );
		$this->fillScheduleForm();
		$_POST[ self::DATE ] = '<b></b>';
		$this->save();
		self::assertFalse( $this->nextEvent() );

		$_POST[ self::DATE ] = '';
		$before = time();
		$this->save();
		self::assertGreaterThanOrEqual( $before + 300, $this->nextEvent() );
		self::assertLessThanOrEqual( time() + 300, $this->nextEvent() );
	}

	public function test_trash_cancels_and_untrash_restores_event(): void {
		$stamp = $this->schedule();
		$_POST = [];
		wp_trash_post( $this->copy );
		self::assertFalse( $this->nextEvent() );

		wp_untrash_post( $this->copy );
		self::assertSame( $stamp, $this->nextEvent() );
		self::assertSame( 'tao_sc_publish', get_post_status( $this->copy ) );
	}

	public function test_unchanged_or_incomplete_form_preserves_event(): void {
		$stamp = $this->schedule();
		$this->hook( 'pre_clear_scheduled_hook', static fn() => false );
		$this->save();
		unset( $_POST[ self::DATE . '_time_mins' ] );
		$_POST[ self::DATE ] = '';
		$this->save();
		self::assertSame( $stamp, $this->nextEvent() );
	}

	public function test_failed_cancellation_keeps_previous_event(): void {
		$stamp = $this->schedule();
		$this->hook( 'pre_clear_scheduled_hook', static fn() => false );
		$_POST[ self::DATE ] = '';
		$this->captureExit( $this->save(...) );
		self::assertSame( $stamp, $this->nextEvent() );
	}

	public function test_failed_timestamp_write_removes_replacement_event(): void {
		$stamp = $this->schedule();
		$this->hook( 'update_post_metadata', static fn( $pre, $id, $key ) => self::DATE === $key ? false : $pre, 3 );
		$_POST[ self::DATE . '_time_mins' ] = '35';
		$this->captureExit( $this->save(...) );
		self::assertSame( $stamp, $this->nextEvent() );
		self::assertFalse( wp_get_scheduled_event( 'tao_publish_post', [ 'ID' => $this->copy ], $stamp + 300 ) );
	}

	public function test_past_date_obeys_no_publish_policy(): void {
		$this->schedule();
		$_POST[ self::DATE ] = '01.01.2000';
		$this->save();
		self::assertFalse( $this->nextEvent() );
	}

	public function test_half_hour_dst_gap_rejects_nonexistent_local_time(): void {
		update_option( 'timezone_string', 'Australia/Lord_Howe' );
		$this->fillScheduleForm();
		$year = (int) gmdate( 'Y' ) + 1;
		$_POST[ self::DATE ] = gmdate( 'd.m.Y', strtotime( "first sunday of October $year UTC" ) );
		$_POST[ self::DATE . '_time_hrs' ] = '02';
		$_POST[ self::DATE . '_time_mins' ] = '15';
		$this->captureExit( $this->save(...) );
		self::assertFalse( $this->nextEvent() );
	}
}
