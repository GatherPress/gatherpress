<?php
/**
 * Class handles unit tests for GatherPress\Core\Blocks\Online_Event.
 *
 * @package GatherPress\Core
 * @since 0.34.0
 */

namespace GatherPress\Tests\Core\Blocks;

use GatherPress\Core\Blocks\Online_Event;
use GatherPress\Core\Event;
use GatherPress\Core\Venue;
use GatherPress\Tests\Base;
use PasswordHash;
use WP_Block;
use WP_HTML_Tag_Processor;

/**
 * Class Test_Online_Event.
 *
 * @group multisite
 * @coversDefaultClass \GatherPress\Core\Blocks\Online_Event
 */
class Test_Online_Event extends Base {

	/**
	 * Tests the setup_hooks method.
	 *
	 * Verifies that the appropriate filters are registered during setup,
	 * ensuring the hooks are properly configured for the Online_Event block.
	 *
	 * @since 0.34.0
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance          = Online_Event::get_instance();
		$render_block_hook = sprintf( 'render_block_%s', Online_Event::BLOCK_NAME );
		$hooks             = array(
			array(
				'type'     => 'filter',
				'name'     => $render_block_hook,
				'priority' => 10,
				'callback' => array( $instance, 'render_block' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * Tests BLOCK_NAME constant value.
	 *
	 * @since 0.34.0
	 *
	 * @return void
	 */
	public function test_block_name_constant(): void {
		$this->assertSame(
			'gatherpress/online-event',
			Online_Event::BLOCK_NAME,
			'BLOCK_NAME constant should be gatherpress/online-event.'
		);
	}

	/**
	 * Tests render_block returns empty string when block_content is null.
	 *
	 * @since 0.34.0
	 * @covers ::render_block
	 *
	 * @return void
	 */
	public function test_render_block_returns_empty_for_null_content(): void {
		$instance = Online_Event::get_instance();

		$block_instance = new WP_Block(
			array(
				'blockName'    => 'gatherpress/online-event',
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);

		$result = $instance->render_block( null, array( 'attrs' => array() ), $block_instance );

		$this->assertSame(
			'',
			$result,
			'Should return empty string when block_content is null.'
		);
	}

	/**
	 * Tests render_block returns content when block array is null.
	 *
	 * @since 0.34.0
	 * @covers ::render_block
	 *
	 * @return void
	 */
	public function test_render_block_returns_content_for_null_block(): void {
		$instance = Online_Event::get_instance();

		$block_instance = new WP_Block(
			array(
				'blockName'    => 'gatherpress/online-event',
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);

		$result = $instance->render_block( 'test content', null, $block_instance );

		$this->assertSame(
			'test content',
			$result,
			'Should return block_content as-is when block array is null.'
		);
	}

	/**
	 * Tests render_block returns empty when both content and block are null.
	 *
	 * @since 0.34.0
	 * @covers ::render_block
	 *
	 * @return void
	 */
	public function test_render_block_returns_empty_for_both_null(): void {
		$instance = Online_Event::get_instance();

		$block_instance = new WP_Block(
			array(
				'blockName'    => 'gatherpress/online-event',
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);

		$result = $instance->render_block( null, null, $block_instance );

		$this->assertSame(
			'',
			$result,
			'Should return empty string when both block_content and block are null.'
		);
	}

	/**
	 * Tests render_block returns empty when event has no online-event term.
	 *
	 * @since 0.34.0
	 * @covers ::render_block
	 * @covers ::has_online_event_term
	 *
	 * @return void
	 */
	public function test_render_block_returns_empty_for_event_without_online_term(): void {
		$instance = Online_Event::get_instance();

		// Create an event post without the online-event term.
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$this->go_to( get_permalink( $event_id ) );

		$block_instance = new WP_Block(
			array(
				'blockName'    => 'gatherpress/online-event',
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);

		$block_content = '<div class="online-event-content">Test</div>';
		$block         = array( 'attrs' => array() );

		$result = $instance->render_block( $block_content, $block, $block_instance );

		$this->assertSame(
			'',
			$result,
			'Should return empty string when event has no online-event term.'
		);
	}

	/**
	 * Tests render_block returns content for non-event post types.
	 *
	 * @since 0.34.0
	 * @covers ::render_block
	 * @covers ::has_online_event_term
	 *
	 * @return void
	 */
	public function test_render_block_returns_empty_for_non_supporting_post_type(): void {
		$instance = Online_Event::get_instance();

		// Create a regular page (does not support gatherpress-online-event).
		$post_id = $this->factory->post->create( array( 'post_type' => 'page' ) );
		$this->go_to( get_permalink( $post_id ) );

		$block_instance = new WP_Block(
			array(
				'blockName'    => 'gatherpress/online-event',
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);

		$block_content = '<div class="online-event-content">Test</div>';
		$block         = array( 'attrs' => array() );

		$result = $instance->render_block( $block_content, $block, $block_instance );

		$this->assertSame(
			'',
			$result,
			'Should return empty string for post types that do not support gatherpress-online-event.'
		);
	}

	/**
	 * Tests render_block returns content when event has online-event term.
	 *
	 * @since 0.34.0
	 * @covers ::render_block
	 * @covers ::has_online_event_term
	 *
	 * @return void
	 */
	public function test_render_block_returns_content_for_event_with_online_term(): void {
		$instance = Online_Event::get_instance();

		// Create an event post.
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		// Create the online-event term if it doesn't exist.
		$term = term_exists( 'online-event', Venue::TAXONOMY );
		if ( ! $term ) {
			$term = wp_insert_term( 'Online Event', Venue::TAXONOMY, array( 'slug' => 'online-event' ) );
		}
		$term_id = is_array( $term ) ? $term['term_id'] : $term;

		// Set the event as online.
		wp_set_object_terms( $event_id, (int) $term_id, Venue::TAXONOMY );

		$this->go_to( get_permalink( $event_id ) );

		$block_instance = new WP_Block(
			array(
				'blockName'    => 'gatherpress/online-event',
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);

		$block_content = '<div class="online-event-content">Test</div>';
		$block         = array( 'attrs' => array() );

		$result = $instance->render_block( $block_content, $block, $block_instance );

		$this->assertSame(
			$block_content,
			$result,
			'Should return block content when event has online-event term and no postId override.'
		);
	}

	/**
	 * Tests render_block keeps a protected online event behind its password without a postId override.
	 *
	 * In a Query Loop the block reads the event from the loop, so it has no
	 * override to check, and has to ask for the password the event page would.
	 *
	 * @since 0.36.1
	 * @covers ::render_block
	 *
	 * @return void
	 */
	public function test_render_block_hides_a_password_protected_event_without_override(): void {
		$instance = Online_Event::get_instance();
		$event_id = $this->factory->post->create(
			array(
				'post_type'     => Event::POST_TYPE,
				'post_password' => 'secret',
			)
		);
		$term     = term_exists( 'online-event', Venue::TAXONOMY );

		if ( ! $term ) {
			$term = wp_insert_term( 'Online Event', Venue::TAXONOMY, array( 'slug' => 'online-event' ) );
		}

		wp_set_object_terms( $event_id, (int) ( is_array( $term ) ? $term['term_id'] : $term ), Venue::TAXONOMY );
		$this->go_to( get_permalink( $event_id ) );

		$block_instance = new WP_Block(
			array(
				'blockName'    => 'gatherpress/online-event',
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);
		$block_content  = '<div class="online-event-content">Online event</div>';
		$block          = array( 'attrs' => array() );

		$this->assertSame(
			'',
			$instance->render_block( $block_content, $block, $block_instance ),
			'A protected online event should render nothing without the password.'
		);

		require_once ABSPATH . WPINC . '/class-phpass.php';

		// The cookie WordPress sets once a viewer enters the post password.
		$_COOKIE[ 'wp-postpass_' . COOKIEHASH ] = ( new PasswordHash( 8, true ) )->HashPassword( 'secret' );

		$result = $instance->render_block( $block_content, $block, $block_instance );

		unset( $_COOKIE[ 'wp-postpass_' . COOKIEHASH ] );

		$this->assertSame(
			$block_content,
			$result,
			'A protected online event should render once the viewer has the password.'
		);
	}

	/**
	 * Tests render_block with postId attribute renders with context.
	 *
	 * @since 0.34.0
	 * @covers ::render_block
	 * @covers ::has_online_event_term
	 * @covers ::render_with_post_context
	 *
	 * @return void
	 */
	public function test_render_block_with_post_id_override(): void {
		$instance = Online_Event::get_instance();

		// Create an event post.
		$event_id = $this->factory->post->create(
			array(
				'post_type'  => Event::POST_TYPE,
				'post_title' => 'Test Online Event',
			)
		);

		// Create the online-event term if it doesn't exist.
		$term = term_exists( 'online-event', Venue::TAXONOMY );
		if ( ! $term ) {
			$term = wp_insert_term( 'Online Event', Venue::TAXONOMY, array( 'slug' => 'online-event' ) );
		}
		$term_id = is_array( $term ) ? $term['term_id'] : $term;

		// Set the event as online.
		wp_set_object_terms( $event_id, (int) $term_id, Venue::TAXONOMY );

		$block_instance = new WP_Block(
			array(
				'blockName'    => 'gatherpress/online-event',
				'attrs'        => array( 'postId' => $event_id ),
				'innerBlocks'  => array(
					array(
						'blockName'    => 'core/paragraph',
						'attrs'        => array(),
						'innerBlocks'  => array(),
						'innerHTML'    => '<p>Inner content</p>',
						'innerContent' => array( '<p>Inner content</p>' ),
					),
				),
				'innerHTML'    => '',
				'innerContent' => array( null ),
			)
		);

		$block_content = '<div class="online-event-content">Test</div>';
		$block         = array( 'attrs' => array( 'postId' => $event_id ) );

		$result = $instance->render_block( $block_content, $block, $block_instance );

		$this->assertStringContainsString(
			'Inner content',
			$result,
			'Should render inner blocks with post context when postId attribute is set.'
		);
	}

	/**
	 * Tests render_block returns empty for override event without online term.
	 *
	 * @since 0.34.0
	 * @covers ::render_block
	 * @covers ::has_online_event_term
	 *
	 * @return void
	 */
	public function test_render_block_returns_empty_for_override_without_online_term(): void {
		$instance = Online_Event::get_instance();

		// Create an event post without online-event term.
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$block_instance = new WP_Block(
			array(
				'blockName'    => 'gatherpress/online-event',
				'attrs'        => array( 'postId' => $event_id ),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);

		$block_content = '<div class="online-event-content">Test</div>';
		$block         = array( 'attrs' => array( 'postId' => $event_id ) );

		$result = $instance->render_block( $block_content, $block, $block_instance );

		$this->assertSame(
			'',
			$result,
			'Should return empty string when override event does not have online-event term.'
		);
	}

	/**
	 * Tests has_online_event_term returns false when event has other venue terms.
	 *
	 * @since 0.34.0
	 * @covers ::render_block
	 * @covers ::has_online_event_term
	 *
	 * @return void
	 */
	public function test_render_block_returns_empty_for_event_with_other_venue_term(): void {
		$instance = Online_Event::get_instance();

		// Create an event post.
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		// Create a different venue term (not online-event).
		$term    = wp_insert_term(
			'Physical Venue',
			Venue::TAXONOMY,
			array( 'slug' => '_venue-physical-test' )
		);
		$term_id = is_array( $term ) ? $term['term_id'] : $term;

		// Set the event with a physical venue term.
		wp_set_object_terms( $event_id, (int) $term_id, Venue::TAXONOMY );

		$this->go_to( get_permalink( $event_id ) );

		$block_instance = new WP_Block(
			array(
				'blockName'    => 'gatherpress/online-event',
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);

		$block_content = '<div class="online-event-content">Test</div>';
		$block         = array( 'attrs' => array() );

		$result = $instance->render_block( $block_content, $block, $block_instance );

		$this->assertSame(
			'',
			$result,
			'Should return empty string when event has venue term but not online-event.'
		);
	}

	/**
	 * Tests render_with_post_context applies correct block context.
	 *
	 * This test verifies that the postId is correctly passed to inner blocks
	 * and that the render_block_context filter is properly applied.
	 *
	 * @since 0.34.0
	 * @covers ::render_with_post_context
	 *
	 * @return void
	 */
	public function test_render_with_post_context_applies_correct_context(): void {
		$instance = Online_Event::get_instance();

		// Create an event post.
		$event_id = $this->factory->post->create(
			array(
				'post_type'  => Event::POST_TYPE,
				'post_title' => 'Context Test Online Event',
			)
		);

		// Create the online-event term.
		$term = term_exists( 'online-event', Venue::TAXONOMY );
		if ( ! $term ) {
			$term = wp_insert_term( 'Online Event', Venue::TAXONOMY, array( 'slug' => 'online-event' ) );
		}
		$term_id = is_array( $term ) ? $term['term_id'] : $term;
		wp_set_object_terms( $event_id, (int) $term_id, Venue::TAXONOMY );

		// Track if context filter was called with correct postId.
		$captured_context = null;
		$capture_filter   = function ( $context ) use ( &$captured_context ) {
			$captured_context = $context;
			return $context;
		};
		add_filter( 'render_block_context', $capture_filter, PHP_INT_MAX );

		$block_instance = new WP_Block(
			array(
				'blockName'    => 'gatherpress/online-event',
				'attrs'        => array( 'postId' => $event_id ),
				'innerBlocks'  => array(
					array(
						'blockName'    => 'core/paragraph',
						'attrs'        => array(),
						'innerBlocks'  => array(),
						'innerHTML'    => '<p>Test paragraph</p>',
						'innerContent' => array( '<p>Test paragraph</p>' ),
					),
				),
				'innerHTML'    => '',
				'innerContent' => array( null ),
			)
		);

		$block = array( 'attrs' => array( 'postId' => $event_id ) );

		$result = $instance->render_block( '<div>Test</div>', $block, $block_instance );

		remove_filter( 'render_block_context', $capture_filter, PHP_INT_MAX );

		// Verify the context was passed with the correct postId.
		$this->assertNotNull(
			$captured_context,
			'render_block_context filter should have been called.'
		);
		$this->assertSame(
			$event_id,
			$captured_context['postId'],
			'Context should contain the correct postId.'
		);

		// Verify inner blocks were rendered.
		$this->assertStringContainsString(
			'Test paragraph',
			$result,
			'Inner blocks should be rendered.'
		);
	}

	/**
	 * Tests render_block returns empty for override with non-supporting post type.
	 *
	 * When the postId attribute points to a post type that does not support
	 * gatherpress-online-event, the block should not render.
	 *
	 * @since 0.34.0
	 * @covers ::render_block
	 * @covers ::has_online_event_term
	 *
	 * @return void
	 */
	public function test_render_block_with_non_supporting_override_returns_empty(): void {
		$instance = Online_Event::get_instance();

		// Create a page (does not support gatherpress-online-event).
		$page_id = $this->factory->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'Test Page For Override',
			)
		);

		$block_instance = new WP_Block(
			array(
				'blockName'    => 'gatherpress/online-event',
				'attrs'        => array( 'postId' => $page_id ),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);

		$block_content = '<div class="online-event-content">Test</div>';
		$block         = array( 'attrs' => array( 'postId' => $page_id ) );

		$result = $instance->render_block( $block_content, $block, $block_instance );

		$this->assertSame(
			'',
			$result,
			'Should return empty string for post types that do not support gatherpress-online-event.'
		);
	}

	/**
	 * Tests render_block with event that has both online-event and other venue terms.
	 *
	 * @since 0.34.0
	 * @covers ::render_block
	 * @covers ::has_online_event_term
	 *
	 * @return void
	 */
	public function test_render_block_returns_content_for_event_with_multiple_terms(): void {
		$instance = Online_Event::get_instance();

		// Create an event post.
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		// Create online-event term.
		$online_term = term_exists( 'online-event', Venue::TAXONOMY );
		if ( ! $online_term ) {
			$online_term = wp_insert_term( 'Online Event', Venue::TAXONOMY, array( 'slug' => 'online-event' ) );
		}
		$online_term_id = is_array( $online_term ) ? $online_term['term_id'] : $online_term;

		// Create another venue term.
		$venue_term    = wp_insert_term(
			'Hybrid Venue',
			Venue::TAXONOMY,
			array( 'slug' => '_venue-hybrid-test' )
		);
		$venue_term_id = is_array( $venue_term ) ? $venue_term['term_id'] : $venue_term;

		// Set both terms on the event.
		wp_set_object_terms( $event_id, array( (int) $online_term_id, (int) $venue_term_id ), Venue::TAXONOMY );

		$this->go_to( get_permalink( $event_id ) );

		$block_instance = new WP_Block(
			array(
				'blockName'    => 'gatherpress/online-event',
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);

		$block_content = '<div class="online-event-content">Test</div>';
		$block         = array( 'attrs' => array() );

		$result = $instance->render_block( $block_content, $block, $block_instance );

		$this->assertSame(
			$block_content,
			$result,
			'Should return block content when event has online-event term among multiple terms.'
		);
	}

	/**
	 * Tests get_the_ID is used when no postId override.
	 *
	 * @since 0.34.0
	 * @covers ::render_block
	 * @covers ::has_online_event_term
	 *
	 * @return void
	 */
	public function test_render_block_uses_current_post_id_when_no_override(): void {
		$instance = Online_Event::get_instance();

		// Create two events - one with and one without online term.
		$online_event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$term = term_exists( 'online-event', Venue::TAXONOMY );
		if ( ! $term ) {
			$term = wp_insert_term( 'Online Event', Venue::TAXONOMY, array( 'slug' => 'online-event' ) );
		}
		$term_id = is_array( $term ) ? $term['term_id'] : $term;
		wp_set_object_terms( $online_event_id, (int) $term_id, Venue::TAXONOMY );

		// Navigate to the online event.
		$this->go_to( get_permalink( $online_event_id ) );

		$block_instance = new WP_Block(
			array(
				'blockName'    => 'gatherpress/online-event',
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);

		$block_content = '<div class="online-event-content">Current Event</div>';
		$block         = array( 'attrs' => array() );

		$result = $instance->render_block( $block_content, $block, $block_instance );

		$this->assertSame(
			$block_content,
			$result,
			'Should render content using get_the_ID() when no postId override is set.'
		);
	}

	/**
	 * An override is honored only when the viewer could open that event.
	 *
	 * @covers ::render_block
	 * @covers ::can_view_post
	 *
	 * @return void
	 */
	public function test_override_follows_visibility(): void {
		$instance = Online_Event::get_instance();
		$event_id = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'private',
			)
		);

		$term = term_exists( 'online-event', Venue::TAXONOMY );
		if ( ! $term ) {
			$term = wp_insert_term( 'Online Event', Venue::TAXONOMY, array( 'slug' => 'online-event' ) );
		}
		wp_set_object_terms( $event_id, (int) ( is_array( $term ) ? $term['term_id'] : $term ), Venue::TAXONOMY );

		$block_instance = new WP_Block(
			array(
				'blockName'    => 'gatherpress/online-event',
				'attrs'        => array( 'postId' => $event_id ),
				'innerBlocks'  => array(
					array(
						'blockName'    => 'core/paragraph',
						'attrs'        => array(),
						'innerBlocks'  => array(),
						'innerHTML'    => '<p>Inner content</p>',
						'innerContent' => array( '<p>Inner content</p>' ),
					),
				),
				'innerHTML'    => '',
				'innerContent' => array( null ),
			)
		);
		$block          = array( 'attrs' => array( 'postId' => $event_id ) );

		wp_set_current_user( 0 );
		$this->assertSame(
			'',
			$instance->render_block( '<div>x</div>', $block, $block_instance ),
			'Failed to assert a private override renders nothing for an anonymous viewer.'
		);

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertStringContainsString(
			'Inner content',
			$instance->render_block( '<div>x</div>', $block, $block_instance ),
			'Failed to assert a viewer still gets the override.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * A password-protected event is not an override target without the password.
	 *
	 * `is_post_publicly_viewable()` says yes to a published post with a
	 * password; a direct visit would show the form instead of the content.
	 *
	 * @covers ::render_block
	 * @covers ::can_view_post
	 *
	 * @return void
	 */
	public function test_override_respects_a_post_password(): void {
		$instance = Online_Event::get_instance();
		$event_id = $this->factory->post->create(
			array(
				'post_type'     => Event::POST_TYPE,
				'post_password' => 'secret',
			)
		);

		$term = term_exists( 'online-event', Venue::TAXONOMY );
		if ( ! $term ) {
			$term = wp_insert_term( 'Online Event', Venue::TAXONOMY, array( 'slug' => 'online-event' ) );
		}
		wp_set_object_terms( $event_id, (int) ( is_array( $term ) ? $term['term_id'] : $term ), Venue::TAXONOMY );

		$block_instance = new WP_Block(
			array(
				'blockName'    => 'gatherpress/online-event',
				'attrs'        => array( 'postId' => $event_id ),
				'innerBlocks'  => array(
					array(
						'blockName'    => 'core/paragraph',
						'attrs'        => array(),
						'innerBlocks'  => array(),
						'innerHTML'    => '<p>Inner content</p>',
						'innerContent' => array( '<p>Inner content</p>' ),
					),
				),
				'innerHTML'    => '',
				'innerContent' => array( null ),
			)
		);

		wp_set_current_user( 0 );

		$this->assertSame(
			'',
			$instance->render_block(
				'<div>x</div>',
				array( 'attrs' => array( 'postId' => $event_id ) ),
				$block_instance
			),
			'Failed to assert a password-protected override renders nothing without the password.'
		);
	}

	/**
	 * An override target has to be an event, not merely a type that can be online.
	 *
	 * A post type can declare `gatherpress-online-event` without
	 * `gatherpress-event-date`; the term check passes for it, and only the
	 * event-support check in `can_view_post()` keeps it out.
	 *
	 * @covers ::render_block
	 * @covers ::can_view_post
	 *
	 * @return void
	 */
	public function test_override_requires_an_event_post_type(): void {
		$type = 'gp_test_online_only';
		register_post_type(
			$type,
			array(
				'public'   => true,
				'supports' => array( 'title', 'gatherpress-online-event' ),
			)
		);

		$post_id = $this->factory->post->create( array( 'post_type' => $type ) );
		$term    = term_exists( 'online-event', Venue::TAXONOMY );
		if ( ! $term ) {
			$term = wp_insert_term( 'Online Event', Venue::TAXONOMY, array( 'slug' => 'online-event' ) );
		}
		wp_set_object_terms( $post_id, (int) ( is_array( $term ) ? $term['term_id'] : $term ), Venue::TAXONOMY );

		$block_instance = new WP_Block(
			array(
				'blockName'    => 'gatherpress/online-event',
				'attrs'        => array( 'postId' => $post_id ),
				'innerBlocks'  => array(
					array(
						'blockName'    => 'core/paragraph',
						'attrs'        => array(),
						'innerBlocks'  => array(),
						'innerHTML'    => '<p>Inner content</p>',
						'innerContent' => array( '<p>Inner content</p>' ),
					),
				),
				'innerHTML'    => '',
				'innerContent' => array( null ),
			)
		);
		$block          = array( 'attrs' => array( 'postId' => $post_id ) );
		$instance       = Online_Event::get_instance();

		$this->assertSame(
			'',
			$instance->render_block( '<div>x</div>', $block, $block_instance ),
			'Failed to assert a post type without event support is refused as an override.'
		);

		// The same post is accepted once its type is an event type.
		add_post_type_support( $type, 'gatherpress-event-date' );

		$this->assertStringContainsString(
			'Inner content',
			$instance->render_block( '<div>x</div>', $block, $block_instance ),
			'Failed to assert the override renders once the type supports events.'
		);

		unregister_post_type( $type );
	}

	/**
	 * Tests remove_tooltips turns the template's tooltip into a plain element.
	 *
	 * @since 0.37.0
	 * @covers ::remove_tooltips
	 *
	 * @return void
	 */
	public function test_remove_tooltips_removes_tooltip_markup(): void {
		$html = '<span class="gatherpress-tooltip extra" data-gatherpress-tooltip="Link available for attendees only." '
			. 'data-gatherpress-tooltip-text-color="#fff" data-gatherpress-tooltip-bg-color="#000">Online event</span>';

		$result = Online_Event::get_instance()->remove_tooltips( $html );
		$tag    = new WP_HTML_Tag_Processor( $result );

		// The tag processor can leave spaces where it removed attributes, so check the parsed tag.
		$this->assertTrue( $tag->next_tag( 'span' ), 'The span should stay.' );
		$this->assertSame( 'extra', $tag->get_attribute( 'class' ), 'Other classes should stay.' );
		$this->assertNull( $tag->get_attribute( 'data-gatherpress-tooltip' ), 'The tooltip text should go.' );
		$this->assertNull( $tag->get_attribute( 'data-gatherpress-tooltip-text-color' ) );
		$this->assertNull( $tag->get_attribute( 'data-gatherpress-tooltip-bg-color' ) );
		$this->assertStringContainsString( '>Online event</span>', $result, 'The text should stay.' );
	}

	/**
	 * Tests remove_tooltips leaves link text without a tooltip unchanged.
	 *
	 * @since 0.37.0
	 * @covers ::remove_tooltips
	 *
	 * @return void
	 */
	public function test_remove_tooltips_keeps_text_without_tooltip(): void {
		$html = '<strong>Join</strong> the call';

		$this->assertSame(
			$html,
			Online_Event::get_instance()->remove_tooltips( $html ),
			'Text without a tooltip should not change.'
		);
	}

	/**
	 * Tests the online-event-link block drops the attendees-only note from a working link only.
	 *
	 * Uses the link text the online-event template saves, so content saved
	 * in existing events gets the fix.
	 *
	 * @since 0.37.0
	 * @covers ::remove_tooltips
	 *
	 * @return void
	 */
	public function test_online_event_link_render_removes_note_from_working_link(): void {
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		update_post_meta( $event_id, 'gatherpress_online_event_link', 'https://meet.example.test/room' );

		$link_text = '<span class="gatherpress-tooltip" data-gatherpress-tooltip="Link available for attendees only.">'
			. 'Online event</span>';
		$block     = sprintf(
			'<!-- wp:gatherpress/online-event-link %s /-->',
			wp_json_encode( array( 'linkText' => $link_text ) )
		);

		$this->go_to( get_permalink( $event_id ) );

		// No RSVP: the text stays plain and keeps the note.
		$without_link = do_blocks( $block );

		$this->assertStringNotContainsString( '<a ', $without_link, 'There should be no link without an RSVP.' );
		$this->assertStringContainsString(
			'<span class="gatherpress-tooltip" data-gatherpress-tooltip="Link available for attendees only.">',
			$without_link,
			'The plain text should keep the attendees-only note.'
		);

		add_filter( 'gatherpress_force_online_event_link', '__return_true' );
		$with_link = do_blocks( $block );
		remove_filter( 'gatherpress_force_online_event_link', '__return_true' );

		$this->assertMatchesRegularExpression(
			'#<a class="gatherpress-online-event__text" href="https://meet\.example\.test/room"[^>]*>'
				. '\s*<span>Online event</span>#',
			$with_link,
			'The working link should hold the text without the tooltip.'
		);
		$this->assertStringContainsString(
			'gatherpress-tooltip',
			$with_link,
			'The context should keep the full text, so the note can come back when the link goes away.'
		);
	}

	/**
	 * The first tag of some markup, with its attributes in name order, and its text.
	 *
	 * @since 0.37.2
	 *
	 * @param string $html The markup.
	 *
	 * @return array{tag: string|null, attributes: array<string, mixed>, text: string} The tag, attributes and text.
	 */
	private function tag_and_attributes( string $html ): array {
		$tag        = new WP_HTML_Tag_Processor( $html );
		$attributes = array();

		$tag->next_tag();

		foreach ( (array) $tag->get_attribute_names_with_prefix( '' ) as $name ) {
			$attributes[ $name ] = $tag->get_attribute( $name );
		}

		ksort( $attributes );

		return array(
			'tag'        => $tag->get_tag(),
			'attributes' => $attributes,
			'text'       => wp_strip_all_tags( $html ),
		);
	}

	/**
	 * Tests limit_link_text keeps only the text, line breaks and tooltips.
	 *
	 * @since 0.37.1
	 * @covers ::limit_link_text
	 *
	 * @return void
	 */
	public function test_limit_link_text(): void {
		$instance = Online_Event::get_instance();
		$tooltip  = '<span class="gatherpress-tooltip" data-gatherpress-tooltip="Note" '
			. 'data-gatherpress-tooltip-text-color="#fff" data-gatherpress-tooltip-bg-color="#000" '
			. 'tabindex="0">here</span>';

		// WordPress 7.2 orders the kept attributes differently, which reads the same.
		$this->assertSame(
			$this->tag_and_attributes( $tooltip ),
			$this->tag_and_attributes( $instance->limit_link_text( $tooltip ) ),
			'The tooltip format should stay.'
		);
		$this->assertSame(
			'Join online<br>now',
			$instance->limit_link_text( '<strong>Join</strong> <a href="https://example.test/">online</a><br>now' ),
			'Other markup should be reduced to its text, and line breaks should stay.'
		);
		$this->assertSame(
			'<span class="gatherpress-tooltip" data-gatherpress-tooltip="Note">here</span>',
			$instance->limit_link_text(
				'<span class="gatherpress-tooltip" data-gatherpress-tooltip="Note" data-extra="1" '
					. 'style="color: red">here</span>'
			),
			'Attributes other than the tooltip format\'s should go.'
		);
	}

	/**
	 * Tests the online-event-link block shows only the text, line breaks and tooltips.
	 *
	 * @since 0.37.1
	 * @covers ::limit_link_text
	 *
	 * @return void
	 */
	public function test_online_event_link_render_limits_link_text(): void {
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$block    = sprintf(
			'<!-- wp:gatherpress/online-event-link %s /-->',
			wp_json_encode( array( 'linkText' => '<em>Join</em><br><span data-extra="1">here</span>' ) )
		);

		$this->go_to( get_permalink( $event_id ) );

		$output = do_blocks( $block );

		$this->assertStringNotContainsString(
			'data-extra',
			$output,
			'Other attributes should not be shown or kept in the context.'
		);
		$this->assertStringNotContainsString( '<em>', $output, 'Other markup should be reduced to its text.' );
		$this->assertStringContainsString(
			'Join<br><span>here</span>',
			$output,
			'The text and line breaks should stay.'
		);
	}

	/**
	 * Tests the online-event-link block falls back to the default text when nothing of its link text is left.
	 *
	 * @since 0.37.1
	 * @covers ::limit_link_text
	 *
	 * @return void
	 */
	public function test_online_event_link_render_default_text_after_limiting(): void {
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$block    = sprintf(
			'<!-- wp:gatherpress/online-event-link %s /-->',
			wp_json_encode( array( 'linkText' => '<em></em>' ) )
		);

		$this->go_to( get_permalink( $event_id ) );

		$output = do_blocks( $block );

		$this->assertMatchesRegularExpression(
			'#<span class="gatherpress-online-event__text">\s*Online event\s*</span>#',
			$output,
			'The visible text should be the default.'
		);
		$this->assertStringContainsString(
			'"linkText":"Online event"',
			$output,
			'The context should hold the default text.'
		);
	}
}
