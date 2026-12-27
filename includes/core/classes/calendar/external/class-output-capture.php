<?php
/**
 * Keeps other code's output out of a calendar download.
 *
 * A download is sent from a template, after the theme and other plugins have
 * run their `template_include` callbacks. Anything they print by then would go
 * out in front of the file, and make its headers too late or its length too
 * small. This file defines the `Output_Capture` class, which holds that output
 * back.
 *
 * @package GatherPress\Core\Calendar\External
 * @since TBD
 */

namespace GatherPress\Core\Calendar\External;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Traits\Singleton;

/**
 * Holds back what is printed before a calendar download, and discards it.
 *
 * `Template` starts the capture at the end of `template_redirect`, when the
 * request is a download. It ends right before the download template runs, or in
 * `Setup::send_ics_file()` when another template includes the download template.
 * If neither happens, PHP sends the captured output at the end of the request.
 *
 * @since TBD
 */
final class Output_Capture {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Level of the capture's output buffer, or 0 when nothing is captured.
	 *
	 * @since TBD
	 *
	 * @var int
	 */
	private int $level = 0;

	/**
	 * Whether the response had a `Content-Encoding` header when the capture started.
	 *
	 * @since TBD
	 *
	 * @var bool
	 */
	private bool $encoded = false;

	/**
	 * Output that other code flushed during the capture.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	private string $held = '';

	/**
	 * Start holding back output. Does nothing when a capture is running.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function start(): void {
		if ( 0 !== $this->level ) {
			return;
		}

		$this->encoded = $this->is_encoded( headers_list() );

		$this->held = '';

		ob_start( array( $this, 'hold' ) );

		$this->level = ob_get_level();
	}

	/**
	 * Keep flushed output in the capture, until the capture's buffer ends.
	 *
	 * The callback of the capture's buffer. Without it, `ob_flush()` would move
	 * the output out of reach of `discard()`.
	 *
	 * @since TBD
	 *
	 * @param string $buffer Output since the last flush.
	 * @param int    $phase  Bitmask of `PHP_OUTPUT_HANDLER_*` constants.
	 *
	 * @return string Everything held when the buffer ends, or '' before that.
	 */
	public function hold( string $buffer, int $phase ): string {
		// PHP ignores what is returned for output that is being discarded.
		if ( 0 !== ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) ) {
			return '';
		}

		$this->held .= $buffer;

		if ( 0 === ( $phase & PHP_OUTPUT_HANDLER_FINAL ) ) {
			return '';
		}

		$output     = $this->held;
		$this->held = '';

		return $output;
	}

	/**
	 * Discard everything printed since `start()`, and end the capture.
	 *
	 * Buffers that other code opened since then go too. One that can't be
	 * removed stays, with everything below it.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function discard(): void {
		if ( 0 === $this->level ) {
			return;
		}

		while ( ob_get_level() >= $this->level && $this->is_removable( ob_get_status() ) ) {
			// Down to the capture's own buffer. The callbacks of those above it,
			// such as one that compresses, may have set headers for output that is gone.
			if ( ob_get_level() === $this->level ) {
				header_remove( 'Content-Length' );

				if ( ! $this->encoded ) {
					header_remove( 'Content-Encoding' );
				}
			}

			ob_end_clean();
		}

		$this->level = 0;
		$this->held  = '';
	}

	/**
	 * Send the `Content-Length` header for a file, unless other output goes out in front of it.
	 *
	 * The file's own length would then be too small, and the client would cut
	 * off the end of the file. So would a length that other code has set.
	 *
	 * @since TBD
	 *
	 * @param string $content The file's content.
	 *
	 * @return void
	 */
	public function send_length( string $content ): void {
		if ( $this->has_output() ) {
			header_remove( 'Content-Length' );
		} else {
			header( 'Content-Length: ' . strlen( $content ) );
		}
	}

	/**
	 * Whether output is waiting in any buffer, to be sent in front of what is printed next.
	 *
	 * @since TBD
	 *
	 * @return bool True when at least one output buffer isn't empty.
	 */
	protected function has_output(): bool {
		return 0 < array_sum( array_column( ob_get_status( true ), 'buffer_used' ) );
	}

	/**
	 * Whether an output buffer can be removed.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $status The buffer's status, from `ob_get_status()`.
	 *
	 * @return bool False when it was opened without `PHP_OUTPUT_HANDLER_REMOVABLE`.
	 */
	protected function is_removable( array $status ): bool {
		return 0 !== ( (int) $status['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE );
	}

	/**
	 * Whether a list of response headers has a `Content-Encoding`.
	 *
	 * @since TBD
	 *
	 * @param string[] $headers Headers, from `headers_list()`.
	 *
	 * @return bool True when one of them is `Content-Encoding`.
	 */
	protected function is_encoded( array $headers ): bool {
		return array() !== preg_grep( '/^content-encoding:/i', $headers );
	}
}
