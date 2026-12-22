<?php
/**
 * Class handles unit tests for GatherPress\Core\Blocks\Rsvp\Window_Binding.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Blocks\Rsvp;

use GatherPress\Core\Blocks\Rsvp\Window_Binding;
use GatherPress\Core\Event;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Settings;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_Block;

/**
 * Class Test_Window_Binding.
 *
 * @coversDefaultClass \GatherPress\Core\Blocks\Rsvp\Window_Binding
 */
class Test_Window_Binding extends Base {

	/**
	 * Creates an event on January 5, 2099 at 7pm in New York.
	 *
	 * @since TBD
	 *
	 * @param string $opens_before When it opens for RSVPs.
	 *
	 * @return int The event's post ID.
	 */
	private function create_event( string $opens_before ): int {
		add_filter( 'gatherpress_date_format', static fn(): string => 'F j, Y' );
		add_filter( 'gatherpress_time_format', static fn(): string => 'g:i a' );

		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-05 19:00:00',
				'datetime_end'   => '2099-01-05 21:00:00',
				'timezone'       => 'America/New_York',
			)
		);
		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, $opens_before );

		return $post_id;
	}

	/**
	 * A paragraph with its content bound to the source.
	 *
	 * @since TBD
	 *
	 * @param string $key The binding's key.
	 *
	 * @return string The serialized block.
	 */
	private function paragraph( string $key ): string {
		return sprintf(
			'<!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"%s","args":{"key":"%s"}}}}} -->'
				. '<p></p><!-- /wp:paragraph -->',
			Window_Binding::SOURCE,
			$key
		);
	}

	/**
	 * The source is registered, and bound text is finished after its block renders.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 * @covers ::register_source
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Window_Binding::get_instance();

		$this->assert_hooks(
			array(
				array(
					'type'     => 'action',
					'name'     => 'init',
					'priority' => 11,
					'callback' => array( $instance, 'register_source' ),
				),
				array(
					'type'     => 'filter',
					'name'     => 'render_block',
					'priority' => 10,
					'callback' => array( $instance, 'add_viewer_time' ),
				),
			),
			$instance
		);

		unregister_block_bindings_source( Window_Binding::SOURCE );
		$instance->register_source();
		$this->assertNotNull( get_block_bindings_source( Window_Binding::SOURCE ) );
	}

	/**
	 * A bound block shows the sentence or the date, and nothing once RSVPs are open.
	 *
	 * @since TBD
	 *
	 * @covers ::get_value
	 * @covers ::get_rsvp
	 *
	 * @return void
	 */
	public function test_get_value(): void {
		$post_id = $this->create_event( '30*24' );

		$this->go_to( get_permalink( $post_id ) );
		the_post();

		$this->assertStringContainsString(
			'>RSVPs open on December 6, 2098.</p>',
			do_blocks( $this->paragraph( 'opens_message' ) )
		);
		$this->assertStringContainsString( '>December 6, 2098</p>', do_blocks( $this->paragraph( 'opens_date' ) ) );

		$block    = new WP_Block( array( 'blockName' => 'core/paragraph' ) );
		$instance = Window_Binding::get_instance();

		$this->assertSame( 'RSVPs open on December 6, 2098.', $instance->get_value( array(), $block, 'content' ) );
		$this->assertNull( $instance->get_value( array( 'key' => 'other' ), $block, 'content' ) );

		delete_post_meta( $post_id, Rsvp::OPENS_BEFORE_META );
		$this->assertSame( '', $instance->get_value( array(), $block, 'content' ) );
	}

	/**
	 * The event an RSVP block is set to comes before the current post.
	 *
	 * @since TBD
	 *
	 * @covers ::get_value
	 * @covers ::get_rsvp
	 *
	 * @return void
	 */
	public function test_get_value_for_another_event(): void {
		$post_id  = $this->create_event( '30*24' );
		$page_id  = $this->factory()->post->create( array( 'post_type' => 'page' ) );
		$block    = new WP_Block( array( 'blockName' => 'core/paragraph' ) );
		$instance = Window_Binding::get_instance();

		$block->context = array( 'postId' => $page_id );
		$this->assertSame( '', $instance->get_value( array(), $block, 'content' ) );

		$block->context[ Window_Binding::POST_ID_CONTEXT ] = $post_id;
		$this->assertSame( 'RSVPs open on December 6, 2098.', $instance->get_value( array(), $block, 'content' ) );

		$block->context = array( 'postId' => 'none' );
		$this->assertNull( Utility::invoke_hidden_method( $instance, 'get_rsvp', array( $block ) )->recurrence_id() );
		$this->assertSame( '', $instance->get_value( array(), $block, 'content' ) );
	}

	/**
	 * A time of day gets a tooltip with the viewer's own, but only where markup fits.
	 *
	 * @since TBD
	 *
	 * @covers ::get_value
	 * @covers ::add_viewer_time
	 *
	 * @return void
	 */
	public function test_add_viewer_time(): void {
		$post_id  = $this->create_event( '2*1' );
		$block    = new WP_Block( array( 'blockName' => 'core/button' ) );
		$instance = Window_Binding::get_instance();

		Settings::get_instance()->set( 'show_viewer_timezone', true );
		$this->go_to( get_permalink( $post_id ) );
		the_post();

		$output = do_blocks( $this->paragraph( 'opens_date' ) );

		$this->assertStringContainsString( 'data-wp-interactive="gatherpress"', $output );
		$this->assertStringContainsString( '2099-01-05 22:00:00', $output );
		$this->assertStringContainsString( '>January 5, 2099 at 5:00 pm EST<span class="screen-reader-text', $output );
		$this->assertStringNotContainsString( Window_Binding::MARKER, $output );

		$this->assertSame(
			'January 5, 2099 at 5:00 pm EST',
			$instance->get_value( array( 'key' => 'opens_date' ), $block, 'linkTarget' ),
			'An attribute takes plain text.'
		);

		$marked = Window_Binding::MARKER . 'Soon</span>';

		$this->assertSame( $marked, $instance->add_viewer_time( $marked, array() ), 'The filter ran without a block.' );
		$this->assertSame( '<p>Text</p>', $instance->add_viewer_time( '<p>Text</p>', array(), $block ) );

		Settings::get_instance()->set( 'show_viewer_timezone', false );
	}
}
