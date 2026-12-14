<?php
// Enforce the plugin's stricter database policy alongside WordPress.DB.
if ( PHP_SAPI !== 'cli' ) {
	exit;
}
$failed = false;
foreach ( glob( dirname( __DIR__, 2 ) . '/*.php' ) as $file ) {
	foreach ( PhpToken::tokenize( file_get_contents( $file ) ) as $token ) {
		if ( $token->isIgnorable() || T_INLINE_HTML === $token->id ) {
			continue;
		}
		$name = strtolower( trim( $token->text, "\x22'\\$" ) );
		$database = in_array( $name, array( 'wpdb', 'pdo', 'sqlite3', 'mysqli', 'wp_upgrader' ), true );
		$query = $token->is( array( T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE ) )
			&& preg_match( '/^\s*(?:SELECT\s+.+?\s+FROM|INSERT\s+(?:IGNORE\s+)?INTO|REPLACE\s+INTO|UPDATE\s+.+?\s+SET|DELETE\s+FROM|(?:CREATE|DROP|ALTER|TRUNCATE)\s+TABLE)\b/is', $name );
		if ( $database || $query ) {
			fwrite( STDERR, "$file:$token->line Use common WordPress APIs.\n" );
			$failed = true;
		}
	}
}
exit( (int) $failed );
