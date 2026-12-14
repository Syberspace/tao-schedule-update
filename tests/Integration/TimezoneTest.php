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

	public function test_fractional_offset_west_of_utc(): void {
		update_option( 'timezone_string', '' );
		$this->hook( 'pre_option_gmt_offset', static fn() => -3.5 );
		self::assertStringContainsString( 'UTC-0330', TAO_ScheduleUpdate::get_pubdate( time() ) );
	}
}
