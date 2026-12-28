<?php
/**
 * Class handles unit tests for GatherPress\Core\Blocks\Rsvp.
 *
 * @package GatherPress\Core
 * @since 0.33.0
 */

namespace GatherPress\Tests\Core\Blocks;

use GatherPress\Core\Blocks\Dropdown;
use GatherPress\Core\Blocks\Rsvp;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Rsvp as Core_Rsvp;
use GatherPress\Core\Event\Setup;
use GatherPress\Core\Settings;
use GatherPress\Tests\Base;
use PasswordHash;
use PMC\Unit_Test\Utility;
use WP_HTML_Tag_Processor;

/**
 * Class Test_Rsvp.
 *
 * @coversDefaultClass \GatherPress\Core\Blocks\Rsvp
 */
class Test_Rsvp extends Base {

	/**
	 * Tests the setup_hooks method.
	 *
	 * Verifies that the appropriate filters are registered during setup,
	 * ensuring the hooks are properly configured for the RSVP block.
	 *
	 * @since 0.33.0
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance          = Rsvp::get_instance();
		$render_block_hook = sprintf( 'render_block_%s', Rsvp::BLOCK_NAME );
		$general_block     = \GatherPress\Core\Blocks\General_Block::get_instance();
		$hooks             = array(
			array(
				'type'     => 'filter',
				'name'     => $render_block_hook,
				'priority' => 10,
				'callback' => array( $instance, 'transform_block_content' ),
			),
			array(
				'type'     => 'filter',
				'name'     => $render_block_hook,
				'priority' => 10,
				'callback' => array( $instance, 'apply_rsvp_button_interactivity' ),
			),
			array(
				'type'     => 'filter',
				'name'     => $render_block_hook,
				'priority' => 11,
				'callback' => array( $instance, 'apply_guest_count_watch' ),
			),
			array(
				'type'     => 'filter',
				'name'     => $render_block_hook,
				'priority' => 9,
				'callback' => array( $instance, 'apply_guests_input_interactivity' ),
			),
			array(
				'type'     => 'filter',
				'name'     => $render_block_hook,
				'priority' => 12,
				'callback' => array( $instance, 'submit_rsvp_without_javascript' ),
			),
			array(
				'type'     => 'filter',
				'name'     => $render_block_hook,
				'priority' => 10,
				'callback' => array( $general_block, 'process_guests_field' ),
			),
			array(
				'type'     => 'filter',
				'name'     => $render_block_hook,
				'priority' => 10,
				'callback' => array( $general_block, 'process_anonymous_field' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * Tests the transform_block_content method for an active event.
	 *
	 * Verifies that the RSVP block content is correctly transformed
	 * based on the current user's RSVP status. Specifically, ensures:
	 * - The active RSVP status is marked and displayed correctly.
	 * - The appropriate interactive attributes are added to the block.
	 * - Content for other statuses is marked as not visible.
	 * - Past status content is excluded.
	 *
	 * @since 0.33.0
	 * @covers ::transform_block_content
	 *
	 * @return void
	 */
	public function test_transform_block_content_active_event(): void {
		$instance = Rsvp::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);
		$user     = $this->mock->user( true )->get();
		$rsvp     = new Core_Rsvp( $post_id );

		$save_result = $rsvp->save( $user->ID, 'attending' );

		$block = array(
			'blockName'   => 'gatherpress/rsvp-v2',
			'attrs'       => array(
				'postId'                => $post_id,
				'selectedStatus'        => 'no_status',
				'serializedInnerBlocks' => wp_json_encode(
					array(
						'no_status'     => '<!-- wp:paragraph --><p>No status content</p><!-- /wp:paragraph -->',
						'attending'     => '<!-- wp:paragraph --><p>Attending content</p><!-- /wp:paragraph -->',
						'waiting_list'  => '<!-- wp:paragraph --><p>Waiting List content</p><!-- /wp:paragraph -->',
						'not_attending' => '<!-- wp:paragraph --><p>Not Attending content</p><!-- /wp:paragraph -->',
						'past'          => '<!-- wp:paragraph --><p>Past content</p><!-- /wp:paragraph -->',
					)
				),
			),
			'innerBlocks' => array(
				array(
					'blockName'    => 'core/paragraph',
					'attrs'        => array(),
					'innerBlocks'  => array(),
					'innerHTML'    => '<p>No status content</p>',
					'innerContent' => array( '<p>No status content</p>' ),
				),
			),
		);

		$block_content = sprintf(
			'<div class="wp-block-gatherpress-rsvp" data-post-id="%d"></div>',
			$post_id
		);

		$result = $instance->transform_block_content( $block_content, $block );

		$this->assertStringContainsString(
			'data-wp-interactive="gatherpress"',
			$result,
			'The transform_block_content method should add the data-wp-interactive attribute to the RSVP block '
			. 'for interactivity.'
		);
		$this->assertStringContainsString(
			'data-rsvp-status="attending"',
			$result,
			'The transform_block_content method should correctly mark the active RSVP status as attending.'
		);
		$this->assertStringContainsString(
			'<div class="" data-rsvp-status="attending"><p class="wp-block-paragraph">Attending content</p></div>',
			$result,
			'The transform_block_content method should display content for the attending status without a '
			. 'visibility class.'
		);
		$this->assertStringContainsString(
			'<div class="gatherpress--is-hidden" data-rsvp-status="no_status">'
			. '<p class="wp-block-paragraph">No status content</p></div>',
			$result,
			'The transform_block_content method should mark content for the no_status status as not visible.'
		);
		$this->assertStringContainsString(
			'<div class="gatherpress--is-hidden" data-rsvp-status="waiting_list">'
			. '<p class="wp-block-paragraph">Waiting List content</p></div>',
			$result,
			'The transform_block_content method should mark content for the waiting_list status as not visible.'
		);
		$this->assertStringContainsString(
			'<div class="gatherpress--is-hidden" data-rsvp-status="not_attending">'
			. '<p class="wp-block-paragraph">Not Attending content</p></div>',
			$result,
			'The transform_block_content method should mark content for the not_attending status as not visible.'
		);
		$this->assertStringNotContainsString(
			'Past content',
			$result,
			'The transform_block_content method should exclude past status content from the output.'
		);
	}

	/**
	 * Coverage for the confirmation a magic link shows in the RSVP block.
	 *
	 * The confirmation renders inside the container of the RSVP's status,
	 * and only when the query argument names the RSVP the block shows, so the
	 * RSVP block of another event on the same page stays quiet.
	 *
	 * @since TBD
	 * @covers ::transform_block_content
	 * @covers ::get_confirmation_markup
	 *
	 * @return void
	 */
	public function test_transform_block_content_shows_magic_link_confirmation(): void {
		$instance = Rsvp::get_instance();
		$post_id  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$other_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$user     = $this->mock->user( true )->get();

		$rsvp_id       = ( new Core_Rsvp( $post_id ) )->save( $user->ID, 'attending' )['comment_id'];
		$other_rsvp_id = ( new Core_Rsvp( $other_id ) )->save( $user->ID, 'attending' )['comment_id'];

		$block = array(
			'blockName'   => 'gatherpress/rsvp-v2',
			'attrs'       => array(
				'postId'                => $post_id,
				'selectedStatus'        => 'no_status',
				'serializedInnerBlocks' => wp_json_encode(
					array(
						'no_status'    => '<!-- wp:paragraph --><p>No status content</p><!-- /wp:paragraph -->',
						'attending'    => '<!-- wp:paragraph --><p>Attending content</p><!-- /wp:paragraph -->',
						'waiting_list' => '<!-- wp:paragraph --><p>Waiting List content</p><!-- /wp:paragraph -->',
					)
				),
			),
			'innerBlocks' => array(),
		);

		$content = sprintf( '<div class="wp-block-gatherpress-rsvp" data-post-id="%d"></div>', $post_id );
		$render  = static function ( ?string $confirmed ) use ( $instance, $block, $content ): string {
			remove_all_filters( 'gatherpress_pre_get_http_input' );
			add_filter(
				'gatherpress_pre_get_http_input',
				static function ( $pre_value, $type, $var_name ) use ( $confirmed ) {
					return INPUT_GET === $type && Rsvp::CONFIRMED_QUERY_ARG === $var_name ? $confirmed : $pre_value;
				},
				10,
				3
			);

			return $instance->transform_block_content( $content, $block );
		};

		$this->assertStringContainsString(
			'<div class="" data-rsvp-status="attending">'
			. '<p class="gatherpress-rsvp__notice gatherpress-rsvp__confirmation" tabindex="-1"'
			. ' data-wp-init="callbacks.focusRsvpConfirmation">Your RSVP is confirmed. You are attending.</p>'
			. '<p class="wp-block-paragraph">Attending content</p></div>',
			$render( (string) $rsvp_id ),
			'Failed to assert the confirmation renders first in the container of the RSVP\'s status.'
		);
		$this->assertStringNotContainsString(
			'gatherpress-rsvp__confirmation',
			$render( (string) $other_rsvp_id ),
			'Failed to assert a confirmation for another RSVP of the same person shows nothing.'
		);
		$this->assertStringNotContainsString(
			'gatherpress-rsvp__confirmation',
			$render( null ),
			'Failed to assert a page without the query argument shows no confirmation.'
		);

		remove_all_filters( 'gatherpress_pre_get_http_input' );
	}

	/**
	 * Coverage for each branch of get_confirmation_markup.
	 *
	 * @since TBD
	 * @covers ::get_confirmation_markup
	 *
	 * @return void
	 */
	public function test_get_confirmation_markup(): void {
		$instance  = Rsvp::get_instance();
		$confirmed = '';

		add_filter(
			'gatherpress_pre_get_http_input',
			static function ( $pre_value, $type, $var_name ) use ( &$confirmed ) {
				return INPUT_GET === $type && Rsvp::CONFIRMED_QUERY_ARG === $var_name ? $confirmed : $pre_value;
			},
			10,
			3
		);

		$confirmed = '42';

		$this->assertStringContainsString(
			'>Your RSVP is confirmed. The event is full, so you are on the waiting list.</p>',
			Utility::invoke_hidden_method( $instance, 'get_confirmation_markup', array( 42, 'waiting_list' ) ),
			'Failed to assert the waiting list confirmation.'
		);
		$this->assertStringContainsString(
			'>Your RSVP is confirmed. You are attending.</p>',
			Utility::invoke_hidden_method( $instance, 'get_confirmation_markup', array( 42, 'attending' ) ),
			'Failed to assert the attending confirmation.'
		);
		$this->assertSame(
			'',
			Utility::invoke_hidden_method( $instance, 'get_confirmation_markup', array( 43, 'attending' ) ),
			'Failed to assert a query argument for another RSVP shows nothing.'
		);
		$this->assertSame(
			'',
			Utility::invoke_hidden_method( $instance, 'get_confirmation_markup', array( 42, 'not_attending' ) ),
			'Failed to assert a status without a confirmation shows nothing.'
		);

		remove_all_filters( 'gatherpress_pre_get_http_input' );
	}

	/**
	 * Tests the transform_block_content method for a past event.
	 *
	 * Verifies that the RSVP block is rendered correctly for a past event:
	 * - The content for the "past" status is included in the output.
	 * - The block does not include the data-wp-interactive attribute since the event is no longer active.
	 * - Content for other statuses, such as "attending", is excluded from the output.
	 *
	 * @since 0.33.0
	 * @covers ::transform_block_content
	 *
	 * @return void
	 */
	public function test_transform_block_content_past_event(): void {
		$instance       = Rsvp::get_instance();
		$datetime_start = wp_date( 'Y-m-d H:i:s', strtotime( '-2 day' ) );
		$datetime_end   = wp_date( 'Y-m-d H:i:s', strtotime( '-1 day' ) );
		$post           = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
				'post_meta' => array(
					'gatherpress_datetime' => wp_json_encode(
						array(
							'dateTimeStart' => '2024-01-22 18:00:00',
							'dateTimeEnd'   => '2024-01-22 20:00:00',
							'timezone'      => 'America/New_York',
						)
					),
				),
			)
		)->get();

		// Trigger to set datetimes.
		Setup::get_instance()->set_datetimes( $post->ID );

		$block = array(
			'blockName' => 'gatherpress/rsvp-v2',
			'attrs'     => array(
				'postId'                => $post->ID,
				'serializedInnerBlocks' => wp_json_encode(
					array(
						'past'      => '<!-- wp:paragraph --><p>Past content</p><!-- /wp:paragraph -->',
						'attending' => '<!-- wp:paragraph --><p>Attending content</p><!-- /wp:paragraph -->',
					)
				),
			),
		);

		$block_content = sprintf( '<div class="wp-block-gatherpress-rsvp" data-post-id="%d"></div>', $post->ID );
		$result        = $instance->transform_block_content( $block_content, $block );

		$this->assertStringContainsString(
			'<p class="wp-block-paragraph">Past content</p>',
			$result,
			'The transform_block_content method should include the "past" status content for a past event.'
		);
		$this->assertStringNotContainsString(
			'data-wp-interactive',
			$result,
			'The transform_block_content method should not include the data-wp-interactive attribute for a past event.'
		);
		$this->assertStringNotContainsString(
			'Attending content',
			$result,
			'The transform_block_content method should exclude content for other statuses, such as "attending", '
			. 'when the event is in the past.'
		);
	}

	/**
	 * Tests the transform_block_content method for a canceled event.
	 *
	 * Verifies that a canceled event renders the block's canceled template, or
	 * the default disabled button for a block saved without one, and excludes
	 * interactivity attributes and the other statuses' inner blocks.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::transform_block_content
	 * @covers ::get_default_canceled_template
	 * @covers ::mark_disabled_buttons
	 *
	 * @return void
	 */
	public function test_transform_block_content_canceled_event(): void {
		$instance = Rsvp::get_instance();
		$post     = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();

		( new Event_Status( $post->ID ) )->set( 'canceled' );

		$block = array(
			'blockName' => 'gatherpress/rsvp-v2',
			'attrs'     => array(
				'postId'                => $post->ID,
				'serializedInnerBlocks' => wp_json_encode(
					array(
						'past'      => '<!-- wp:paragraph --><p>Past content</p><!-- /wp:paragraph -->',
						'attending' => '<!-- wp:paragraph --><p>Attending content</p><!-- /wp:paragraph -->',
					)
				),
			),
		);

		$block_content = sprintf( '<div class="wp-block-gatherpress-rsvp" data-post-id="%d"></div>', $post->ID );
		$result        = $instance->transform_block_content( $block_content, $block );

		$this->assertStringContainsString(
			'wp-element-button">Canceled</button>',
			$result,
			'A block saved without a canceled template shows the default disabled button.'
		);

		$tag = new WP_HTML_Tag_Processor( $result );

		$this->assertTrue( $tag->next_tag( 'button' ) );
		$this->assertSame(
			'true',
			$tag->get_attribute( 'aria-disabled' ),
			'The default Canceled button is announced as unavailable.'
		);
		$this->assertSame( '-1', $tag->get_attribute( 'tabindex' ), 'Tab skips the default Canceled button.' );
		$this->assertStringContainsString( 'gatherpress--is-disabled', $result );
		$this->assertStringNotContainsString(
			'data-wp-interactive',
			$result,
			'The transform_block_content method should not include '
			. 'the data-wp-interactive attribute for a canceled event.'
		);
		$this->assertStringNotContainsString(
			'Attending content',
			$result
		);
		$this->assertStringNotContainsString(
			'Past content',
			$result
		);

		$block['attrs']['serializedInnerBlocks'] = wp_json_encode(
			array(
				'canceled'  => '<!-- wp:paragraph --><p>Canceled content</p><!-- /wp:paragraph -->',
				'attending' => '<!-- wp:paragraph --><p>Attending content</p><!-- /wp:paragraph -->',
			)
		);

		$result = $instance->transform_block_content( $block_content, $block );

		$this->assertStringContainsString( 'Canceled content', $result, 'The saved canceled template renders.' );
		$this->assertStringNotContainsString( 'Attending content', $result );
	}

	/**
	 * Tests that a past event's saved "Past Event" button is not offered as a control.
	 *
	 * The past template is saved in the event's block markup, so the button
	 * gets marked when the block renders, including for events saved before
	 * this change.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::transform_block_content
	 * @covers ::mark_disabled_buttons
	 *
	 * @return void
	 */
	public function test_transform_block_content_past_event_disables_button(): void {
		$instance = Rsvp::get_instance();
		$post     = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
				'post_meta' => array(
					'gatherpress_datetime' => wp_json_encode(
						array(
							'dateTimeStart' => '2024-01-22 18:00:00',
							'dateTimeEnd'   => '2024-01-22 20:00:00',
							'timezone'      => 'America/New_York',
						)
					),
				),
			)
		)->get();

		Setup::get_instance()->set_datetimes( $post->ID );

		$past_template = '<!-- wp:buttons {"align":"center","layout":{"type":"flex","justifyContent":"center"}} -->'
			. '<div class="wp-block-buttons aligncenter">'
			. '<!-- wp:button {"tagName":"button","className":"gatherpress--is-disabled"} -->'
			. '<div class="wp-block-button gatherpress--is-disabled">'
			. '<button type="button" class="wp-block-button__link wp-element-button">Past Event</button>'
			. '</div><!-- /wp:button --></div><!-- /wp:buttons -->';
		$block         = array(
			'blockName' => 'gatherpress/rsvp-v2',
			'attrs'     => array(
				'postId'                => $post->ID,
				'serializedInnerBlocks' => wp_json_encode( array( 'past' => $past_template ) ),
			),
		);
		$block_content = sprintf( '<div class="wp-block-gatherpress-rsvp" data-post-id="%d"></div>', $post->ID );
		$tag           = new WP_HTML_Tag_Processor( $instance->transform_block_content( $block_content, $block ) );

		$this->assertTrue( $tag->next_tag( 'button' ), 'The Past Event button renders.' );
		$this->assertSame(
			'true',
			$tag->get_attribute( 'aria-disabled' ),
			'The Past Event button is announced as unavailable.'
		);
		$this->assertSame( '-1', $tag->get_attribute( 'tabindex' ), 'Tab skips the Past Event button.' );
	}

	/**
	 * A disabled button that also carries the trigger-update class stays unavailable.
	 *
	 * The render filters run in order, so this goes through all of them: the
	 * interactivity filter must not put the button back in the Tab order.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::apply_rsvp_button_interactivity
	 * @covers ::mark_disabled_buttons
	 *
	 * @return void
	 */
	public function test_render_filters_keep_a_disabled_trigger_button_unavailable(): void {
		$post = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
				'post_meta' => array(
					'gatherpress_datetime' => wp_json_encode(
						array(
							'dateTimeStart' => '2024-01-22 18:00:00',
							'dateTimeEnd'   => '2024-01-22 20:00:00',
							'timezone'      => 'America/New_York',
						)
					),
				),
			)
		)->get();

		Setup::get_instance()->set_datetimes( $post->ID );

		$classes       = 'gatherpress--is-disabled gatherpress-rsvp--trigger-update';
		$past_template = '<!-- wp:button {"tagName":"button","className":"' . $classes . '"} -->'
			. '<div class="wp-block-button ' . $classes . '">'
			. '<button type="button" class="wp-block-button__link wp-element-button">Past Event</button>'
			. '</div><!-- /wp:button -->';
		$block         = array(
			'blockName' => Rsvp::BLOCK_NAME,
			'attrs'     => array(
				'postId'                => $post->ID,
				'serializedInnerBlocks' => wp_json_encode( array( 'past' => $past_template ) ),
			),
		);
		$block_content = sprintf( '<div class="wp-block-gatherpress-rsvp" data-post-id="%d"></div>', $post->ID );
		$tag           = new WP_HTML_Tag_Processor(
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, not a GatherPress one.
			apply_filters( 'render_block_' . Rsvp::BLOCK_NAME, $block_content, $block )
		);

		$this->assertTrue( $tag->next_tag( 'button' ), 'The Past Event button renders.' );
		$this->assertSame( '-1', $tag->get_attribute( 'tabindex' ), 'Tab still skips the Past Event button.' );
		$this->assertSame( 'true', $tag->get_attribute( 'aria-disabled' ), 'The button stays unavailable.' );
		$this->assertNull(
			$tag->get_attribute( 'data-wp-on--click' ),
			'The unavailable button gets no click handler.'
		);
	}

	/**
	 * Tests that only the controls carrying, or wrapped by, the disabled class get marked.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::mark_disabled_buttons
	 *
	 * @return void
	 */
	public function test_mark_disabled_buttons(): void {
		$instance = Rsvp::get_instance();
		$markup   = '<div class="wp-block-button gatherpress--is-disabled"><button id="wrapped">Past</button></div>'
			. '<a id="link" href="#" class="gatherpress--is-disabled">Link</a>'
			. '<p id="text" class="gatherpress--is-disabled"><span id="span">Note</span></p>'
			. '<button id="other">Other</button>'
			. '<div class="gatherpress--is-disabled"></div>'
			. '<a id="after" href="/details">Details</a>'
			. '<div class="gatherpress--is-disabled"><span><button id="nested">Past</button></span></div>'
			. '<button id="last">Last</button>';
		$tag      = new WP_HTML_Tag_Processor(
			Utility::invoke_hidden_method( $instance, 'mark_disabled_buttons', array( $markup ) )
		);
		$marked   = array();

		while ( $tag->next_tag() ) {
			$id = $tag->get_attribute( 'id' );

			if ( is_string( $id ) ) {
				$marked[ $id ] = array( $tag->get_attribute( 'aria-disabled' ), $tag->get_attribute( 'tabindex' ) );
			}
		}

		$this->assertSame(
			array(
				'wrapped' => array( 'true', '-1' ),
				'link'    => array( 'true', '-1' ),
				'text'    => array( null, null ),
				'span'    => array( null, null ),
				'other'   => array( null, null ),
				'after'   => array( null, null ),
				'nested'  => array( 'true', '-1' ),
				'last'    => array( null, null ),
			),
			$marked,
			'A control anywhere inside a disabled element, and a disabled link, are marked; a control after one is not.'
		);
	}

	/**
	 * Tests the transform_block_content method when inner blocks are missing.
	 *
	 * Verifies that the RSVP block is rendered correctly even if the
	 * inner blocks are not provided. Specifically checks that:
	 * - The block includes the data-wp-interactive attribute.
	 * - The block includes the data-wp-context attribute.
	 * - The RSVP status is set to "no_status".
	 *
	 * @since 0.33.0
	 * @covers ::transform_block_content
	 *
	 * @return void
	 */
	public function test_transform_block_content_missing_inner_blocks(): void {
		$instance = Rsvp::get_instance();
		$post_id  = $this->factory()->post->create(
			array( 'post_type' => Event::POST_TYPE )
		);

		$block = array(
			'blockName' => 'gatherpress/rsvp-v2',
			'attrs'     => array( 'postId' => $post_id ),
		);

		$block_content = sprintf( '<div class="wp-block-gatherpress-rsvp" data-post-id="%d"></div>', $post_id );
		$result        = $instance->transform_block_content( $block_content, $block );

		$this->assertStringContainsString(
			'data-wp-interactive="gatherpress"',
			$result,
			'The transform_block_content method should include the data-wp-interactive attribute '
			. 'for interactivity, even when inner blocks are missing.'
		);
		$this->assertStringContainsString(
			'data-wp-context',
			$result,
			'The transform_block_content method should include the data-wp-context attribute to provide block '
			. 'context, even when inner blocks are missing.'
		);
		$this->assertStringContainsString(
			'data-rsvp-status="no_status"',
			$result,
			'The transform_block_content method should set the RSVP status to "no_status" when inner blocks '
			. 'are missing.'
		);
	}

	/**
	 * Tests the transform_block_content method when no user is logged in.
	 *
	 * Verifies that the RSVP block is rendered correctly for a logged-out user:
	 * - The RSVP status is set to "no_status".
	 * - The user details attribute is empty (e.g., data-user-details="[]").
	 *
	 * @since 0.33.0
	 * @covers ::transform_block_content
	 *
	 * @return void
	 */
	public function test_transform_block_content_no_user(): void {
		$instance = Rsvp::get_instance();
		$post_id  = $this->factory()->post->create(
			array( 'post_type' => Event::POST_TYPE )
		);

		wp_set_current_user( 0 );

		$block = array(
			'blockName' => 'gatherpress/rsvp-v2',
			'attrs'     => array(
				'postId'                => $post_id,
				'serializedInnerBlocks' => wp_json_encode(
					array(
						'no_status' => '<!-- wp:paragraph --><p>No status content</p><!-- /wp:paragraph -->',
					),
				),
			),
		);

		$block_content = sprintf( '<div class="wp-block-gatherpress-rsvp" data-post-id="%d"></div>', $post_id );
		$result        = $instance->transform_block_content( $block_content, $block );

		$this->assertStringContainsString(
			'data-rsvp-status="no_status"',
			$result,
			'The transform_block_content method should set the RSVP status to "no_status" when no user is logged in.'
		);
		$this->assertStringContainsString(
			'data-user-details="[]"',
			$result,
			'The transform_block_content method should set an empty data-user-details attribute for logged-out users.'
		);
	}

	/**
	 * Tests the apply_rsvp_button_interactivity method for a button element.
	 *
	 * Ensures that the interactivity attributes are correctly added to
	 * the RSVP button, making it accessible and interactive.
	 *
	 * Specifically checks for:
	 * - The data-wp-interactive attribute with the correct value.
	 * - The data-wp-on--click attribute for the appropriate action.
	 * - The role="button" attribute for accessibility.
	 * - The tabindex="0" attribute for keyboard navigation.
	 *
	 * @since 0.33.0
	 * @covers ::apply_rsvp_button_interactivity
	 *
	 * @return void
	 */
	public function test_apply_rsvp_button_interactivity_for_button(): void {
		$instance = Rsvp::get_instance();
		$input    = '<div class="gatherpress-rsvp--trigger-update"><button>RSVP</button></div>';
		$output   = $instance->apply_rsvp_button_interactivity( $input );

		$this->assertStringContainsString(
			'data-wp-interactive="gatherpress"',
			$output,
			'The apply_rsvp_button_interactivity method should add the data-wp-interactive attribute with the '
			. 'correct value.'
		);
		$this->assertStringContainsString(
			'data-wp-on--click="actions.updateRsvp"',
			$output,
			'The apply_rsvp_button_interactivity method should add the data-wp-on--click attribute with the '
			. 'updateRsvp action.'
		);
		$this->assertStringContainsString(
			'role="button"',
			$output,
			'The apply_rsvp_button_interactivity method should add the role="button" attribute for accessibility.'
		);
		$this->assertStringContainsString(
			'tabindex="0"',
			$output,
			'The apply_rsvp_button_interactivity method should add the tabindex="0" attribute for keyboard navigation.'
		);
	}

	/**
	 * Tests the apply_rsvp_button_interactivity method for a link element.
	 *
	 * Ensures that the interactivity attributes are correctly added to
	 * the RSVP link, making it behave like a button while maintaining
	 * accessibility and interactivity.
	 *
	 * Specifically checks for:
	 * - The data-wp-interactive attribute with the correct value.
	 * - The data-wp-on--click attribute for the appropriate action.
	 * - The role="button" attribute for accessibility.
	 *
	 * @since 0.33.0
	 * @covers ::apply_rsvp_button_interactivity
	 *
	 * @return void
	 */
	public function test_apply_rsvp_button_interactivity_for_link(): void {
		$instance = Rsvp::get_instance();
		$input    = '<div class="gatherpress-rsvp--trigger-update"><a href="#">RSVP</a></div>';
		$output   = $instance->apply_rsvp_button_interactivity( $input );

		$this->assertStringContainsString(
			'data-wp-interactive="gatherpress"',
			$output,
			'The apply_rsvp_button_interactivity method should add the data-wp-interactive attribute with the '
			. 'correct value to the RSVP link.'
		);
		$this->assertStringContainsString(
			'data-wp-on--click="actions.updateRsvp"',
			$output,
			'The apply_rsvp_button_interactivity method should add the data-wp-on--click attribute with the '
			. 'updateRsvp action to the RSVP link.'
		);
		$this->assertStringContainsString(
			'role="button"',
			$output,
			'The apply_rsvp_button_interactivity method should add the role="button" attribute to the RSVP link '
			. 'for accessibility.'
		);
	}

	/**
	 * Tests the apply_rsvp_button_interactivity method with a status-specific class.
	 *
	 * Ensures that when the RSVP element includes a status-specific class
	 * (e.g., gatherpress-rsvp--trigger-update__attending), the correct data-set-status
	 * attribute is added to reflect the status.
	 *
	 * Specifically checks for:
	 * - The data-set-status attribute with the correct status value.
	 *
	 * @since 0.33.0
	 * @covers ::apply_rsvp_button_interactivity
	 *
	 * @return void
	 */
	public function test_apply_rsvp_button_interactivity_with_status(): void {
		$instance = Rsvp::get_instance();
		$input    = '<div class="gatherpress-rsvp--trigger-update__attending"><button>Attending</button></div>';
		$output   = $instance->apply_rsvp_button_interactivity( $input );

		$this->assertStringContainsString(
			'data-set-status="attending"',
			$output,
			'The apply_rsvp_button_interactivity method should add the data-set-status attribute with the correct '
			. 'status value when a status-specific class is present.'
		);
	}

	/**
	 * Tests the apply_guest_count_watch method with no guests.
	 *
	 * Ensures that when the guest count is zero, the appropriate
	 * data-wp-watch attribute and visibility class are applied
	 * to the guest count display element.
	 *
	 * @since 0.33.0
	 * @covers ::apply_guest_count_watch
	 *
	 * @return void
	 */
	public function test_apply_guest_count_watch_with_no_guests(): void {
		$instance = Rsvp::get_instance();
		$input    = '<div data-user-details=\'{"guests":0}\'>'
			. '<div class="wp-block-gatherpress-rsvp-guest-count-display">Guest Count</div></div>';
		$expected = '<div data-user-details=\'{"guests":0}\'>'
			. '<div data-wp-watch="callbacks.updateGuestCountDisplay" '
			. 'class="wp-block-gatherpress-rsvp-guest-count-display gatherpress--is-hidden">Guest Count</div></div>';
		$result   = $instance->apply_guest_count_watch( $input );

		$this->assertSame(
			$expected,
			$result,
			'The apply_guest_count_watch method should correctly apply the data-wp-watch attribute and visibility '
			. 'class when the guest count is zero.'
		);
	}

	/**
	 * Tests the apply_guest_count_watch method with guests.
	 *
	 * Ensures that when the guest count is greater than zero, the appropriate
	 * data-wp-watch attribute is applied without adding the visibility class
	 * to the guest count display element.
	 *
	 * @since 0.33.0
	 * @covers ::apply_guest_count_watch
	 *
	 * @return void
	 */
	public function test_apply_guest_count_watch_with_guests(): void {
		$instance = Rsvp::get_instance();
		$input    = '<div data-user-details=\'{"guests":2}\'>'
			. '<div class="wp-block-gatherpress-rsvp-guest-count-display">Guest Count</div></div>';
		$expected = '<div data-user-details=\'{"guests":2}\'>'
			. '<div data-wp-watch="callbacks.updateGuestCountDisplay" '
			. 'class="wp-block-gatherpress-rsvp-guest-count-display">Guest Count</div></div>';
		$result   = $instance->apply_guest_count_watch( $input );

		$this->assertSame(
			$expected,
			$result,
			'The apply_guest_count_watch method should correctly apply the data-wp-watch attribute without adding '
			. 'the gatherpress--is-hidden class when the guest count is greater than zero.'
		);
	}

	/**
	 * Tests the apply_guest_count_watch method when user details are missing.
	 *
	 * Ensures that when there are no user details in the input,
	 * the data-wp-watch attribute and the visibility class are correctly applied
	 * to the guest count display element.
	 *
	 * @since 0.33.0
	 * @covers ::apply_guest_count_watch
	 *
	 * @return void
	 */
	public function test_apply_guest_count_watch_no_user_details(): void {
		$instance = Rsvp::get_instance();
		$input    = '<div><div class="wp-block-gatherpress-rsvp-guest-count-display">Guest Count</div></div>';
		$expected = '<div><div data-wp-watch="callbacks.updateGuestCountDisplay" '
			. 'class="wp-block-gatherpress-rsvp-guest-count-display gatherpress--is-hidden">Guest Count</div></div>';
		$result   = $instance->apply_guest_count_watch( $input );

		$this->assertSame(
			$expected,
			$result,
			'The apply_guest_count_watch method should correctly apply the data-wp-watch attribute and the '
			. 'gatherpress--is-hidden class when no user details are present.'
		);
	}

	/**
	 * Tests the handle_rsvp_form_fields method for guest count field with allowed guests.
	 *
	 * Ensures that when guest count field is rendered and guests are allowed (guest_limit > 0),
	 * the appropriate interactivity attributes are added to the input field.
	 *
	 * @since 0.33.0
	 * @covers ::handle_rsvp_form_fields
	 *
	 * @return void
	 */
	public function test_handle_rsvp_form_fields_guest_count_allowed(): void {
		$instance = Rsvp::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Add post meta.
		add_post_meta( $post_id, 'gatherpress_guest_limit', 5 );

		// Set the WordPress global query context by visiting the post.
		$this->go_to( get_permalink( $post_id ) );

		$block = array(
			'attrs' => array(
				'fieldName' => 'gatherpress_rsvp_guests',
			),
		);

		$block_content = '<input type="number" name="gatherpress_rsvp_guests" value="0" />';
		$result        = $instance->handle_rsvp_form_fields( $block_content, $block );

		$this->assertStringContainsString(
			'data-wp-interactive="gatherpress"',
			$result,
			'The handle_rsvp_form_fields method should add the data-wp-interactive attribute for guest count field.'
		);
		$this->assertStringContainsString(
			'data-wp-watch="callbacks.setGuestCount"',
			$result,
			'The handle_rsvp_form_fields method should add the data-wp-watch attribute with the setGuestCount callback.'
		);
		$this->assertStringContainsString(
			'data-wp-on--change="actions.updateGuestCount"',
			$result,
			'The handle_rsvp_form_fields method should add the data-wp-on--change attribute with the '
			. 'updateGuestCount action.'
		);
		$this->assertStringContainsString(
			'data-wp-on--blur="actions.saveGuestCount"',
			$result,
			'A guest count still waiting to be saved is saved when the field loses focus.'
		);
		$this->assertStringContainsString(
			'data-wp-on--focus="actions.prepareGuestCount"',
			$result,
			'The nonce is fetched when the field gets focus, before any count waits to be saved.'
		);
		$this->assertStringContainsString(
			'max="5"',
			$result,
			'The handle_rsvp_form_fields method should add the max attribute with the guest limit value.'
		);
	}

	/**
	 * Tests the handle_rsvp_form_fields method for guest count field when guests are not allowed.
	 *
	 * Ensures that when guests are not allowed (guest_limit is 0 or empty),
	 * the method returns empty content to hide the field.
	 *
	 * @since 0.33.0
	 * @covers ::handle_rsvp_form_fields
	 *
	 * @return void
	 */
	public function test_handle_rsvp_form_fields_guest_count_not_allowed(): void {
		$instance = Rsvp::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Add post meta.
		add_post_meta( $post_id, 'gatherpress_guest_limit', 0 );

		// Set the WordPress global query context by visiting the post.
		$this->go_to( get_permalink( $post_id ) );

		$block = array(
			'attrs' => array(
				'fieldName' => 'gatherpress_rsvp_guests',
			),
		);

		$block_content = '<input type="number" name="gatherpress_rsvp_guests" value="0" />';
		$result        = $instance->handle_rsvp_form_fields( $block_content, $block );

		$this->assertStringContainsString(
			'data-wp-interactive="gatherpress"',
			$result,
			'The handle_rsvp_form_fields method should add interactivity attributes. Field visibility is handled '
			. 'by RSVP Form.'
		);
	}

	/**
	 * Tests the handle_rsvp_form_fields method for anonymous checkbox field when enabled.
	 *
	 * Ensures that when anonymous RSVP is enabled, the appropriate interactivity
	 * attributes are added to the checkbox input field.
	 *
	 * @since 0.33.0
	 * @covers ::handle_rsvp_form_fields
	 *
	 * @return void
	 */
	public function test_handle_rsvp_form_fields_anonymous_enabled(): void {
		$instance = Rsvp::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Add post meta.
		add_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', true );

		// Set the WordPress global query context by visiting the post.
		$this->go_to( get_permalink( $post_id ) );

		$block = array(
			'attrs' => array(
				'fieldName' => 'gatherpress_rsvp_anonymous',
			),
		);

		$block_content = '<input type="checkbox" name="gatherpress_rsvp_anonymous" value="1" />';
		$result        = $instance->handle_rsvp_form_fields( $block_content, $block );

		$this->assertStringContainsString(
			'data-wp-interactive="gatherpress"',
			$result,
			'The handle_rsvp_form_fields method should add the data-wp-interactive attribute for anonymous '
			. 'checkbox field.'
		);
		$this->assertStringContainsString(
			'data-wp-on--change="actions.updateAnonymous"',
			$result,
			'The handle_rsvp_form_fields method should add the data-wp-on--change attribute with the '
			. 'updateAnonymous action.'
		);
		$this->assertStringContainsString(
			'data-wp-watch="callbacks.monitorAnonymousStatus"',
			$result,
			'The handle_rsvp_form_fields method should add the data-wp-watch attribute with the '
			. 'monitorAnonymousStatus callback.'
		);
	}

	/**
	 * Tests the handle_rsvp_form_fields method for anonymous checkbox field when disabled.
	 *
	 * Ensures that when anonymous RSVP is disabled, the method returns empty content
	 * to hide the field from the frontend.
	 *
	 * @since 0.33.0
	 * @covers ::handle_rsvp_form_fields
	 *
	 * @return void
	 */
	public function test_handle_rsvp_form_fields_anonymous_disabled(): void {
		$instance = Rsvp::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Add post meta.
		add_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', false );

		// Set the WordPress global query context by visiting the post.
		$this->go_to( get_permalink( $post_id ) );

		$block = array(
			'attrs' => array(
				'fieldName' => 'gatherpress_rsvp_anonymous',
			),
		);

		$block_content = '<input type="checkbox" name="gatherpress_rsvp_anonymous" value="1" />';
		$result        = $instance->handle_rsvp_form_fields( $block_content, $block );

		$this->assertStringContainsString(
			'data-wp-interactive="gatherpress"',
			$result,
			'The handle_rsvp_form_fields method should add interactivity attributes. Field visibility is handled '
			. 'by RSVP Form.'
		);
	}

	/**
	 * Tests the handle_rsvp_form_fields method for non-RSVP form fields.
	 *
	 * Ensures that form fields that are not RSVP-related are returned unmodified,
	 * allowing other form-field blocks to function normally.
	 *
	 * @since 0.33.0
	 * @covers ::handle_rsvp_form_fields
	 *
	 * @return void
	 */
	public function test_handle_rsvp_form_fields_non_rsvp_field(): void {
		$instance = Rsvp::get_instance();
		$block    = array(
			'attrs' => array(
				'fieldName' => 'some_other_field',
			),
		);

		$block_content = '<input type="text" name="some_other_field" value="" />';
		$result        = $instance->handle_rsvp_form_fields( $block_content, $block );

		$this->assertSame(
			$block_content,
			$result,
			'The handle_rsvp_form_fields method should return unmodified content for non-RSVP form fields.'
		);
	}

	/**
	 * Tests the handle_rsvp_form_fields method when fieldName attribute is missing.
	 *
	 * Ensures that when no fieldName is provided in the block attributes,
	 * the method returns the original content unmodified.
	 *
	 * @since 0.33.0
	 * @covers ::handle_rsvp_form_fields
	 *
	 * @return void
	 */
	public function test_handle_rsvp_form_fields_missing_field_name(): void {
		$instance = Rsvp::get_instance();
		$block    = array(
			'attrs' => array(),
		);

		$block_content = '<input type="text" name="test_field" value="" />';
		$result        = $instance->handle_rsvp_form_fields( $block_content, $block );

		$this->assertSame(
			$block_content,
			$result,
			'The handle_rsvp_form_fields method should return unmodified content when fieldName attribute is missing.'
		);
	}

	/**
	 * Tests the handle_rsvp_form_fields method for guest count field with multiple input elements.
	 *
	 * Ensures that when there are multiple input elements in the content,
	 * only the one with the matching name attribute gets the interactivity attributes.
	 *
	 * @since 0.33.0
	 * @covers ::handle_rsvp_form_fields
	 *
	 * @return void
	 */
	public function test_handle_rsvp_form_fields_guest_count_multiple_inputs(): void {
		$instance = Rsvp::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Add post meta.
		add_post_meta( $post_id, 'gatherpress_guest_limit', 3 );

		// Set the WordPress global query context by visiting the post.
		$this->go_to( get_permalink( $post_id ) );

		$block = array(
			'attrs' => array(
				'fieldName' => 'gatherpress_rsvp_guests',
			),
		);

		$block_content = '<div><input type="text" name="other_field" value="" />'
			. '<input type="number" name="gatherpress_rsvp_guests" value="0" /></div>';
		$result        = $instance->handle_rsvp_form_fields( $block_content, $block );

		// Check that only the guest count input gets the attributes.
		$this->assertStringContainsString(
			'name="gatherpress_rsvp_guests"',
			$result,
			'The handle_rsvp_form_fields method should preserve the guest count input field name.'
		);
		$this->assertStringContainsString(
			'data-wp-interactive="gatherpress"',
			$result,
			'The handle_rsvp_form_fields method should add the data-wp-interactive attribute to the guest count '
			. 'input field.'
		);
		$this->assertStringContainsString(
			'name="other_field" value=""',
			$result,
			'The handle_rsvp_form_fields method should leave other input fields unmodified.'
		);
		// Ensure the other field doesn't have interactivity attributes.
		$this->assertStringNotContainsString(
			'name="other_field" value="" data-wp-interactive',
			$result,
			'The handle_rsvp_form_fields method should not add interactivity attributes to non-matching input fields.'
		);
	}

	/**
	 * Test transform_block_content with non-event post.
	 *
	 * Verifies that the method returns an empty string when called
	 * on a post that is not an event post type.
	 *
	 * @covers ::transform_block_content
	 *
	 * @return void
	 */
	public function test_transform_block_content_with_non_event_post(): void {
		$instance = Rsvp::get_instance();
		$post     = $this->mock->post(
			array(
				'post_type' => 'post',
			)
		)->get();

		$block_content = '<div class="wp-block-gatherpress-rsvp"></div>';
		$block         = array(
			'blockName' => 'gatherpress/rsvp-v2',
			'attrs'     => array(
				'postId' => $post->ID,
			),
		);

		$result = $instance->transform_block_content( $block_content, $block );

		// Tests: return ''; (when post is not an event).
		$this->assertSame(
			'',
			$result,
			'Should return empty string for non-event post.'
		);
	}

	/**
	 * Test transform_block_content returns empty string when RSVP is disabled for the event.
	 *
	 * @covers ::transform_block_content
	 *
	 * @return void
	 */
	public function test_transform_block_content_rsvp_disabled(): void {
		$instance = Rsvp::get_instance();
		$post     = $this->mock->post(
			array(
				'post_type'   => \GatherPress\Core\Event::POST_TYPE,
				'post_status' => 'publish',
			)
		)->get();

		// Set rsvp_mode to per_event_enabled so that per-event disabling is respected.
		Settings::get_instance()->set( 'rsvp_mode', 'per_event_enabled' );

		// Explicitly disable RSVP for this event.
		update_post_meta( $post->ID, 'gatherpress_enable_rsvp', 0 );

		$block_content = '<div class="wp-block-gatherpress-rsvp"></div>';
		$block         = array(
			'blockName' => 'gatherpress/rsvp-v2',
			'attrs'     => array(
				'postId' => $post->ID,
			),
		);

		$result = $instance->transform_block_content( $block_content, $block );

		$this->assertSame(
			'',
			$result,
			'Should return empty string when RSVP is disabled for the event.'
		);

		delete_post_meta( $post->ID, 'gatherpress_enable_rsvp' );

		// Restore the setting for other tests.
		Settings::get_instance()->set( 'rsvp_mode', 'enabled' );
	}

	/**
	 * Test transform_block_content keeps a password-protected event's RSVP behind its password.
	 *
	 * In a block template the RSVP block renders outside the post content,
	 * where the password form would otherwise hide it.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::transform_block_content
	 *
	 * @return void
	 */
	public function test_transform_block_content_password_protected_event(): void {
		$instance      = Rsvp::get_instance();
		$post          = $this->mock->post(
			array(
				'post_type'     => Event::POST_TYPE,
				'post_status'   => 'publish',
				'post_password' => 'secret',
			)
		)->get();
		$block_content = '<div class="wp-block-gatherpress-rsvp"></div>';
		$block         = array(
			'blockName' => 'gatherpress/rsvp-v2',
			'attrs'     => array(
				'postId' => $post->ID,
			),
		);

		$this->assertSame(
			'',
			$instance->transform_block_content( $block_content, $block ),
			'A password-protected event should keep its RSVP from a viewer without the password.'
		);

		require_once ABSPATH . WPINC . '/class-phpass.php';

		// The cookie WordPress sets once a viewer enters the post password.
		$_COOKIE[ 'wp-postpass_' . COOKIEHASH ] = ( new PasswordHash( 8, true ) )->HashPassword( 'secret' );

		$result = $instance->transform_block_content( $block_content, $block );

		unset( $_COOKIE[ 'wp-postpass_' . COOKIEHASH ] );

		$this->assertStringContainsString(
			'data-wp-interactive="gatherpress"',
			$result,
			'A password-protected event should show its RSVP to a viewer with the password.'
		);
	}

	/**
	 * Test apply_guests_input_interactivity method.
	 *
	 * Verifies that the method adds the form field filter hook
	 * and returns the block content unchanged.
	 *
	 * @covers ::apply_guests_input_interactivity
	 *
	 * @return void
	 */
	public function test_apply_guests_input_interactivity(): void {
		$instance      = Rsvp::get_instance();
		$block_content = '<div class="wp-block-gatherpress-rsvp">'
			. '<input type="number" name="gatherpress_rsvp_guests" />'
			. '</div>';

		// Remove any existing filters to ensure clean state.
		$form_field_hook = sprintf( 'render_block_%s', \GatherPress\Core\Blocks\Form_Field::BLOCK_NAME );
		remove_all_filters( $form_field_hook );

		$result = $instance->apply_guests_input_interactivity( $block_content );

		// Method should return block content unchanged.
		$this->assertSame(
			$block_content,
			$result,
			'Method should return block content unchanged.'
		);

		// Method should add the filter hook.
		$this->assertTrue(
			has_filter( $form_field_hook, array( $instance, 'handle_rsvp_form_fields' ) ) !== false,
			'Method should add the handle_rsvp_form_fields filter.'
		);

		// Clean up.
		remove_filter( $form_field_hook, array( $instance, 'handle_rsvp_form_fields' ) );
	}

	/**
	 * Creates an upcoming event, loads its page as a logged-in user, and resets the RSVP block counts.
	 *
	 * @since 0.37.0
	 *
	 * @param string $status The RSVP to save for the user first, if any.
	 * @param int    $guests The guest count to save with it.
	 *
	 * @return int The event's post ID.
	 */
	private function set_up_upcoming_event( string $status = '', int $guests = 0 ): int {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$user_id = $this->factory()->user->create();

		update_post_meta( $post_id, 'gatherpress_guest_limit', 2 );
		update_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', 1 );
		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( '+1 week' ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( '+1 week 2 hours' ) ),
				'timezone'       => 'UTC',
			)
		);
		wp_set_current_user( $user_id );

		if ( '' !== $status ) {
			( new Core_Rsvp( $post_id ) )->save( $user_id, $status, 1, $guests );
		}

		$this->go_to( get_permalink( $post_id ) );

		Utility::set_and_get_hidden_property( Rsvp::get_instance(), 'render_counts', array() );

		return $post_id;
	}

	/**
	 * Builds RSVP block markup as the earlier render filters leave it.
	 *
	 * Each status container holds an RSVP button that toggles, one that sets
	 * the waiting list, the guest count and anonymity fields, a close button
	 * and a link acting as an RSVP button.
	 *
	 * @since 0.37.0
	 *
	 * @param string[] $statuses The statuses of the containers, in order.
	 *
	 * @return string The RSVP block markup.
	 */
	private function get_rsvp_markup( array $statuses = array( 'attending', 'no_status' ) ): string {
		$html = '<div class="wp-block-gatherpress-rsvp">';

		foreach ( $statuses as $status ) {
			$html .= sprintf( '<div data-rsvp-status="%s">', $status )
				. '<button type="button" data-wp-on--click="actions.updateRsvp">Toggle</button>'
				. '<button type="button" data-wp-on--click="actions.updateRsvp" data-set-status="waiting_list">'
				. 'Wait</button>'
				. '<input type="number" name="gatherpress_rsvp_guests" value="0">'
				. '<input type="checkbox" name="gatherpress_rsvp_anonymous" value="1" checked>'
				. '<button type="button" data-close-modal>Close</button>'
				. '<a data-wp-on--click="actions.updateRsvp">Link</a>'
				. '</div>';
		}

		return $html . '</div>';
	}

	/**
	 * Asserts that a button submits a status to the given form, whatever the attribute order.
	 *
	 * @since 0.37.0
	 *
	 * @param string $html    The HTML to search.
	 * @param string $form_id The form's id.
	 * @param string $status  The status the button submits.
	 * @param string $label   The button's label.
	 *
	 * @return void
	 */
	private function assert_submits_status( string $html, string $form_id, string $status, string $label ): void {
		$this->assertMatchesRegularExpression(
			sprintf(
				'#<button (?=[^>]*form="%s")(?=[^>]*name="status")(?=[^>]*value="%s")(?=[^>]*type="submit")[^>]*>%s#',
				$form_id,
				$status,
				$label
			),
			$html,
			sprintf( 'Failed to assert that %s submits %s.', $label, $status )
		);
	}

	/**
	 * Without an RSVP, the buttons attend or set their status, closing saves
	 * nothing, and only the shown container joins the form.
	 *
	 * @since 0.37.0
	 * @covers ::submit_rsvp_without_javascript
	 * @covers ::join_rsvp_form
	 * @covers ::submit_rsvp_status
	 * @covers ::get_rsvp_form
	 *
	 * @return void
	 */
	public function test_submit_rsvp_without_javascript_without_an_rsvp(): void {
		$post_id = $this->set_up_upcoming_event();
		$form_id = sprintf( 'gatherpress-rsvp-form-%d-1', $post_id );
		$output  = Rsvp::get_instance()->submit_rsvp_without_javascript(
			$this->get_rsvp_markup(),
			array( 'attrs' => array( 'postId' => $post_id ) )
		);
		$shown   = substr( $output, (int) strpos( $output, 'data-rsvp-status="no_status"' ) );

		$this->assertStringStartsWith(
			sprintf(
				'<div id="gatherpress-rsvp-%1$d-1" class="wp-block-gatherpress-rsvp">'
				. '<form id="%2$s" method="post" action="%3$s" hidden>'
				. '<input type="hidden" name="post_id" value="%1$d">',
				$post_id,
				$form_id,
				esc_url( rest_url( 'gatherpress/v1/event/rsvp' ) )
			),
			$output,
			'The form opens the block, with no default button before there is an RSVP.'
		);
		$this->assertStringContainsString(
			sprintf( '#gatherpress-rsvp-%d-1">', $post_id ),
			$output,
			'The redirect returns to the block.'
		);
		$this->assertStringContainsString( 'name="_wpnonce"', $output, 'A logged-in visitor sends the REST nonce.' );
		$this->assert_submits_status( $shown, $form_id, 'attending', 'Toggle' );
		$this->assert_submits_status( $shown, $form_id, 'waiting_list', 'Wait' );
		$this->assertMatchesRegularExpression(
			sprintf( '#<input form="%s" type="checkbox" name="gatherpress_rsvp_anonymous" value="1"\s*>#', $form_id ),
			$shown,
			'The anonymity field joins the form, showing the saved value.'
		);
		$this->assertStringContainsString(
			'<button type="button" data-close-modal>',
			$shown,
			'Closing saves nothing yet.'
		);
		$this->assertStringContainsString(
			'<a data-wp-on--click="actions.updateRsvp">',
			$shown,
			'A link cannot submit.'
		);
		$this->assertSame(
			4,
			substr_count( $output, sprintf( 'form="%s"', $form_id ) ),
			'Only the shown container joins the form: its two RSVP buttons and two fields.'
		);
	}

	/**
	 * The form's redirect drops a magic link's confirmation, so it shows once, and closes an open dropdown.
	 *
	 * @since TBD
	 *
	 * @covers ::get_rsvp_form
	 *
	 * @return void
	 */
	public function test_get_rsvp_form_drops_the_confirmation(): void {
		$post_id = $this->set_up_upcoming_event();

		$this->go_to(
			add_query_arg(
				array(
					'ref'                     => 'x',
					Rsvp::CONFIRMED_QUERY_ARG => $post_id,
					Dropdown::OPEN_QUERY_ARG  => $post_id . '-1',
				),
				get_permalink( $post_id )
			)
		);

		$form = Utility::invoke_hidden_method(
			Rsvp::get_instance(),
			'get_rsvp_form',
			array( 'form-id', $post_id, 'attending', 'anchor' )
		);

		$this->assertStringContainsString( 'ref=x#anchor', $form, 'The redirect keeps the rest of the address.' );
		$this->assertStringNotContainsString( Rsvp::CONFIRMED_QUERY_ARG, $form );
		$this->assertStringNotContainsString( Dropdown::OPEN_QUERY_ARG, $form );
	}

	/**
	 * While attending, the toggle leaves, closing saves the current status,
	 * Enter keeps it, and the fields show the saved values.
	 *
	 * @since 0.37.0
	 * @covers ::submit_rsvp_without_javascript
	 * @covers ::join_rsvp_form
	 * @covers ::get_rsvp_form
	 *
	 * @return void
	 */
	public function test_submit_rsvp_without_javascript_while_attending(): void {
		$post_id = $this->set_up_upcoming_event( 'attending', 2 );
		$form_id = sprintf( 'gatherpress-rsvp-form-%d-1', $post_id );
		$output  = Rsvp::get_instance()->submit_rsvp_without_javascript(
			$this->get_rsvp_markup(),
			array( 'attrs' => array( 'postId' => $post_id ) )
		);
		$shown   = substr( $output, 0, (int) strpos( $output, 'data-rsvp-status="no_status"' ) );

		$this->assertStringContainsString(
			sprintf(
				'<form id="%s" method="post" action="%s" hidden>'
				. '<button type="submit" name="status" value="attending" tabindex="-1"></button>',
				$form_id,
				esc_url( rest_url( 'gatherpress/v1/event/rsvp' ) )
			),
			$output,
			'The default button keeps the current status for Enter.'
		);
		$this->assert_submits_status( $shown, $form_id, 'not_attending', 'Toggle' );
		$this->assert_submits_status( $shown, $form_id, 'attending', 'Close' );
		$this->assertStringContainsString( 'name="gatherpress_rsvp_guests" value="2"', $shown );
		$this->assertMatchesRegularExpression(
			'#<input (?=[^>]*name="gatherpress_rsvp_anonymous")(?=[^>]*\bchecked\b)[^>]*>#',
			$shown,
			'The anonymity field shows the saved value.'
		);
		$this->assertStringContainsString(
			'<div data-rsvp-status="no_status"><button type="button" data-wp-on--click="actions.updateRsvp">',
			$output,
			'The hidden container is left alone.'
		);
	}

	/**
	 * An existing block id is kept, and Not Attending toggles back to Attending.
	 *
	 * @since 0.37.0
	 * @covers ::submit_rsvp_without_javascript
	 * @covers ::join_rsvp_form
	 *
	 * @return void
	 */
	public function test_submit_rsvp_without_javascript_keeps_id_and_toggles_back(): void {
		$post_id = $this->set_up_upcoming_event( 'not_attending' );
		$markup  = str_replace(
			'class="wp-block-gatherpress-rsvp"',
			'id="custom" class="wp-block-gatherpress-rsvp"',
			$this->get_rsvp_markup( array( 'not_attending' ) )
		);
		$output  = Rsvp::get_instance()->submit_rsvp_without_javascript(
			$markup,
			array( 'attrs' => array( 'postId' => $post_id ) )
		);

		$this->assertStringContainsString( '#custom">', $output, 'The redirect returns to the existing id.' );
		$form_id = sprintf( 'gatherpress-rsvp-form-%d-1', $post_id );

		$this->assert_submits_status( $output, $form_id, 'attending', 'Toggle' );
	}

	/**
	 * Logged-out visitors, past or canceled events and other requests get no form.
	 *
	 * An error shows only on its own event.
	 *
	 * @since 0.37.0
	 * @covers ::submit_rsvp_without_javascript
	 *
	 * @return void
	 */
	public function test_submit_rsvp_without_javascript_guards_and_error(): void {
		$instance = Rsvp::get_instance();
		$post_id  = $this->set_up_upcoming_event();
		$block    = array( 'attrs' => array( 'postId' => $post_id ) );
		$markup   = $this->get_rsvp_markup();
		$error_id = (string) $post_id;

		add_filter(
			'gatherpress_pre_get_http_input',
			static function ( $pre_value, $type, $var_name ) use ( &$error_id ) {
				return INPUT_GET === $type && Rsvp::ERROR_QUERY_ARG === $var_name ? $error_id : $pre_value;
			},
			10,
			3
		);

		$this->assertStringContainsString(
			'</form><p class="gatherpress-rsvp__notice" role="alert">'
			. 'Your RSVP could not be saved. Please try again.</p><div data-rsvp-status',
			$instance->submit_rsvp_without_javascript( $markup, $block ),
			'The error shows on its own event, after the form.'
		);

		$error_id = $post_id . '-anonymous';

		$this->assertStringContainsString(
			'allow anonymous RSVPs, so your RSVP was not saved.',
			$instance->submit_rsvp_without_javascript( $markup, $block ),
			'A refused anonymous RSVP says why.'
		);

		$error_id = '999999';

		$this->assertStringNotContainsString(
			'gatherpress-rsvp__notice',
			$instance->submit_rsvp_without_javascript( $markup, $block ),
			'The error does not show on another event.'
		);

		remove_all_filters( 'gatherpress_pre_get_http_input' );

		$this->assertSame( '', $instance->submit_rsvp_without_javascript( '', $block ), 'Empty markup is left alone.' );

		add_filter( 'wp_doing_ajax', '__return_true' );
		$ajax = $instance->submit_rsvp_without_javascript( $markup, $block );
		remove_filter( 'wp_doing_ajax', '__return_true' );

		$this->assertSame( $markup, $ajax, 'An Ajax request is left alone.' );

		wp_set_current_user( 0 );

		$this->assertSame(
			$markup,
			$instance->submit_rsvp_without_javascript( $markup, $block ),
			'A logged-out visitor is left alone.'
		);

		wp_set_current_user( $this->factory()->user->create() );
		( new Event_Status( $post_id ) )->set( 'canceled' );

		$this->assertSame(
			$markup,
			$instance->submit_rsvp_without_javascript( $markup, $block ),
			'A canceled event is left alone.'
		);

		( new Event_Status( $post_id ) )->set( 'scheduled' );
		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( '-1 week' ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( '-1 week +2 hours' ) ),
				'timezone'       => 'UTC',
			)
		);

		$this->assertSame(
			$markup,
			$instance->submit_rsvp_without_javascript( $markup, $block ),
			'A past event is left alone.'
		);
	}

	/**
	 * Calls the helpers directly, so their coverage is traced.
	 *
	 * @since 0.37.0
	 * @covers ::join_rsvp_form
	 * @covers ::submit_rsvp_status
	 * @covers ::get_rsvp_form
	 *
	 * @return void
	 */
	public function test_rsvp_form_helpers(): void {
		$instance = Rsvp::get_instance();
		$toggle   = '<button data-wp-on--click="actions.updateRsvp">';
		$cases    = array(
			array( $toggle, 'no_status', array(), 'value="attending"' ),
			array( $toggle, 'waiting_list', array(), 'value="not_attending"' ),
			array( '<button data-close-modal>', 'attending', array(), 'value="attending"' ),
			array( '<input name="gatherpress_rsvp_guests">', 'attending', array( 'guests' => 1 ), 'value="1"' ),
			array( '<input name="gatherpress_rsvp_anonymous">', 'attending', array( 'anonymous' => 1 ), 'checked' ),
			array( '<input name="other">', 'attending', array(), '<input name="other">' ),
		);

		foreach ( $cases as list( $markup, $status, $user_data, $expected ) ) {
			$tag = new WP_HTML_Tag_Processor( $markup );
			$tag->next_tag();

			Utility::invoke_hidden_method( $instance, 'join_rsvp_form', array( $tag, 'f', $status, $user_data ) );

			$this->assertStringContainsString(
				$expected,
				$tag->get_updated_html(),
				sprintf( 'Failed for %s with %s.', $markup, $status )
			);
		}

		wp_set_current_user( 0 );

		$form = Utility::invoke_hidden_method( $instance, 'get_rsvp_form', array( 'f', 1, 'attending', 'a' ) );

		$this->assertStringNotContainsString( '_wpnonce', $form, 'A magic-link session sends no nonce.' );
		$this->assertStringContainsString(
			'<button type="submit" name="status" value="attending" tabindex="-1">',
			$form,
			'The default button keeps the current status.'
		);
	}

	/**
	 * The block says when an occurrence further ahead than the event takes RSVPs opens, in place of its buttons.
	 *
	 * @since TBD
	 *
	 * @covers ::transform_block_content
	 *
	 * @return void
	 */
	public function test_transform_block_content_occurrence_not_open_yet(): void {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => '2099-01-05',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
					'times'     => array( '19:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);
		Settings::get_instance()->set( 'rsvp_mode', 'enabled' );
		add_filter( 'gatherpress_date_format', static fn(): string => 'F j, Y' );
		update_post_meta( $post_id, Core_Rsvp::OPENS_BEFORE_META, '30*24' );

		$block = array(
			'blockName'   => 'gatherpress/rsvp-v2',
			'attrs'       => array( 'postId' => $post_id ),
			'innerBlocks' => array(),
		);
		$open  = sprintf( '<div class="wp-block-gatherpress-rsvp" data-post-id="%d">', $post_id );

		$message = $open
			. '<p class="gatherpress-rsvp--opens">RSVPs for this occurrence open on December 6, 2098.</p></div>';

		$this->assertSame(
			$message,
			Rsvp::get_instance()->transform_block_content( $open . '<p>Buttons</p></div>', $block )
		);

		// The block's later filters, such as the guests and anonymous fields', keep the message.
		$this->assertStringContainsString(
			'<p class="gatherpress-rsvp--opens">RSVPs for this occurrence open on December 6, 2098.</p>',
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, not a GatherPress one.
			apply_filters( 'render_block_' . Rsvp::BLOCK_NAME, $open . '<p>Buttons</p></div>', $block )
		);
	}

	/**
	 * Before RSVPs open, the block keeps its buttons for someone with a place, and a canceled event says so.
	 *
	 * @since TBD
	 *
	 * @covers ::transform_block_content
	 * @covers ::submit_rsvp_without_javascript
	 *
	 * @return void
	 */
	public function test_block_before_rsvps_open(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$user_id = $this->factory()->user->create();
		$other   = $this->factory()->user->create();
		$html    = sprintf( '<div class="wp-block-gatherpress-rsvp" data-post-id="%d"></div>', $post_id );
		$block   = array(
			'blockName'   => Rsvp::BLOCK_NAME,
			'attrs'       => array( 'postId' => $post_id ),
			'innerBlocks' => array(),
		);
		$render  = static fn(): string => Rsvp::get_instance()->transform_block_content( $html, $block );

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-05 19:00:00',
				'datetime_end'   => '2099-01-05 21:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		( new Core_Rsvp( $post_id ) )->save( $user_id, 'attending' );
		update_post_meta( $post_id, Core_Rsvp::OPENS_BEFORE_META, '30*24' );
		$this->go_to( get_permalink( $post_id ) );

		wp_set_current_user( $user_id );
		$this->assertStringContainsString( 'data-user-details', $render() );
		$this->assertStringContainsString(
			'<div class="gatherpress--is-hidden" data-rsvp-status="not_open_yet" data-cancel-warning="RSVPs open on',
			$render(),
			'For when they give up their place.'
		);
		$this->assertStringContainsString(
			'<form',
			Rsvp::get_instance()->submit_rsvp_without_javascript( $render(), $block )
		);

		wp_set_current_user( $other );
		$this->assertStringContainsString( 'RSVPs open on', $render() );
		$this->assertSame(
			$render(),
			Rsvp::get_instance()->submit_rsvp_without_javascript( $render(), $block ),
			'There is nothing to submit.'
		);

		( new Event_Status( $post_id ) )->set( Event_Status::STATUS_CANCELED );
		$this->assertStringNotContainsString( 'RSVPs open on', $render() );
		$this->assertStringContainsString( 'Canceled', $render() );
	}

	/**
	 * The Not Open Yet status shows its own blocks, with the occurrence of the event the block is set to.
	 *
	 * @since TBD
	 *
	 * @covers ::transform_block_content
	 * @covers ::get_statuses
	 * @covers ::get_window_status
	 * @covers ::render_window_state
	 *
	 * @return void
	 */
	public function test_not_open_yet_status(): void {
		add_filter( 'gatherpress_date_format', static fn(): string => 'F j, Y' );

		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$page_id = $this->factory()->post->create( array( 'post_type' => 'page' ) );
		$user_id = $this->factory()->user->create();
		$html    = '<div class="wp-block-gatherpress-rsvp"></div>';
		$content = '<!-- wp:paragraph --><p>Hold on!</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph --><p>See you [F j, Y g:i a]</p><!-- /wp:paragraph -->'
			. '<!-- wp:html --><button class="gatherpress--is-disabled">Soon</button><!-- /wp:html -->';
		$block   = array(
			'blockName'   => Rsvp::BLOCK_NAME,
			'attrs'       => array(
				'postId'                => $post_id,
				'serializedInnerBlocks' => wp_json_encode(
					array(
						'attending'    => '<p>Going</p>',
						'not_open_yet' => $content,
					)
				),
			),
			'innerBlocks' => array(),
		);
		$render  = static fn( array $parsed ): string => Rsvp::get_instance()
			->transform_block_content( $html, $parsed );

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-05 19:00:00',
				'datetime_end'   => '2099-01-05 21:00:00',
				'timezone'       => 'America/New_York',
			)
		);
		( new Core_Rsvp( $post_id ) )->save( $user_id, 'attending' );
		$this->go_to( get_permalink( $page_id ) );
		the_post();

		$this->assertStringNotContainsString( 'Hold on!', $render( $block ), 'RSVPs are open.' );

		update_post_meta( $post_id, Core_Rsvp::OPENS_BEFORE_META, '30*24' );
		$output = $render( $block );

		$this->assertStringContainsString( 'Hold on!', $output );
		$this->assertStringContainsString( '>See you December 6, 2098</p>', $output, 'The event\'s occurrence.' );
		$this->assertStringContainsString( 'aria-disabled="true"', $output );
		$this->assertStringNotContainsString( 'RSVPs open on', $output, 'The default message is replaced.' );
		$this->assertStringNotContainsString( 'data-rsvp-status', $output );

		// The status selected in the editor keeps its blocks as the block's own.
		$selected = array(
			'attrs'       => array(
				'postId'         => $post_id,
				'selectedStatus' => 'not_open_yet',
			),
			'innerBlocks' => parse_blocks( $content ),
		) + $block;

		$this->assertStringContainsString( 'Hold on!', $render( $selected ) );

		wp_set_current_user( $user_id );
		$output = $render( $block );

		$this->assertStringContainsString(
			'<div class="" data-rsvp-status="attending">',
			$output,
			'Attendees still see their own status.'
		);
		$this->assertSame( 1, substr_count( $output, 'data-rsvp-status="not_open_yet"' ) );
		$this->assertStringContainsString( 'Hold on!', $output, 'It is there for when they cancel.' );
	}

	/**
	 * The saved statuses are read from both places the editor keeps them.
	 *
	 * @since TBD
	 *
	 * @covers ::get_statuses
	 * @covers ::render_window_state
	 *
	 * @return void
	 */
	public function test_get_statuses(): void {
		$instance = Rsvp::get_instance();

		$this->assertSame(
			array( 'no_status' => '' ),
			Utility::invoke_hidden_method( $instance, 'get_statuses', array( array() ) )
		);
		$this->assertSame(
			array(
				'past'         => 'Over',
				'not_open_yet' => '',
			),
			Utility::invoke_hidden_method(
				$instance,
				'get_statuses',
				array(
					array(
						'attrs' => array(
							'selectedStatus'        => 'not_open_yet',
							'serializedInnerBlocks' => '{"past":"Over"}',
						),
					),
				)
			)
		);
		$this->assertSame(
			'<p class="gatherpress-rsvp--opens"></p>',
			Utility::invoke_hidden_method(
				$instance,
				'render_window_state',
				array( null, ( new Core_Rsvp( 0 ) )->window() )
			)
		);
		$this->assertSame(
			'<b>Soon</b>',
			Utility::invoke_hidden_method(
				$instance,
				'render_window_state',
				array( '<b>Soon</b>', ( new Core_Rsvp( 0 ) )->window() )
			)
		);
	}

	/**
	 * After RSVPs close, the block shows its Closed status, and attendees keep theirs with no more guests to add.
	 *
	 * @since TBD
	 *
	 * @covers ::transform_block_content
	 * @covers ::get_window_status
	 * @covers ::handle_rsvp_form_fields
	 *
	 * @return void
	 */
	public function test_closed_status(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$user_id = $this->factory()->user->create();
		$html    = '<div class="wp-block-gatherpress-rsvp"></div>';
		$saved   = array(
			'attending'    => '<p>Going</p>',
			'not_open_yet' => '<p>Soon</p>',
			'closed'       => '<!-- wp:paragraph --><p>Full house since [Y]</p><!-- /wp:paragraph -->',
		);
		$block   = array(
			'blockName'   => Rsvp::BLOCK_NAME,
			'attrs'       => array(
				'postId'                => $post_id,
				'serializedInnerBlocks' => wp_json_encode( $saved ),
			),
			'innerBlocks' => array(),
		);
		$field   = array(
			'attrs' => array(
				'fieldName' => 'gatherpress_rsvp_guests',
				'postId'    => $post_id,
			),
		);

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', time() + 3 * HOUR_IN_SECONDS ),
				'timezone'       => 'UTC',
			)
		);
		update_post_meta( $post_id, 'gatherpress_guest_limit', 5 );
		( new Core_Rsvp( $post_id ) )->save( $user_id, 'attending', 0, 2 );
		update_post_meta( $post_id, Core_Rsvp::CLOSES_BEFORE_META, '2*1' );
		$this->go_to( get_permalink( $post_id ) );
		wp_set_current_user( 0 );

		$output = Rsvp::get_instance()->transform_block_content( $html, $block );

		$this->assertMatchesRegularExpression( '/Full house since \d{4}</', $output );
		$this->assertStringNotContainsString( 'Soon', $output );
		$this->assertStringNotContainsString( 'Going', $output );

		wp_set_current_user( $user_id );
		$output = Rsvp::get_instance()->transform_block_content( $html, $block );

		$this->assertStringContainsString( '<div class="" data-rsvp-status="attending">', $output );
		$this->assertStringContainsString(
			'<div class="gatherpress--is-hidden" data-rsvp-status="closed" data-cancel-warning="RSVPs closed on',
			$output
		);
		$this->assertStringContainsString( 'If you cancel now, you can&#039;t RSVP again."', $output );

		$output = Rsvp::get_instance()->handle_rsvp_form_fields( '<input name="gatherpress_rsvp_guests" />', $field );

		$this->assertStringContainsString( 'max="2"', $output );
		$this->assertStringContainsString( 'data-closed-guest-limit="2"', $output );

		delete_post_meta( $post_id, Core_Rsvp::CLOSES_BEFORE_META );
		$output = Rsvp::get_instance()->handle_rsvp_form_fields( '<input name="gatherpress_rsvp_guests" />', $field );

		$this->assertStringContainsString( 'max="5"', $output );
		$this->assertStringNotContainsString( 'data-closed-guest-limit', $output );
	}
}
