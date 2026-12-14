<?php
use PHPUnit\Framework\TestCase;

final class WordPressExit extends RuntimeException {}

abstract class WordPressTestCase extends TestCase {
	public static DeprecationReporter $report;
	protected array $cleanup = [];

	public static function setUpBeforeClass(): void {
		if ( ! isset( self::$report ) ) {
			throw new RuntimeException( 'Set TAO_WP_ROOT to a disposable WordPress site.' );
		}
	}

	protected function setUp(): void {
		error_reporting( E_ALL );
		set_error_handler( self::$report->handle(...) );
		$user = get_current_user_id();
		$request = [ $_POST, $_GET, $_REQUEST ];
		$this->cleanup[] = static function () use ( $user, $request ) {
			wp_set_current_user( $user );
			[ $_POST, $_GET, $_REQUEST ] = $request;
		};
		$_POST = $_GET = $_REQUEST = [];
		wp_set_current_user( 1 );

		$zone = get_option( 'timezone_string' );
		$options = get_option( 'tsu_options' );
		$this->cleanup[] = static function () use ( $zone, $options ) {
			update_option( 'timezone_string', $zone );
			false === $options ? delete_option( 'tsu_options' ) : update_option( 'tsu_options', $options );
			TAO_ScheduleUpdate_Options::load_options();
		};
		update_option( 'timezone_string', 'America/New_York' );
		$this->noDatePolicy( 'nothing' );
		$this->hook( 'wp_die_handler', static fn() => static function ( $message, $title, $args ) {
			throw new WordPressExit( (string) $message, (int) ( $args['response'] ?? 0 ) );
		} );
	}

	protected function tearDown(): void {
		try {
			wp_set_current_user( 1 );
			$_POST = $_REQUEST = [];
			foreach ( array_reverse( $this->cleanup ) as $cleanup ) {
				$cleanup();
			}
		} finally {
			restore_error_handler();
		}
	}

	protected function hook( string $name, Closure $callback, int $arguments = 1 ): void {
		add_filter( $name, $callback, 10, $arguments );
		$this->cleanup[] = static fn() => remove_filter( $name, $callback );
	}

	protected function contributor(): int {
		$id = wp_insert_user( [
			'user_login' => wp_generate_uuid4(),
			'user_pass' => wp_generate_password(),
			'role' => 'contributor',
		] );
		self::assertIsInt( $id );
		$this->cleanup[] = static fn() => wp_delete_user( $id, 1 );
		return $id;
	}

	protected function noDatePolicy( string $value ): void {
		update_option( 'tsu_options', [ 'tsu_nodate' => $value ] );
		TAO_ScheduleUpdate_Options::load_options();
	}

	protected function renderHtml( callable $render ): string {
		ob_start();
		try {
			$render();
			return ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}
}
