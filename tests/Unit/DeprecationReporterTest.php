<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DeprecationReporterTest extends TestCase {
	private const PLUGIN = '/site/wp-content/plugins/tao-schedule-update';
	private const CORE = '/site/wp-includes/plugin.php';

	protected function setUp(): void {
		error_reporting( E_ALL );
	}

	public function test_external_deprecations_are_counted_and_grouped(): void {
		$report = new DeprecationReporter( '/site', self::PLUGIN );
		$report->handle( E_DEPRECATED, 'repeated', self::CORE, 10 );
		$report->handle( E_DEPRECATED, 'repeated', self::CORE, 10 );
		$report->handle( E_USER_DEPRECATED, 'other', '/site/wp-content/plugins/other/main.php', 20 );

		self::assertStringContainsString( '2 unique / 3 occurrences', $report->summary() );
	}

	public static function strictErrors(): iterable {
		yield 'core warning' => [ E_WARNING, self::CORE ];
		yield 'core notice' => [ E_USER_NOTICE, self::CORE ];
		yield 'external warning' => [ E_USER_WARNING, '/site/wp-content/plugins/other/main.php' ];
		yield 'plugin options' => [ E_DEPRECATED, self::PLUGIN . '/options.php' ];
		yield 'plugin API' => [ E_USER_DEPRECATED, self::PLUGIN . '/tao-schedule-update.php' ];
		yield 'test' => [ E_DEPRECATED, __FILE__ ];
		yield 'unknown' => [ E_DEPRECATED, '/unknown.php' ];
	}

	#[DataProvider( 'strictErrors' )]
	public function test_strict_errors_retain_severity( int $level, string $file ): void {
		$report = new DeprecationReporter( '/site', self::PLUGIN );
		try {
			$report->handle( $level, 'strict', $file, 42 );
			self::fail( 'Expected an error' );
		} catch ( ErrorException $error ) {
			self::assertSame( $level, $error->getSeverity() );
		}
	}
}
