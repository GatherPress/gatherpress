<?php
/**
 * Class handles unit tests for GatherPress\Core\Blocks\Rsvp_Template.
 *
 * @package GatherPress\Core
 * @since 0.33.0
 */

namespace GatherPress\Tests\Core\Blocks;

use GatherPress\Core\Blocks\Rsvp_Template;
use GatherPress\Core\Event;
use GatherPress\Core\Rsvp\Rest_Api;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Response\Status;
use GatherPress\Core\Settings;
use GatherPress\Tests\Base;
use PasswordHash;
use ReflectionClass;
use WP_Block;
use WP_Block_Type_Registry;
use WP_HTML_Tag_Processor;
use WP_REST_Request;

/**
 * Class Test_Rsvp_Template.
 *
 * @coversDefaultClass \GatherPress\Core\Blocks\Rsvp_Template
 */
class Test_Rsvp_Template extends Base {

	/**
	 * Take the tooltip assets out of the queue, so later tests start without them.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		wp_dequeue_style( 'gatherpress-utility-style' );
		wp_dequeue_script( 'gatherpress-tooltip-view' );

		parent::tear_down();
	}

	/**
	 * Tests the setup_hooks method.
	 *
	 * Verifies that the appropriate filters are registered during setup,
	 * ensuring the hooks are properly configured for the RSVP Template block.
	 *
	 * @since 0.33.0
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance          = Rsvp_Template::get_instance();
		$render_block_hook = sprintf( 'render_block_%s', Rsvp_Template::BLOCK_NAME );
		$hooks             = array(
			array(
				'type'     => 'filter',
				'name'     => $render_block_hook,
				'priority' => 10,
				'callback' => array( $instance, 'ensure_block_styles_loaded' ),
			),
			array(
				'type'     => 'filter',
				'name'     => $render_block_hook,
				'priority' => 10,
				'callback' => array( $instance, 'generate_rsvp_template_block' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'render_block_core/comment-author-name',
				'priority' => 10,
				'callback' => array( $instance, 'add_anonymous_tooltip' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * Tests ensure_block_styles_loaded with no data-blocks attribute.
	 *
	 * @covers ::ensure_block_styles_loaded
	 * @return void
	 */
	public function test_ensure_block_styles_loaded_no_data_blocks(): void {
		$instance      = Rsvp_Template::get_instance();
		$block_content = '<div>Test content</div>';
		$result        = $instance->ensure_block_styles_loaded( $block_content );

		$this->assertSame(
			$block_content,
			$result,
			'Failed to assert block content unchanged when no data-blocks attribute.'
		);
	}

	/**
	 * Tests ensure_block_styles_loaded with empty data-blocks.
	 *
	 * @covers ::ensure_block_styles_loaded
	 * @return void
	 */
	public function test_ensure_block_styles_loaded_empty_data_blocks(): void {
		$instance      = Rsvp_Template::get_instance();
		$block_content = '<div data-blocks="">Test content</div>';
		$result        = $instance->ensure_block_styles_loaded( $block_content );

		$this->assertSame(
			$block_content,
			$result,
			'Failed to assert block content unchanged when data-blocks is empty.'
		);
	}

	/**
	 * Tests ensure_block_styles_loaded with valid data-blocks.
	 *
	 * @covers ::ensure_block_styles_loaded
	 * @return void
	 */
	public function test_ensure_block_styles_loaded_with_blocks(): void {
		$instance      = Rsvp_Template::get_instance();
		$blocks_data   = wp_json_encode(
			array(
				array( 'blockName' => 'core/paragraph' ),
			)
		);
		$block_content = sprintf( '<div data-blocks=\'%s\'>Test content</div>', $blocks_data );
		$result        = $instance->ensure_block_styles_loaded( $block_content );

		$this->assertSame(
			$block_content,
			$result,
			'Failed to assert block content returned correctly.'
		);
	}

	/**
	 * Tests generate_rsvp_template_block with non-event post.
	 *
	 * @covers ::generate_rsvp_template_block
	 * @return void
	 */
	public function test_generate_rsvp_template_block_non_event(): void {
		$instance   = Rsvp_Template::get_instance();
		$post_id    = $this->factory->post->create( array( 'post_type' => 'post' ) );
		$wp_block   = $this->rsvp_template_instance( array( 'postId' => $post_id ) );
		$block      = array();
		$input_html = '<div>Original content</div>';
		$result     = $instance->generate_rsvp_template_block( $input_html, $block, $wp_block );

		$this->assertSame(
			$input_html,
			$result,
			'Failed to assert non-event post returns original content.'
		);
	}

	/**
	 * Create a published event with one attending response.
	 *
	 * @since 0.36.0
	 *
	 * @return array{0: int, 1: int} The event ID and the response's comment ID.
	 */
	private function create_event_with_attendee(): array {
		$event_id = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$rsvp     = new Rsvp( $event_id );

		// Through the RSVP API rather than a bare comment, so it counts as a
		// response the way the rendered roster reads them.
		$rsvp->save( $this->factory->user->create(), 'attending' );

		return array(
			$event_id,
			(int) $rsvp->responses()['attending']['records'][0]['commentId'],
		);
	}

	/**
	 * Build the block instance the way rendering does.
	 *
	 * The block name matters. Without it there is no block type, so nothing in
	 * `$available_context` reaches `$context`, and `postId` is never there to
	 * read however it was passed in.
	 *
	 * @since 0.36.0
	 *
	 * @param array<string, mixed> $available_context Context offered by ancestors.
	 *
	 * @return WP_Block The block instance.
	 */
	private function rsvp_template_instance( array $available_context ): WP_Block {
		return new WP_Block(
			array( 'blockName' => 'gatherpress/rsvp-template' ),
			$available_context
		);
	}

	/**
	 * Tests generate_rsvp_template_block reading the post from context.
	 *
	 * The request is a 404, so there is no current post to answer instead: the
	 * responses can only have come from `postId` in context.
	 *
	 * @since 0.36.0
	 * @covers ::generate_rsvp_template_block
	 *
	 * @return void
	 */
	public function test_generate_rsvp_template_block_reads_post_id_from_context(): void {
		$instance = Rsvp_Template::get_instance();

		list( $event_id, $comment_id ) = $this->create_event_with_attendee();

		$this->go_to( home_url( '/?p=' . PHP_INT_MAX ) );

		$result = $instance->generate_rsvp_template_block(
			'',
			array( 'innerBlocks' => array() ),
			$this->rsvp_template_instance( array( 'postId' => $event_id ) )
		);

		$this->assertStringContainsString(
			'data-id="' . Rsvp_Template::get_row_id( (int) $comment_id ) . '"',
			$result,
			'Failed to assert the response is rendered for the post in context.'
		);
	}

	/**
	 * Tests generate_rsvp_template_block falling back to the current post.
	 *
	 * With no ancestor providing `postId`, the block renders for the post
	 * being viewed. The original code reached the same result by accident: a
	 * missing key became post 0, and `get_post( 0 )` resolves to the global
	 * post. This covers the explicit `get_the_ID()` arm that replaced it.
	 *
	 * @since 0.36.0
	 * @covers ::generate_rsvp_template_block
	 *
	 * @return void
	 */
	public function test_generate_rsvp_template_block_falls_back_to_the_current_post(): void {
		$instance = Rsvp_Template::get_instance();

		list( $event_id, $comment_id ) = $this->create_event_with_attendee();

		$this->go_to( get_permalink( $event_id ) );

		$result = $instance->generate_rsvp_template_block(
			'',
			array( 'innerBlocks' => array() ),
			$this->rsvp_template_instance( array() )
		);

		$this->assertStringContainsString(
			'data-id="' . Rsvp_Template::get_row_id( (int) $comment_id ) . '"',
			$result,
			'Failed to assert the response is rendered for the current post when context has no postId.'
		);
	}

	/**
	 * Tests generate_rsvp_template_block with no post to render for.
	 *
	 * An archive, search or 404 template can hold the block with no ancestor
	 * providing `postId` and no current post to fall back to. Reading the
	 * missing context key raised an undefined array key warning.
	 *
	 * The suite runs with E_WARNING excluded from error_reporting, so PHPUnit
	 * never converts that warning into a failure. A handler of its own is
	 * called regardless of error_reporting, which is what makes the warning
	 * observable here.
	 *
	 * @since 0.36.0
	 * @covers ::generate_rsvp_template_block
	 *
	 * @return void
	 */
	public function test_generate_rsvp_template_block_without_post_context(): void {
		$instance   = Rsvp_Template::get_instance();
		$wp_block   = $this->rsvp_template_instance( array() );
		$input_html = '<div>Original content</div>';
		$warnings   = array();

		$this->go_to( home_url( '/?p=' . PHP_INT_MAX ) );

		$this->assertFalse( get_the_ID(), 'Failed to assert the request has no current post.' );

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Capturing the warning is the point of the test.
		set_error_handler(
			static function ( int $errno, string $errstr ) use ( &$warnings ): bool {
				$warnings[] = $errstr;

				return true;
			},
			E_WARNING
		);

		try {
			$result = $instance->generate_rsvp_template_block( $input_html, array(), $wp_block );
		} finally {
			restore_error_handler();
		}

		$this->assertSame(
			array(),
			$warnings,
			'Failed to assert rendering without postId raises no warning.'
		);
		$this->assertSame(
			$input_html,
			$result,
			'Failed to assert the block is left alone when there is no post to render for.'
		);
	}

	/**
	 * Tests generate_rsvp_template_block with unpublished event.
	 *
	 * @covers ::generate_rsvp_template_block
	 * @return void
	 */
	public function test_generate_rsvp_template_block_unpublished(): void {
		$instance   = Rsvp_Template::get_instance();
		$post_id    = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);
		$wp_block   = $this->rsvp_template_instance( array( 'postId' => $post_id ) );
		$block      = array();
		$input_html = '<div>Original content</div>';
		$result     = $instance->generate_rsvp_template_block( $input_html, $block, $wp_block );

		$this->assertSame(
			$input_html,
			$result,
			'Failed to assert unpublished event returns original content.'
		);
	}

	/**
	 * Tests a password-protected event's roster stays behind its password.
	 *
	 * A block on another post can name the event through its postId context,
	 * so the block has to ask for the password the event page would.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::generate_rsvp_template_block
	 * @return void
	 */
	public function test_generate_rsvp_template_block_password_protected_event(): void {
		$instance   = Rsvp_Template::get_instance();
		$post_id    = $this->factory->post->create(
			array(
				'post_type'     => Event::POST_TYPE,
				'post_status'   => 'publish',
				'post_password' => 'secret',
			)
		);
		$wp_block   = $this->rsvp_template_instance( array( 'postId' => $post_id ) );
		$input_html = '<div>Original content</div>';

		( new Rsvp( $post_id ) )->save( $this->factory->user->create(), 'attending', 0, 0 );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'contributor' ) ) );

		$this->assertSame(
			$input_html,
			$instance->generate_rsvp_template_block( $input_html, array(), $wp_block ),
			'Failed to assert a password-protected event keeps its roster from a viewer without the password.'
		);
	}

	/**
	 * Tests a password-protected event's roster renders once the viewer has the password.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::generate_rsvp_template_block
	 * @return void
	 */
	public function test_generate_rsvp_template_block_password_protected_event_with_the_password(): void {
		$instance   = Rsvp_Template::get_instance();
		$post_id    = $this->factory->post->create(
			array(
				'post_type'     => Event::POST_TYPE,
				'post_status'   => 'publish',
				'post_password' => 'secret',
			)
		);
		$wp_block   = $this->rsvp_template_instance( array( 'postId' => $post_id ) );
		$input_html = '<div>Original content</div>';

		$record = ( new Rsvp( $post_id ) )->save( $this->factory->user->create(), 'attending', 0, 0 );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'contributor' ) ) );
		require_once ABSPATH . WPINC . '/class-phpass.php';

		// The cookie WordPress sets once a viewer enters the post password.
		$_COOKIE[ 'wp-postpass_' . COOKIEHASH ] = ( new PasswordHash( 8, true ) )->HashPassword( 'secret' );

		$result = $instance->generate_rsvp_template_block( $input_html, array(), $wp_block );

		unset( $_COOKIE[ 'wp-postpass_' . COOKIEHASH ] );

		$this->assertStringContainsString(
			'data-id="' . Rsvp_Template::get_row_id( (int) $record['comment_id'] ) . '"',
			$result,
			'Failed to assert a password-protected event renders its roster for a viewer with the password.'
		);
	}

	/**
	 * Tests generate_rsvp_template_block with published event.
	 *
	 * @covers ::generate_rsvp_template_block
	 * @return void
	 */
	public function test_generate_rsvp_template_block_published_event(): void {
		$instance = Rsvp_Template::get_instance();
		$post     = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();
		$post_id  = $post->ID;

		$wp_block = new WP_Block(
			array(),
			array( 'postId' => $post_id )
		);
		$block    = array( 'innerBlocks' => array() );
		$result   = $instance->generate_rsvp_template_block( '', $block, $wp_block );

		// With no responses, the result should only contain the hidden template div.
		$this->assertStringContainsString(
			'<div hidden data-wp-interactive="gatherpress"',
			$result,
			'Failed to assert published event with no responses contains hidden template div.'
		);
		$this->assertStringContainsString(
			'data-block-template=',
			$result,
			'Failed to assert published event with no responses contains block template data attribute.'
		);
		$this->assertStringContainsString(
			'data-block-signature=',
			$result,
			'Failed to assert the template is emitted with its signature.'
		);
		// Should not contain any response content (data-id="rsvp-").
		$this->assertStringNotContainsString(
			'data-id="rsvp-',
			$result,
			'Failed to assert published event with no responses has no response content.'
		);
	}

	/**
	 * Tests get_block_content method.
	 *
	 * @covers ::get_block_content
	 * @return void
	 */
	public function test_get_block_content(): void {
		$instance   = Rsvp_Template::get_instance();
		$post_id    = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		wp_set_object_terms( $comment_id, 'attending', Status::TAXONOMY );

		$parsed_block = array(
			'blockName'    => 'core/paragraph',
			'attrs'        => array(),
			'innerBlocks'  => array(),
			'innerHTML'    => '<p>Test</p>',
			'innerContent' => array( '<p>Test</p>' ),
		);

		$result = $instance->get_block_content( $parsed_block, $comment_id );

		$this->assertStringContainsString(
			'data-id="' . Rsvp_Template::get_row_id( (int) $comment_id ) . '"',
			$result,
			'Failed to assert block content includes data-id attribute.'
		);
	}

	/**
	 * Tests get_block_content with limit enabled.
	 *
	 * @covers ::get_block_content
	 * @return void
	 */
	public function test_get_block_content_with_limit(): void {
		$instance   = Rsvp_Template::get_instance();
		$post_id    = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$parsed_block = array(
			'blockName'    => 'core/paragraph',
			'attrs'        => array(),
			'innerBlocks'  => array(),
			'innerHTML'    => '<p>Test</p>',
			'innerContent' => array( '<p>Test</p>' ),
		);

		$args = array(
			'limit_enabled' => true,
			'limit'         => 2,
			'index'         => 3,
		);

		$result = $instance->get_block_content( $parsed_block, $comment_id, $args );

		$this->assertStringContainsString(
			'gatherpress--is-hidden',
			$result,
			'Failed to assert block is hidden when limit exceeded.'
		);
	}

	/**
	 * Tests get_block_content with limit not exceeded.
	 *
	 * @covers ::get_block_content
	 * @return void
	 */
	public function test_get_block_content_within_limit(): void {
		$instance   = Rsvp_Template::get_instance();
		$post_id    = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$parsed_block = array(
			'blockName'    => 'core/paragraph',
			'attrs'        => array(),
			'innerBlocks'  => array(),
			'innerHTML'    => '<p>Test</p>',
			'innerContent' => array( '<p>Test</p>' ),
		);

		$args = array(
			'limit_enabled' => true,
			'limit'         => 5,
			'index'         => 3,
		);

		$result = $instance->get_block_content( $parsed_block, $comment_id, $args );

		$this->assertStringNotContainsString(
			'gatherpress--is-hidden',
			$result,
			'Failed to assert block is not hidden when within limit.'
		);
	}

	/**
	 * Tests get_block_content with anonymous RSVP.
	 *
	 * @covers ::get_block_content
	 * @return void
	 */
	public function test_get_block_content_anonymous(): void {
		// Set user without edit_posts capability.
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );

		$instance   = Rsvp_Template::get_instance();
		$post_id    = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		// Mark as anonymous.
		add_comment_meta( $comment_id, 'gatherpress_rsvp_anonymous', 1 );

		$parsed_block = array(
			'blockName'    => 'core/group',
			'attrs'        => array(),
			'innerBlocks'  => array(
				array(
					'blockName'    => 'core/avatar',
					'attrs'        => array( 'isLink' => 1 ),
					'innerBlocks'  => array(),
					'innerHTML'    => '',
					'innerContent' => array(),
				),
			),
			'innerHTML'    => '',
			'innerContent' => array(),
		);

		$result = $instance->get_block_content( $parsed_block, $comment_id );

		$this->assertStringContainsString(
			'data-id="' . Rsvp_Template::get_row_id( (int) $comment_id ) . '"',
			$result,
			'Failed to assert anonymous RSVP includes data-id.'
		);
	}

	/**
	 * Someone anonymous sees their name on their own row, and that others don't. Nobody else gets either.
	 *
	 * The sender looks first, so their name would show to the others if it were kept.
	 *
	 * @since TBD
	 *
	 * @covers ::get_block_content
	 * @covers ::add_anonymous_tooltip
	 *
	 * @return void
	 */
	public function test_own_anonymous_row(): void {
		$member  = $this->factory->user->create(
			array(
				'role'         => 'subscriber',
				'display_name' => 'Real Name',
			)
		);
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$note    = 'Others see “Anonymous”';
		$rows    = static function () use ( $post_id ): string {
			$records = ( new Rsvp( $post_id ) )->responses()['all']['records'];
			$block   = parse_blocks( '<!-- wp:comment-author-name /-->' )[0];

			return implode(
				'',
				array_map(
					static fn( array $record ): string => Rsvp_Template::get_instance()->get_block_content(
						$block,
						$record['comment_id']
					),
					$records
				)
			) . wp_json_encode( $records );
		};

		update_post_meta( $post_id, 'gatherpress_enable_rsvp', 1 );
		update_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', 1 );

		foreach ( array( 'attending', 'waiting_list' ) as $status ) {
			( new Rsvp( $post_id ) )->save( $member, $status, 1 );

			wp_set_current_user( $member );
			$own = $rows();

			$this->assertStringContainsString( 'Real Name', $own, $status );
			$this->assertStringContainsString( $note, $own, $status );

			foreach ( array( $this->factory->user->create( array( 'role' => 'subscriber' ) ), 0 ) as $viewer ) {
				wp_set_current_user( $viewer );
				$others = $rows();

				$this->assertStringContainsString( '>Anonymous</div>', $others, $status );
				$this->assertStringNotContainsString( 'Real Name', $others, $status );
				$this->assertStringNotContainsString( $note, $others, $status );
			}
		}

		wp_set_current_user( $member );
		( new Rsvp( $post_id ) )->save( $member, 'attending', 0 );
		$this->assertStringNotContainsString( $note, $rows(), 'A public RSVP has no tooltip.' );
	}

	/**
	 * The tooltip goes on the name itself and replaces the link, and no comment means no tooltip.
	 *
	 * @since TBD
	 *
	 * @covers ::add_anonymous_tooltip
	 *
	 * @return void
	 */
	public function test_add_anonymous_tooltip(): void {
		$member     = $this->factory->user->create( array( 'role' => 'subscriber' ) );
		$comment_id = $this->factory->comment->create(
			array(
				'comment_type' => Rsvp::COMMENT_TYPE,
				'user_id'      => $member,
			)
		);
		$add        = static fn( string $html, array $context ): string =>
			Rsvp_Template::get_instance()->add_anonymous_tooltip(
				$html,
				array(),
				new WP_Block( array( 'blockName' => 'core/comment-author-name' ), $context )
			);
		$link       = '<div class="name"><a href="https://example.org/">Sam &amp; Co</a></div>';
		$context    = array( 'commentId' => $comment_id );

		add_comment_meta( $comment_id, Rsvp::ANONYMOUS_META_KEY, 1 );
		$this->assertSame( $link, $add( $link, $context ), 'A visitor gets the name as it is.' );

		wp_set_current_user( $member );
		$this->assertSame( $link, $add( $link, array() ), 'Without a comment, nothing changes.' );
		$this->assertSame( '', $add( '', $context ), 'A name that is not shown stays that way.' );
		$this->assertSame(
			'<div class="name"><span class="gatherpress-tooltip"'
				. ' data-gatherpress-tooltip="Others see “Anonymous”" tabindex="0">Sam &amp; Co</span></div>',
			$add( $link, $context )
		);
	}

	/**
	 * The tooltip's script loads for whoever is logged in, since their RSVP can add one later.
	 *
	 * @since TBD
	 *
	 * @covers ::generate_rsvp_template_block
	 *
	 * @return void
	 */
	public function test_tooltip_assets_load_for_a_logged_in_viewer(): void {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$render  = static function () use ( $post_id ): bool {
			Rsvp_Template::get_instance()->generate_rsvp_template_block(
				'',
				array( 'blockName' => 'gatherpress/rsvp-template' ),
				new WP_Block( array( 'blockName' => 'gatherpress/rsvp-template' ), array( 'postId' => $post_id ) )
			);

			return wp_script_is( 'gatherpress-tooltip-view' );
		};

		update_post_meta( $post_id, 'gatherpress_enable_rsvp', 1 );
		wp_dequeue_script( 'gatherpress-tooltip-view' );

		$this->assertFalse( $render(), 'Not for a visitor.' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertTrue( $render() );

		wp_dequeue_script( 'gatherpress-tooltip-view' );
	}

	/**
	 * Tests get_block_content with anonymous RSVP for admin.
	 *
	 * @covers ::get_block_content
	 * @return void
	 */
	public function test_get_block_content_anonymous_admin(): void {
		// Set user with edit_posts capability.
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$instance   = Rsvp_Template::get_instance();
		$post_id    = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		// Mark as anonymous.
		add_comment_meta( $comment_id, 'gatherpress_rsvp_anonymous', 1 );

		$parsed_block = array(
			'blockName'    => 'core/group',
			'attrs'        => array(),
			'innerBlocks'  => array(
				array(
					'blockName'    => 'core/avatar',
					'attrs'        => array( 'isLink' => 1 ),
					'innerBlocks'  => array(),
					'innerHTML'    => '',
					'innerContent' => array(),
				),
			),
			'innerHTML'    => '',
			'innerContent' => array(),
		);

		$result = $instance->get_block_content( $parsed_block, $comment_id );

		$this->assertStringContainsString(
			'data-id="' . Rsvp_Template::get_row_id( (int) $comment_id ) . '"',
			$result,
			'Failed to assert admin can see anonymous RSVP.'
		);
	}

	/**
	 * Tests ensure_block_styles_loaded with a block that has styles.
	 *
	 * @covers ::ensure_block_styles_loaded
	 * @return void
	 */
	public function test_ensure_block_styles_loaded_with_block_styles(): void {
		$instance = Rsvp_Template::get_instance();

		// Register the style handle first.
		wp_register_style( 'test-block-style', false, array(), '1.0.0' );

		// Register a test block type with a style handle (can be string or array).
		register_block_type(
			'test/block-with-style',
			array(
				'style' => array( 'test-block-style' ),
			)
		);

		// Structure as a single block with innerBlocks (how get_block_names expects it).
		$blocks_data   = wp_json_encode(
			array(
				'blockName'   => 'gatherpress/rsvp-template',
				'innerBlocks' => array(
					array( 'blockName' => 'test/block-with-style' ),
				),
			)
		);
		$block_content = sprintf( '<div data-blocks="%s">Test content</div>', esc_attr( $blocks_data ) );

		// Verify the style was registered but not enqueued initially.
		$this->assertFalse(
			wp_style_is( 'test-block-style', 'enqueued' ),
			'Style should not be enqueued before processing.'
		);

		$result = $instance->ensure_block_styles_loaded( $block_content );

		// Tests: Block registry get and style property check.
		// Verify method executed without error and returned content.
		$this->assertSame(
			$block_content,
			$result,
			'Failed to assert block content returned correctly after processing block with styles.'
		);

		// Verify the style was enqueued by the method.
		$this->assertTrue(
			wp_style_is( 'test-block-style', 'enqueued' ),
			'Style should be enqueued after processing blocks with styles.'
		);

		// Verify block type was registered.
		$block_registry = WP_Block_Type_Registry::get_instance();
		$this->assertTrue(
			$block_registry->is_registered( 'test/block-with-style' ),
			'Failed to assert test block type is registered.'
		);

		// Clean up.
		unregister_block_type( 'test/block-with-style' );
		wp_deregister_style( 'test-block-style' );
	}

	/**
	 * Tests generate_rsvp_template_block with RSVP limit context.
	 *
	 * @covers ::generate_rsvp_template_block
	 * @return void
	 */
	public function test_generate_rsvp_template_block_with_limit_context(): void {
		$instance = Rsvp_Template::get_instance();
		$post     = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();
		$post_id  = $post->ID;

		$wp_block = new WP_Block(
			array(
				'blockName' => 'gatherpress/rsvp-template',
			),
			array(
				'postId' => $post_id,
			)
		);

		$reflection       = new ReflectionClass( $wp_block );
		$context_property = $reflection->getProperty( 'context' );
		$context_property->setAccessible( true );
		$context_property->setValue(
			$wp_block,
			array(
				'postId'                       => $post_id,
				'gatherpress/rsvpLimitEnabled' => true,
				'gatherpress/rsvpLimit'        => 50,
			)
		);

		$block  = array( 'innerBlocks' => array() );
		$result = $instance->generate_rsvp_template_block( '', $block, $wp_block );

		// Tests context values for limit.
		$this->assertStringContainsString(
			'data-wp-interactive="gatherpress"',
			$result,
			'Failed to assert event with limit context generates interactive markup.'
		);
	}

	/**
	 * Tests generate_rsvp_template_block with RSVP responses.
	 *
	 * @covers ::generate_rsvp_template_block
	 * @return void
	 */
	public function test_generate_rsvp_template_block_with_responses(): void {
		$instance = Rsvp_Template::get_instance();
		$post     = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();
		$post_id  = $post->ID;

		// Get event and save an RSVP using the proper API.
		$rsvp    = new Rsvp( $post_id );
		$user_id = $this->factory->user->create();

		// Save RSVP using the Event's RSVP system.
		$rsvp->save( $user_id, 'attending', 0, 0 );

		// Create one more RSVP.
		$user_id_2 = $this->factory->user->create();
		$rsvp->save( $user_id_2, 'attending', 0, 0 );

		$wp_block = new WP_Block(
			array(
				'blockName' => 'gatherpress/rsvp-template',
			),
			array(
				'postId' => $post_id,
			)
		);

		$reflection       = new ReflectionClass( $wp_block );
		$context_property = $reflection->getProperty( 'context' );
		$context_property->setAccessible( true );
		$context_property->setValue(
			$wp_block,
			array(
				'postId'                       => $post_id,
				'gatherpress/rsvpLimitEnabled' => true,
				'gatherpress/rsvpLimit'        => 100,
			)
		);

		$block = array(
			'innerBlocks' => array(
				array(
					'blockName'    => 'core/paragraph',
					'attrs'        => array(),
					'innerBlocks'  => array(),
					'innerHTML'    => '<p>Test Response</p>',
					'innerContent' => array( '<p>Test Response</p>' ),
				),
			),
		);

		$result = $instance->generate_rsvp_template_block( '', $block, $wp_block );

		// Tests: Foreach loop through responses.
		// Verify that output was generated with response wrappers.
		$this->assertStringContainsString(
			'data-id="rsvp-',
			$result,
			'Failed to assert output was generated with responses.'
		);
	}

	/**
	 * Tests that generate_rsvp_template_block returns empty string when per-event RSVP is disabled.
	 *
	 * @covers ::generate_rsvp_template_block
	 *
	 * @return void
	 */
	public function test_generate_rsvp_template_block_rsvp_disabled_per_event(): void {
		$instance = Rsvp_Template::get_instance();
		$post     = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get();
		$post_id  = $post->ID;

		Settings::get_instance()->set( 'rsvp_mode', 'per_event_enabled' );
		update_post_meta( $post_id, 'gatherpress_enable_rsvp', 0 );

		$wp_block = new WP_Block( array(), array( 'postId' => $post_id ) );
		$result   = $instance->generate_rsvp_template_block( '<div>Original content</div>', array(), $wp_block );

		$this->assertSame( '', $result, 'Should return empty string when per-event RSVP is disabled.' );

		delete_post_meta( $post_id, 'gatherpress_enable_rsvp' );
		Settings::get_instance()->set( 'rsvp_mode', 'enabled' );
	}

	/**
	 * Tests an attendee row ID is stable for an RSVP, differs between RSVPs, and is not the comment ID.
	 *
	 * @since 0.37.2
	 * @covers ::get_row_id
	 *
	 * @return void
	 */
	public function test_get_row_id(): void {
		$row_id = Rsvp_Template::get_row_id( 42 );

		$this->assertMatchesRegularExpression( '/^rsvp-[0-9a-f]{12}$/', $row_id );
		$this->assertSame( $row_id, Rsvp_Template::get_row_id( 42 ), 'The same RSVP gets the same ID.' );
		$this->assertNotSame( $row_id, Rsvp_Template::get_row_id( 43 ), 'Another RSVP gets another ID.' );
		$this->assertNotSame( 'rsvp-42', $row_id, 'The ID is not the comment ID.' );
	}

	/**
	 * Rendering with an attending response resolves each record's real
	 * comment ID into the output — the regression tooth for the record
	 * key contract (a broken commentId key renders the row ID of zero).
	 *
	 * @covers ::generate_rsvp_template_block
	 * @covers ::get_block_content
	 *
	 * @return void
	 */
	public function test_generate_rsvp_template_block_renders_real_comment_ids(): void {
		$instance = Rsvp_Template::get_instance();
		$post     = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get();
		$post_id  = $post->ID;

		$user_id = $this->factory->user->create();
		$rsvp    = new Rsvp( $post_id );
		$rsvp->save( $user_id, 'attending' );

		$comment_id = (int) $rsvp->find( $user_id )->comment->comment_ID;

		$wp_block = new WP_Block(
			array( 'blockName' => 'gatherpress/rsvp-template' ),
			array( 'postId' => $post_id )
		);

		$reflection       = new ReflectionClass( $wp_block );
		$context_property = $reflection->getProperty( 'context' );
		$context_property->setAccessible( true );
		$context_property->setValue( $wp_block, array( 'postId' => $post_id ) );

		$block = array(
			'innerBlocks' => array(
				array(
					'blockName'    => 'core/paragraph',
					'attrs'        => array(),
					'innerBlocks'  => array(),
					'innerHTML'    => '<p>Test Response</p>',
					'innerContent' => array( '<p>Test Response</p>' ),
				),
			),
		);

		$result = $instance->generate_rsvp_template_block( '', $block, $wp_block );

		$this->assertStringContainsString(
			'data-id="' . Rsvp_Template::get_row_id( $comment_id ) . '"',
			$result,
			'The rendered record carries the actual comment ID, not a fallback zero.'
		);
		$this->assertStringNotContainsString(
			'data-id="' . Rsvp_Template::get_row_id( 0 ) . '"',
			$result,
			'No record degrades to the zero ID a missing commentId key produces.'
		);
	}

	/**
	 * Tests generate_rsvp_template_block with block data JSON cannot represent.
	 *
	 * @since 0.36.0
	 * @covers ::generate_rsvp_template_block
	 * @return void
	 */
	public function test_generate_rsvp_template_block_unencodable_block(): void {
		$instance = Rsvp_Template::get_instance();
		$post     = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();

		$wp_block = new WP_Block(
			array(),
			array( 'postId' => $post->ID )
		);

		// INF has no JSON representation, so encoding the block comes back false.
		$block  = array(
			'innerBlocks' => array(),
			'attrs'       => array( 'gatherpressUnencodable' => INF ),
		);
		$result = $instance->generate_rsvp_template_block( '', $block, $wp_block );

		$this->assertSame(
			'',
			$result,
			'Failed to assert an unencodable block renders the responses alone.'
		);
		$this->assertStringNotContainsString(
			'data-block-template=',
			$result,
			'Failed to assert an unencodable block is not handed to the front end.'
		);
	}

	/**
	 * A template verifies against its own signature and nothing else.
	 *
	 * @covers ::sign_template
	 * @covers ::verify_template
	 *
	 * @return void
	 */
	public function test_sign_and_verify_template(): void {
		$template  = '{"blockName":"gatherpress/rsvp-template","attrs":{},"innerBlocks":[]}';
		$signature = Rsvp_Template::sign_template( $template, 12 );

		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $signature );
		$this->assertTrue( Rsvp_Template::verify_template( $template, 12, $signature ) );
		$this->assertFalse(
			Rsvp_Template::verify_template( $template . ' ', 12, $signature ),
			'Failed to assert a changed template does not verify.'
		);
		$this->assertFalse(
			Rsvp_Template::verify_template( $template, 12, strrev( $signature ) ),
			'Failed to assert a changed signature does not verify.'
		);
		$this->assertFalse( Rsvp_Template::verify_template( $template, 12, '' ) );
		$this->assertFalse(
			Rsvp_Template::verify_template( $template, 13, $signature ),
			'Failed to assert a signature does not verify for another event.'
		);
		$this->assertNotSame(
			hash_hmac( 'sha256', $template, wp_salt( 'nonce' ) ),
			$signature,
			'Failed to assert the signature covers more than the template.'
		);
	}

	/**
	 * A signature is tied to the site it was emitted on.
	 *
	 * @covers ::sign_template
	 *
	 * @return void
	 */
	public function test_sign_template_differs_per_site(): void {
		global $blog_id;

		$template = '{"blockName":"gatherpress/rsvp-template","attrs":{},"innerBlocks":[]}';
		$original = $blog_id;
		$here     = Rsvp_Template::sign_template( $template, 12 );

		$blog_id = $original + 1; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$there   = Rsvp_Template::sign_template( $template, 12 );
		$blog_id = $original; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->assertNotSame( $here, $there, 'Failed to assert a signature differs between sites.' );
	}

	/**
	 * A signature emitted on one site does not verify on another.
	 *
	 * @group multisite
	 *
	 * @covers ::sign_template
	 * @covers ::verify_template
	 *
	 * @return void
	 */
	public function test_signature_does_not_carry_across_sites(): void {
		$template  = '{"blockName":"gatherpress/rsvp-template","attrs":{},"innerBlocks":[]}';
		$signature = Rsvp_Template::sign_template( $template, 12 );
		$blog_id   = $this->factory()->blog->create();

		switch_to_blog( $blog_id );

		$verified_elsewhere = Rsvp_Template::verify_template( $template, 12, $signature );

		restore_current_blog();

		$this->assertTrue(
			Rsvp_Template::verify_template( $template, 12, $signature ),
			'Failed to assert the signature verifies on the site that emitted it.'
		);
		$this->assertFalse(
			$verified_elsewhere,
			'Failed to assert the signature does not verify on another site of the network.'
		);
	}

	/**
	 * The pair the block emits is what the endpoint accepts.
	 *
	 * Reads both attributes back out of the rendered markup rather than
	 * signing a hand-built string, so the two ends are held to each other.
	 *
	 * @covers ::generate_rsvp_template_block
	 * @covers ::sign_template
	 * @covers ::verify_template
	 *
	 * @return void
	 */
	public function test_emitted_pair_is_accepted_by_the_endpoint(): void {
		$post_id = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;
		$result  = Rsvp_Template::get_instance()->generate_rsvp_template_block(
			'',
			array( 'innerBlocks' => array() ),
			new WP_Block( array( 'blockName' => Rsvp_Template::BLOCK_NAME ), array( 'postId' => $post_id ) )
		);

		$tags = new WP_HTML_Tag_Processor( $result );
		$this->assertTrue( $tags->next_tag( array( 'tag_name' => 'div' ) ) );

		$template  = (string) $tags->get_attribute( 'data-block-template' );
		$signature = (string) $tags->get_attribute( 'data-block-signature' );

		$this->assertNotSame( '', $template );
		$this->assertTrue( Rsvp_Template::verify_template( $template, $post_id, $signature ) );

		$request = new WP_REST_Request( 'POST' );
		$request->set_param( 'post_id', $post_id );
		$request->set_param( 'status', 'attending' );
		$request->set_param( 'block_data', $template );
		$request->set_param( 'block_signature', $signature );

		$this->assertSame(
			200,
			Rest_Api::get_instance()->rsvp_status_html( $request )->get_status(),
			'Failed to assert the emitted template and signature are accepted as sent.'
		);
	}

	/**
	 * The number of queries stays the same with more attendees, for a list from the RSVP cache.
	 *
	 * On the event page, and when the front end asks for the list again. An anonymous
	 * attendee stays anonymous.
	 *
	 * @since TBD
	 *
	 * @covers ::generate_rsvp_template_block
	 * @covers \GatherPress\Core\Rsvp\Rest_Api::rsvp_status_html
	 *
	 * @return void
	 */
	public function test_attendees_load_together(): void {
		global $wpdb;

		$template = array(
			'blockName'    => Rsvp_Template::BLOCK_NAME,
			'attrs'        => array(),
			'innerHTML'    => '',
			'innerContent' => array( null ),
			'innerBlocks'  => array(
				array(
					'blockName'    => 'core/comment-author-name',
					'attrs'        => array(),
					'innerBlocks'  => array(),
					'innerHTML'    => '',
					'innerContent' => array(),
				),
			),
		);
		$queries  = array(
			'page' => array(),
			'rest' => array(),
		);

		foreach ( array( 2, 5 ) as $total ) {
			$post_id = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;
			$rsvp    = new Rsvp( $post_id );
			$names   = array();

			update_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', 1 );

			foreach ( $this->factory->user->create_many( $total ) as $index => $user_id ) {
				$rsvp->save( $user_id, 'attending', 0 === $index ? 1 : 0 );
				$names[] = get_userdata( $user_id )->display_name;
			}

			$block   = new WP_Block( array( 'blockName' => Rsvp_Template::BLOCK_NAME ), array( 'postId' => $post_id ) );
			$request = new WP_REST_Request( 'POST' );
			$json    = (string) wp_json_encode( $template );

			$request->set_param( 'post_id', $post_id );
			$request->set_param( 'status', 'attending' );
			$request->set_param( 'block_data', $json );
			$request->set_param( 'block_signature', Rsvp_Template::sign_template( $json, $post_id ) );

			$renders = array(
				'page' => static fn(): string => Rsvp_Template::get_instance()->generate_rsvp_template_block(
					'',
					$template,
					$block
				),
				'rest' => static fn(): string => Rest_Api::get_instance()->rsvp_status_html(
					$request
				)->get_data()['content'],
			);

			// Puts the list in the RSVP cache.
			( new Rsvp( $post_id ) )->responses();

			foreach ( $renders as $where => $render ) {
				wp_cache_flush();
				// Read once for each request, whatever the number of attendees.
				wp_load_alloptions();
				get_post( $post_id );

				$before              = $wpdb->num_queries;
				$html                = $render();
				$queries[ $where ][] = $wpdb->num_queries - $before;

				$this->assertSame( 1, substr_count( $html, 'Anonymous' ) );
				$this->assertStringNotContainsString( $names[0], $html );

				foreach ( array_slice( $names, 1 ) as $name ) {
					$this->assertStringContainsString( $name, $html );
				}
			}
		}

		$this->assertSame( $queries['page'][0], $queries['page'][1] );
		$this->assertSame( $queries['rest'][0], $queries['rest'][1] );
	}
}
