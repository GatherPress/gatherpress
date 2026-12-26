<?php
/**
 * Class handles unit tests for GatherPress\Core\Calendar\External\Output_Capture.
 *
 * @package GatherPress\Core\Calendar\External
 * @since TBD
 */

namespace GatherPress\Tests\Core\Calendar\External;

use GatherPress\Core\Calendar\External\Output_Capture;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Output_Capture.
 *
 * PHP's command line keeps no list of response headers, so the headers that
 * `discard()` removes can't be asserted here.
 *
 * @since TBD
 *
 * @coversDefaultClass \GatherPress\Core\Calendar\External\Output_Capture
 * @group              endpoints
 */
class Test_Output_Capture extends Base {

	/**
	 * Close a capture that a failed assertion left open.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Output_Capture::get_instance()->discard();

		parent::tear_down();
	}

	/**
	 * What is printed during a capture is discarded, buffers opened since included, and earlier output stays.
	 *
	 * @since TBD
	 *
	 * @covers ::start
	 * @covers ::discard
	 *
	 * @return void
	 */
	public function test_discard_drops_only_what_was_printed_since_start(): void {
		$capture = Output_Capture::get_instance();

		ob_start();
		$level = ob_get_level();
		echo 'before';

		$capture->start();
		echo 'captured';
		ob_start();
		echo 'captured in another buffer';
		$capture->discard();

		$this->assertSame( $level, ob_get_level(), 'Every buffer opened since the start should be closed.' );
		$this->assertSame( 'before', ob_get_clean(), 'Only output printed before the start should be left.' );
	}

	/**
	 * Output that other code flushed is discarded too, and doesn't come back in the next capture.
	 *
	 * @since TBD
	 *
	 * @covers ::start
	 * @covers ::hold
	 * @covers ::discard
	 *
	 * @return void
	 */
	public function test_discard_drops_flushed_output(): void {
		$capture = Output_Capture::get_instance();

		ob_start();

		$capture->start();
		echo 'flushed';
		ob_flush();
		echo 'captured';
		$capture->discard();
		$discarded = ob_get_contents();

		$capture->start();
		echo 'next';
		ob_end_flush();

		$this->assertSame( '', $discarded, 'Flushed output should not get past the capture.' );
		$this->assertSame( 'next', ob_get_clean(), 'The next capture should start empty.' );
	}

	/**
	 * Without a discard, everything printed goes out in order when the capture's buffer ends.
	 *
	 * @since TBD
	 *
	 * @covers ::hold
	 *
	 * @return void
	 */
	public function test_flushed_output_is_sent_when_the_buffer_ends(): void {
		ob_start();

		Output_Capture::get_instance()->start();
		echo 'first ';
		ob_flush();
		echo 'second ';
		ob_flush();
		echo 'third';
		ob_end_flush();

		$this->assertSame( 'first second third', ob_get_clean() );
	}

	/**
	 * Coverage for each phase that PHP calls the buffer's callback in.
	 *
	 * @since TBD
	 *
	 * @covers ::hold
	 *
	 * @return void
	 */
	public function test_hold(): void {
		$capture = Output_Capture::get_instance();

		$this->assertSame( '', $capture->hold( 'a', PHP_OUTPUT_HANDLER_FLUSH ), 'A flush should be held.' );
		$this->assertSame( '', $capture->hold( 'b', PHP_OUTPUT_HANDLER_CLEAN ), 'Cleaned output should be dropped.' );
		$this->assertSame( 'ac', $capture->hold( 'c', PHP_OUTPUT_HANDLER_FINAL ), 'The end should send what is held.' );
		$this->assertSame( '', $capture->hold( '', PHP_OUTPUT_HANDLER_FINAL ), 'Nothing should be sent twice.' );
	}

	/**
	 * A capture can start again after it ended, and a second start in between opens no second buffer.
	 *
	 * @since TBD
	 *
	 * @covers ::start
	 * @covers ::discard
	 *
	 * @return void
	 */
	public function test_start_runs_one_capture_at_a_time(): void {
		$capture = Output_Capture::get_instance();
		$level   = ob_get_level();

		$capture->start();
		$capture->start();
		$this->assertSame( $level + 1, ob_get_level(), 'A running capture should not start again.' );

		$capture->discard();
		$this->assertSame( $level, ob_get_level() );

		$capture->start();
		$this->assertSame( $level + 1, ob_get_level(), 'A capture should start again after it ended.' );
	}

	/**
	 * Without a capture, discarding leaves every buffer alone.
	 *
	 * @since TBD
	 *
	 * @covers ::discard
	 *
	 * @return void
	 */
	public function test_discard_does_nothing_without_a_capture(): void {
		ob_start();
		echo 'kept';

		Output_Capture::get_instance()->discard();

		$this->assertSame( 'kept', ob_get_clean() );
	}

	/**
	 * When other code already closed the capture's buffer, the buffers below it are left alone.
	 *
	 * @since TBD
	 *
	 * @covers ::discard
	 *
	 * @return void
	 */
	public function test_discard_after_other_code_closed_the_buffer(): void {
		ob_start();
		echo 'kept';

		Output_Capture::get_instance()->start();
		ob_end_clean();
		Output_Capture::get_instance()->discard();

		$this->assertSame( 'kept', ob_get_clean() );
	}

	/**
	 * A response that was encoded before the capture is handled too.
	 *
	 * @since TBD
	 *
	 * @covers ::discard
	 *
	 * @return void
	 */
	public function test_discard_in_an_encoded_response(): void {
		$capture = Output_Capture::get_instance();
		$level   = ob_get_level();

		$capture->start();
		Utility::set_and_get_hidden_property( $capture, 'encoded', true );
		$capture->discard();

		$this->assertSame( $level, ob_get_level() );
	}

	/**
	 * Output counts wherever it waits, not only in the active buffer.
	 *
	 * @since TBD
	 *
	 * @covers ::has_output
	 *
	 * @return void
	 */
	public function test_has_output_looks_in_every_buffer(): void {
		$capture = Output_Capture::get_instance();

		ob_start();
		$empty = Utility::invoke_hidden_method( $capture, 'has_output' );

		echo 'waiting';
		ob_start();
		$waiting = Utility::invoke_hidden_method( $capture, 'has_output' );

		ob_end_clean();
		ob_end_clean();

		$this->assertFalse( $empty, 'Empty buffers have no output.' );
		$this->assertTrue( $waiting, 'Output in a lower buffer counts.' );
	}

	/**
	 * Sending the length prints nothing and leaves waiting output alone, with and without such output.
	 *
	 * @since TBD
	 *
	 * @covers ::send_length
	 *
	 * @return void
	 */
	public function test_send_length_leaves_the_output_alone(): void {
		$capture = Output_Capture::get_instance();

		ob_start();
		$capture->send_length( 'file' );
		$empty = ob_get_contents();

		echo 'waiting';
		$capture->send_length( 'file' );
		$waiting = ob_get_clean();

		header_remove();

		$this->assertSame( '', $empty );
		$this->assertSame( 'waiting', $waiting );
	}

	/**
	 * A buffer opened without the removable flag is never tried, since that would fail forever.
	 *
	 * @since TBD
	 *
	 * @covers ::is_removable
	 *
	 * @return void
	 */
	public function test_is_removable_reads_the_buffers_flags(): void {
		$capture = Output_Capture::get_instance();

		ob_start();
		$status = ob_get_status();
		ob_end_clean();

		$this->assertTrue( Utility::invoke_hidden_method( $capture, 'is_removable', array( $status ) ) );

		$status['flags'] &= ~PHP_OUTPUT_HANDLER_REMOVABLE;

		$this->assertFalse( Utility::invoke_hidden_method( $capture, 'is_removable', array( $status ) ) );
	}

	/**
	 * The `Content-Encoding` header is found by its name, in any case.
	 *
	 * @since TBD
	 *
	 * @covers ::is_encoded
	 *
	 * @return void
	 */
	public function test_is_encoded_finds_the_header(): void {
		$capture = Output_Capture::get_instance();
		$headers = array( 'Content-Type: text/html', 'Vary: Content-Encoding: gzip' );

		$this->assertFalse( Utility::invoke_hidden_method( $capture, 'is_encoded', array( array() ) ) );
		$this->assertFalse( Utility::invoke_hidden_method( $capture, 'is_encoded', array( $headers ) ) );

		$headers[] = 'content-encoding: gzip';

		$this->assertTrue( Utility::invoke_hidden_method( $capture, 'is_encoded', array( $headers ) ) );
	}
}
