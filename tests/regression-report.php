<?php
/** Error policy and reporting for the CLI regression suite. */
final class TaoRegressionReport {
	private int $executed = 0;
	private int $passed = 0;
	private array $deprecations = array();
	public bool $complete = false;

	public function __construct( private string $site, private string $plugin ) {}

	public function check( $condition, string $case ): void {
		++$this->executed;
		if ( ! $condition ) {
			throw new RuntimeException( $case );
		}
		++$this->passed;
		echo "PASS $case\n";
	}

	private function external( string $file ): bool {
		// CI installs a copy of the plugin outside the source checkout.
		if ( str_starts_with( $file, $this->plugin . '/' ) || str_starts_with( $file, __DIR__ . '/' ) ) {
			return false;
		}
		foreach ( array( 'wp-includes/', 'wp-admin/', 'wp-content/plugins/', 'wp-content/mu-plugins/' ) as $path ) {
			if ( str_starts_with( $file, $this->site . '/' . $path ) ) {
				return true;
			}
		}
		return false;
	}

	public function handle( int $level, string $message, string $file, int $line ): bool {
		if ( ! ( error_reporting() & $level ) ) {
			return false;
		}
		if ( E_USER_DEPRECATED === $level && str_ends_with( $file, '/wp-includes/functions.php' ) ) {
			// WordPress reports deprecated API calls from its own error helper.
			// Attribute them to the caller of the deprecated API where possible.
			$trace = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 8 );
			foreach ( $trace as $i => $frame ) {
				if ( str_starts_with( $frame['function'], '_deprecated_' ) ) {
					$caller = $trace[ $i + 1 ] ?? array();
					$file = $caller['file'] ?? $file;
					$line = $caller['line'] ?? $line;
					break;
				}
			}
		}
		if ( ! in_array( $level, array( E_DEPRECATED, E_USER_DEPRECATED ), true ) || ! $this->external( $file ) ) {
			throw new ErrorException( $message, 0, $level, $file, $line );
		}

		$relative = substr( $file, strlen( $this->site ) + 1 );
		$key = "$relative:$line " . str_replace( array( "\r", "\n" ), ' ', $message );
		$this->deprecations[ $key ] = ( $this->deprecations[ $key ] ?? 0 ) + 1;
		return true;
	}

	public function summary(): string {
		$status = $this->complete ? 'complete' : 'incomplete';
		$unique = count( $this->deprecations );
		$total = array_sum( $this->deprecations );
		$out = "Regression suite $status — $this->passed passed / $this->executed executed\n\n";
		$out .= "External deprecations — $unique unique / $total occurrences\n";
		foreach ( $this->deprecations as $message => $count ) {
			$out .= "\n    ($count) $message\n";
		}
		return $out;
	}

	public function report(): void {
		$summary = $this->summary();
		fwrite( STDOUT, $summary );
		if ( getenv( 'GITHUB_ACTIONS' ) ) {
			foreach ( $this->deprecations as $message => $count ) {
				$text = str_replace( '%', '%25', $message );
				fwrite( STDOUT, "::warning title=External deprecation::($count) $text\n" );
			}
			if ( getenv( 'GITHUB_STEP_SUMMARY' ) ) {
				file_put_contents( getenv( 'GITHUB_STEP_SUMMARY' ), $summary, FILE_APPEND );
			}
		}
	}
}
