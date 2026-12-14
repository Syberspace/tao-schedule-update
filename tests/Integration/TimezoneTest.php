<?php
use PHPUnit\Framework\Attributes\DataProvider;

final class TimezoneTest extends WordPressTestCase {
	public static function offsets(): iterable {
		yield 'Kathmandu' => [ 'Asia/Kathmandu', 'UTC+0545' ];
		yield 'Newfoundland winter' => [ 'America/St_Johns', 'UTC-0330' ];
		yield 'Lord Howe summer' => [ 'Australia/Lord_Howe', 'UTC+1100' ];
	}

	#[DataProvider( 'offsets' )]
	public function test_fractional_timezones( string $zone, string $offset ): void {
		update_option( 'timezone_string', $zone );
		self::assertStringContainsString( $offset, TAO_ScheduleUpdate::get_pubdate( strtotime( '2025-01-15 UTC' ) ) );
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
