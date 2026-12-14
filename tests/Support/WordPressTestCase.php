<?php
use PHPUnit\Framework\TestCase;

final class WordPressExit extends RuntimeException {}

abstract class WordPressTestCase extends TestCase {
	public static DeprecationReporter $report;
	protected const DATE = 'tao_sc_publish_pubdate';
	protected const LOCK = '_tao_sc_publish_lock';
	protected int $original;
	protected int $copy;
	private array $cleanup = [];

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

		// Read the stored offset without the timezone_string override.
		$zone = get_option( 'timezone_string' );
		update_option( 'timezone_string', '' );
		$offset = get_option( 'gmt_offset' );
		$options = get_option( 'tsu_options' );
		$this->cleanup[] = static function () use ( $zone, $offset, $options ) {
			update_option( 'timezone_string', '' );
			update_option( 'gmt_offset', $offset );
			update_option( 'timezone_string', $zone );
			false === $options ? delete_option( 'tsu_options' ) : update_option( 'tsu_options', $options );
			TAO_ScheduleUpdate_Options::load_options();
		};
		update_option( 'timezone_string', 'America/New_York' );
		$this->noDatePolicy( 'nothing' );
		$this->hook( 'wp_die_handler', static fn() => static function ( $message, $title, $args ) {
			throw new WordPressExit( (string) $message, (int) ( $args['response'] ?? 0 ) );
		} );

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
	protected function renderHtml( callable $render ): string {
		ob_start();
		try {
			$render();
			return ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}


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

	protected function category(): int {
		$term = wp_insert_term( wp_generate_uuid4(), 'category' );
		self::assertIsArray( $term );
		$id = $term['term_id'];
		$this->cleanup[] = static fn() => wp_delete_term( $id, 'category' );
		return $id;
	}

	protected function noDatePolicy( string $value ): void {
		update_option( 'tsu_options', [ 'tsu_nodate' => $value ] );
		TAO_ScheduleUpdate_Options::load_options();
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
		ob_start();
		try {
			$action();
			self::fail( 'Expected wp_die()' );
		} catch ( WordPressExit $exit ) {
			self::assertSame( $status, $exit->getCode(), $exit->getMessage() );
			return ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}
}
