<?php
/**
 * Records which lines of GatherPress a request to the test site runs.
 *
 * PHP loads this before every request, through `auto_prepend_file`, when the E2E
 * coverage report runs. It needs the PCOV extension.
 *
 * @package GatherPress\Tests
 * @since TBD
 */

namespace GatherPress\Tests\E2E\Coverage;

if ( ! function_exists( 'pcov\start' ) ) {
	return;
}

\pcov\start();

register_shutdown_function(
	static function (): void {
		// Registered this late, it runs after what WordPress does on shutdown.
		register_shutdown_function(
			static function (): void {
				\pcov\stop();

				$ran = array();

				foreach ( \pcov\collect() as $file => $lines ) {
					$lines = array_keys( array_filter( $lines, static fn( int $count ): bool => 0 < $count ) );

					if ( $lines ) {
						$ran[ $file ] = $lines;
					}
				}

				// Requests that run the same lines share one file. WordPress may not have loaded.
				$json = (string) json_encode( $ran ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				$path = dirname( __DIR__, 3 ) . '/coverage/e2e/php/' . md5( $json ) . '.json';

				if ( $ran && ! file_exists( $path ) ) {
					file_put_contents( $path, $json, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				}
			}
		);
	}
);
