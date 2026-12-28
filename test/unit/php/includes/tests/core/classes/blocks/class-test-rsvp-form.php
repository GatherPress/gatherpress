<?php
/**
 * Class handles unit tests for GatherPress\Core\Blocks\Rsvp_Form.
 *
 * @package GatherPress\Core
 * @since 0.33.0
 */

namespace GatherPress\Tests\Core\Blocks;

use GatherPress\Core\Assets;
use GatherPress\Core\Blocks\Rsvp_Form;
use GatherPress\Core\Blocks\Rsvp_Form\Visibility;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Rsvp\Rest_Api;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Form;
use GatherPress\Core\Settings;
use GatherPress\Tests\Base;
use PasswordHash;
use PMC\Unit_Test\Utility;
use WP_HTML_Tag_Processor;
use WP_Post;

/**
 * Class Test_Rsvp_Form.
 *
 * @coversDefaultClass \GatherPress\Core\Blocks\Rsvp_Form
 */
class Test_Rsvp_Form extends Base {

	/**
	 * Enable open RSVP for all tests in this class since most exercise the form rendering path.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		Settings::get_instance()->set( 'enable_open_rsvp', true );
	}

	/**
	 * Restore open RSVP to its default disabled state after each test.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		Settings::get_instance()->set( 'enable_open_rsvp', true );
		$this->reset_returned_state();
		Utility::set_and_get_hidden_property( Rsvp_Form::get_instance(), 'form_ids', array() );
		parent::tearDown();
	}

	/**
	 * Tests the setup_hooks method.
	 *
	 * Verifies that the appropriate filters are registered during setup,
	 * ensuring the hooks are properly configured for the RSVP Form block.
	 *
	 * @since 0.33.0
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance          = Rsvp_Form::get_instance();
		$render_block_hook = sprintf( 'render_block_%s', Rsvp_Form::BLOCK_NAME );
		$general_block     = \GatherPress\Core\Blocks\General_Block::get_instance();
		$hooks             = array(
			array(
				'type'     => 'filter',
				'name'     => 'render_block_data',
				'priority' => 10,
				'callback' => array( $instance, 'begin_returned_form' ),
			),
			array(
				'type'     => 'filter',
				'name'     => $render_block_hook,
				'priority' => 9,
				'callback' => array( $instance, 'transform_block_content' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'render_block',
				'priority' => 10,
				'callback' => array( $instance, 'apply_visibility_attribute' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'save_post',
				'priority' => 10,
				'callback' => array( $instance, 'save_form_schema' ),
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
			array(
				'type'     => 'filter',
				'name'     => $render_block_hook,
				'priority' => 10,
				'callback' => array( $instance, 'process_form_field_attributes' ),
			),
			array(
				'type'     => 'filter',
				'name'     => Assets::CONFIG_FILTER,
				'priority' => 10,
				'callback' => array( $instance, 'add_script_config' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * JavaScript gets the rules for an event that takes no RSVPs, so they aren't stated twice.
	 *
	 * @since TBD
	 *
	 * @covers ::add_script_config
	 *
	 * @return void
	 */
	public function test_add_script_config(): void {
		$this->assertSame(
			array(
				'other'       => 1,
				'noRsvpRules' => Visibility::NO_RSVP_RULES,
			),
			Rsvp_Form::get_instance()->add_script_config( array( 'other' => 1 ) )
		);
	}

	/**
	 * Tests the generate_form_id method.
	 *
	 * Verifies that the id comes from the event and the form's schema id, and
	 * that a form repeated on the page gets its own.
	 *
	 * @since 0.33.0
	 * @covers ::generate_form_id
	 *
	 * @return void
	 */
	public function test_generate_form_id(): void {
		$instance = Rsvp_Form::get_instance();

		Utility::set_and_get_hidden_property( $instance, 'form_ids', array() );

		$this->assertSame(
			'gatherpress_rsvp_974_form_2',
			Utility::invoke_hidden_method( $instance, 'generate_form_id', array( 974, 'form_2' ) )
		);
		$this->assertSame(
			'gatherpress_rsvp_974_form_2-2',
			Utility::invoke_hidden_method( $instance, 'generate_form_id', array( 974, 'form_2' ) ),
			'A second copy of the form on the page should get its own id.'
		);
		$this->assertSame(
			'gatherpress_rsvp_974_form_2-3',
			Utility::invoke_hidden_method( $instance, 'generate_form_id', array( 974, 'form_2' ) )
		);
		$this->assertSame(
			'gatherpress_rsvp_974_4_form_1',
			Utility::invoke_hidden_method( $instance, 'generate_form_id', array( 974, '4_form_1' ) ),
			'Another form on the event keeps its own base id.'
		);
	}

	/**
	 * Tests the success redirect's anchor finds the form on the page it returns to.
	 *
	 * Without JavaScript the form posts to wp-comments-post.php and comes back
	 * with `#<form id>`, so the id has to survive into the next render.
	 *
	 * @since 0.37.0
	 * @covers ::transform_block_content
	 * @covers ::generate_form_id
	 *
	 * @return void
	 */
	public function test_success_redirect_anchor_matches_the_next_render(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$comment  = $this->factory()->comment->create_and_get(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);
		$content  = '<div class="wp-block-gatherpress-rsvp-form">RSVP Form Content</div>';
		$block    = array(
			'blockName' => 'gatherpress/rsvp-form',
			'attrs'     => array( 'postId' => $post_id ),
		);
		$matches  = array();

		preg_match(
			'/name="gatherpress_rsvp_form_id" value="([^"]+)"/',
			$instance->transform_block_content( $content, $block ),
			$matches
		);

		$posted_form_id = $matches[1];

		add_filter(
			'gatherpress_pre_get_http_input',
			static function ( $pre_value, $type, $var_name ) use ( $posted_form_id ) {
				return INPUT_POST === $type && 'gatherpress_rsvp_form_id' === $var_name ? $posted_form_id : $pre_value;
			},
			10,
			3
		);
		add_filter(
			'gatherpress_pre_get_wp_referer',
			static function () use ( $post_id ) {
				return get_permalink( $post_id );
			}
		);

		$location = Form::get_instance()->handle_rsvp_comment_redirect( 'https://example.com/original', $comment );

		// The page after the redirect is a new request.
		Utility::set_and_get_hidden_property( $instance, 'form_ids', array() );

		$this->assertStringEndsWith( '#' . $posted_form_id, $location );
		$this->assertStringContainsString(
			'id="' . $posted_form_id . '"',
			$instance->transform_block_content( $content, $block ),
			'The form on the page the redirect returns to should carry the anchor\'s id.'
		);
	}

	/**
	 * Tests the transform_block_content method.
	 *
	 * Verifies that the block content is correctly transformed from a div
	 * to a form with proper attributes and hidden inputs including form ID.
	 *
	 * @since 0.33.0
	 * @covers ::transform_block_content
	 * @covers ::generate_form_id
	 *
	 * @return void
	 */
	public function test_transform_block_content(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$block_content = '<div class="wp-block-gatherpress-rsvp-form">RSVP Form Content</div>';
		$block         = array(
			'blockName' => 'gatherpress/rsvp-form',
			'attrs'     => array(
				'postId' => $post_id,
			),
		);

		$transformed_content = $instance->transform_block_content( $block_content, $block );

		$this->assertStringStartsWith( '<form', $transformed_content );
		$this->assertStringEndsWith( '</form>', $transformed_content );
		$this->assertStringContainsString(
			'action="' . site_url( 'wp-comments-post.php' ) . '"',
			$transformed_content
		);
		$this->assertStringContainsString( 'method="post"', $transformed_content );
		$this->assertStringContainsString( 'name="comment_post_ID" value="' . $post_id . '"', $transformed_content );
		$this->assertStringContainsString( 'name="gatherpress_rsvp" value="1"', $transformed_content );
		$this->assertStringContainsString( 'name="gatherpress_rsvp_form_id"', $transformed_content );
		$this->assertStringContainsString( 'value="gatherpress_rsvp_', $transformed_content );
	}

	/**
	 * Tests transform_block_content gives the form an accessible name.
	 *
	 * The theme's comment form asks for the same Name and Email, so the RSVP
	 * form needs a name a screen reader can tell apart. A name the author set
	 * is kept.
	 *
	 * @since 0.37.0
	 * @covers ::transform_block_content
	 *
	 * @return void
	 */
	public function test_transform_block_content_names_the_form(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$block    = array(
			'blockName' => 'gatherpress/rsvp-form',
			'attrs'     => array( 'postId' => $post_id ),
		);
		$name     = static function ( string $html, string $attribute ) {
			$tag = new WP_HTML_Tag_Processor( $html );

			$tag->next_tag( array( 'tag_name' => 'form' ) );

			return $tag->get_attribute( $attribute );
		};

		$default = $instance->transform_block_content(
			'<div class="wp-block-gatherpress-rsvp-form">Fields</div>',
			$block
		);

		$this->assertSame( 'RSVP', $name( $default, 'aria-label' ), 'Failed to assert the form is named RSVP.' );

		$labeled = $instance->transform_block_content(
			'<div class="wp-block-gatherpress-rsvp-form" aria-label="Sign up">Fields</div>',
			$block
		);

		$this->assertSame( 'Sign up', $name( $labeled, 'aria-label' ), 'Failed to assert an author name is kept.' );

		$labelledby = $instance->transform_block_content(
			'<div class="wp-block-gatherpress-rsvp-form" aria-labelledby="rsvp-heading">Fields</div>',
			$block
		);

		$this->assertNull( $name( $labelledby, 'aria-label' ), 'Failed to assert aria-labelledby is not overridden.' );
		$this->assertSame(
			'rsvp-heading',
			$name( $labelledby, 'aria-labelledby' ),
			'Failed to assert aria-labelledby is kept.'
		);
	}

	/**
	 * Tests transform_block_content names the form's page for wp_get_referer().
	 *
	 * @since 0.37.0
	 * @covers ::transform_block_content
	 *
	 * @return void
	 */
	public function test_transform_block_content_adds_the_referer_field(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$request_uri = $_SERVER['REQUEST_URI'] ?? null;

		$_SERVER['REQUEST_URI'] = '/event/price-$1/';

		$transformed_content = Rsvp_Form::get_instance()->transform_block_content(
			'<div class="wp-block-gatherpress-rsvp-form">RSVP Form Content</div>',
			array(
				'blockName' => 'gatherpress/rsvp-form',
				'attrs'     => array( 'postId' => $post_id ),
			)
		);

		$_SERVER['REQUEST_URI'] = $request_uri;

		$this->assertStringContainsString(
			'<input type="hidden" name="_wp_http_referer" value="/event/price-$1/" /></form>',
			$transformed_content,
			'The page URL should go in as it is, not as a pattern backreference.'
		);
	}

	/**
	 * Tests transform_block_content signs the form for the event it is shown for.
	 *
	 * A form placed on another page names its event with the `postId`
	 * attribute, and carries that event's signature.
	 *
	 * @since 0.37.3
	 * @covers ::transform_block_content
	 *
	 * @return void
	 */
	public function test_transform_block_content_adds_the_signature(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$html    = Rsvp_Form::get_instance()->transform_block_content(
			'<div class="wp-block-gatherpress-rsvp-form">RSVP Form Content</div>',
			array(
				'blockName' => 'gatherpress/rsvp-form',
				'attrs'     => array( 'postId' => $post_id ),
			)
		);

		$this->assertStringContainsString(
			sprintf(
				'<input type="hidden" name="%s" value="%s">',
				Rsvp_Form::SIGNATURE_FIELD,
				Rsvp_Form::sign_form( $post_id )
			),
			$html,
			'Failed to assert the form carries its event\'s signature.'
		);
	}

	/**
	 * A form's signature belongs to one event.
	 *
	 * @since 0.37.3
	 * @covers ::sign_form
	 *
	 * @return void
	 */
	public function test_sign_form(): void {
		$signature = Rsvp_Form::sign_form( 12 );

		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $signature );
		$this->assertSame( $signature, Rsvp_Form::sign_form( 12 ), 'Failed to assert the signature is stable.' );
		$this->assertNotSame( $signature, Rsvp_Form::sign_form( 13 ), 'Failed to assert each event has its own.' );
	}

	/**
	 * Only the event's own signature lets a submission go on, unless the filter says so.
	 *
	 * @since 0.37.3
	 * @covers ::accepts_submission
	 *
	 * @return void
	 */
	public function test_accepts_submission(): void {
		$this->assertTrue( Rsvp_Form::accepts_submission( 12, Rsvp_Form::sign_form( 12 ) ), 'Own signature.' );
		$this->assertFalse( Rsvp_Form::accepts_submission( 12, Rsvp_Form::sign_form( 13 ) ), 'Another event\'s.' );
		$this->assertFalse( Rsvp_Form::accepts_submission( 12, '' ), 'No signature.' );
		$this->assertFalse( Rsvp_Form::accepts_submission( 12, 'not-a-signature' ), 'A bad signature.' );

		$seen   = array();
		$filter = static function ( bool $signed, int $post_id ) use ( &$seen ): bool {
			$seen[] = array( $signed, $post_id );

			return true;
		};

		add_filter( 'gatherpress_rsvp_form_accepts_submission', $filter, 10, 2 );

		$filtered = Rsvp_Form::accepts_submission( 12, '' );

		remove_filter( 'gatherpress_rsvp_form_accepts_submission', $filter );

		$this->assertTrue( $filtered, 'Failed to assert the filter can take a submission with no form.' );
		$this->assertSame(
			array( array( false, 12 ) ),
			$seen,
			'Failed to assert the filter gets the result and the event ID.'
		);
	}

	/**
	 * Tests that transform_block_content preserves original div attributes.
	 *
	 * Verifies that when transforming the div to a form, existing attributes
	 * like classes and IDs are preserved.
	 *
	 * @since 0.33.0
	 * @covers ::transform_block_content
	 *
	 * @return void
	 */
	public function test_transform_block_content_preserves_attributes(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$block_content = '<div class="wp-block-gatherpress-rsvp-form custom-class">RSVP Form Content</div>';
		$block         = array(
			'blockName' => 'gatherpress/rsvp-form',
			'attrs'     => array(
				'postId' => $post_id,
			),
		);

		$transformed_content = $instance->transform_block_content( $block_content, $block );

		$this->assertStringContainsString( '<form', $transformed_content );
		$this->assertStringContainsString( 'method="post"', $transformed_content );
		$this->assertStringContainsString( 'action="', $transformed_content );
		$this->assertStringContainsString(
			'class="wp-block-gatherpress-rsvp-form custom-class"',
			$transformed_content
		);
		$this->assertStringContainsString( 'id="gatherpress_rsvp_', $transformed_content );
	}

	/**
	 * Tests that transform_block_content adds interactivity attributes.
	 *
	 * Verifies that the WordPress Interactivity API attributes are properly
	 * added to enable Ajax form handling.
	 *
	 * @since 0.33.0
	 * @covers ::transform_block_content
	 *
	 * @return void
	 */
	public function test_transform_block_content_adds_interactivity_attributes(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$block_content = '<div class="wp-block-gatherpress-rsvp-form">RSVP Form Content</div>';
		$block         = array(
			'blockName' => 'gatherpress/rsvp-form',
			'attrs'     => array(
				'postId' => $post_id,
			),
		);

		$transformed_content = $instance->transform_block_content( $block_content, $block );

		$this->assertStringContainsString( 'data-wp-interactive="gatherpress"', $transformed_content );
		$this->assertStringContainsString( 'data-wp-init="callbacks.initRsvpForm"', $transformed_content );
		$this->assertStringContainsString( 'data-wp-on--submit="actions.handleRsvpFormSubmit"', $transformed_content );
		$this->assertStringContainsString( 'data-wp-context=', $transformed_content );
		$this->assertStringContainsString( (string) $post_id, $transformed_content );
	}

	/**
	 * Tests that transform_block_content renders the fallback error message.
	 *
	 * The form's error reporting runs in an Interactivity module, which cannot
	 * import @wordpress/i18n, so the generic failure message has to reach the
	 * browser as a translated attribute on the form.
	 *
	 * @since 0.36.0
	 * @covers ::transform_block_content
	 *
	 * @return void
	 */
	public function test_transform_block_content_adds_error_message_attribute(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$block_content = '<div class="wp-block-gatherpress-rsvp-form">RSVP Form Content</div>';
		$block         = array(
			'blockName' => 'gatherpress/rsvp-form',
			'attrs'     => array(
				'postId' => $post_id,
			),
		);

		$transformed_content = $instance->transform_block_content( $block_content, $block );

		$this->assertStringContainsString(
			'data-gatherpress-error-message="Sorry, there was an issue processing your RSVP. Please try again."',
			$transformed_content,
			'Failed to assert the form carries the fallback error message.'
		);
	}

	/**
	 * Tests that transform_block_content hides success message blocks by default.
	 *
	 * Verifies that elements with gatherpress--rsvp-form-message class
	 * are hidden by adding display:none style when no success parameter is present.
	 *
	 * @since 0.33.0
	 * @covers ::transform_block_content
	 * @covers ::handle_form_visibility
	 *
	 * @return void
	 */
	public function test_transform_block_content_hides_success_messages(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$block_content = '<div class="wp-block-gatherpress-rsvp-form">
			<div class="wp-block-group" data-gatherpress-rsvp-form-visibility='
			. '"{&quot;onSuccess&quot;:&quot;show&quot;}">Success message</div>
			<div class="wp-block-gatherpress-form-field" data-gatherpress-rsvp-form-visibility='
			. '"{&quot;onSuccess&quot;:&quot;hide&quot;}">Form field</div>
		</div>';
		$block         = array(
			'blockName' => 'gatherpress/rsvp-form',
			'attrs'     => array(
				'postId' => $post_id,
			),
		);

		$transformed_content = $instance->transform_block_content( $block_content, $block );

		$this->assertStringContainsString( '&quot;onSuccess&quot;:&quot;show&quot;', $transformed_content );
		$this->assertStringContainsString( 'display: none;', $transformed_content );
		$this->assertStringContainsString( 'aria-hidden="true"', $transformed_content );
	}

	/**
	 * Tests that transform_block_content includes schema form ID.
	 *
	 * Verifies that the form schema ID is included as a hidden input
	 * for schema validation during form submission.
	 *
	 * @since 0.33.0
	 * @covers ::transform_block_content
	 * @covers ::get_form_schema_id
	 *
	 * @return void
	 */
	public function test_transform_block_content_includes_schema_form_id(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$block_content = '<div class="wp-block-gatherpress-rsvp-form">RSVP Form Content</div>';
		$block         = array(
			'blockName' => 'gatherpress/rsvp-form',
			'attrs'     => array(
				'postId' => $post_id,
			),
		);

		$transformed_content = $instance->transform_block_content( $block_content, $block );

		$this->assertStringContainsString( 'name="gatherpress_rsvp_form_schema_id"', $transformed_content );
		$this->assertStringContainsString( 'value="form_0"', $transformed_content );
	}

	/**
	 * Tests a form with no content to find it in gets the first schema ID.
	 *
	 * @since TBD
	 * @covers ::get_form_schema_id
	 * @covers \GatherPress\Core\Blocks\Rsvp_Form\Schema_Source::content
	 *
	 * @return void
	 */
	public function test_get_form_schema_id_without_content(): void {
		$instance = Rsvp_Form::get_instance();
		$block    = array( 'blockName' => Rsvp_Form::BLOCK_NAME );
		$empty    = $this->factory()->post->create(
			array(
				'post_type'    => Event::POST_TYPE,
				'post_content' => '',
			)
		);
		$deleted  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		wp_delete_post( $deleted, true );

		$this->assertSame(
			'form_0',
			Utility::invoke_hidden_method( $instance, 'get_form_schema_id', array( $empty, $block ) ),
			'Failed to assert an event without content gets the first schema ID.'
		);
		$this->assertSame(
			'form_0',
			Utility::invoke_hidden_method( $instance, 'get_form_schema_id', array( $deleted, $block ) ),
			'Failed to assert a post that does not exist gets the first schema ID.'
		);
	}

	/**
	 * Data provider for test_rendered_schema_id_matches_saved_schema.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function data_rendered_schema_id_matches_saved_schema(): array {
		$form = '<!-- wp:gatherpress/rsvp-form -->
<div class="wp-block-gatherpress-rsvp-form">
<!-- wp:gatherpress/form-field {"fieldName":"dietary","fieldType":"text"} -->
<div class="wp-block-gatherpress-form-field"></div>
<!-- /wp:gatherpress/form-field -->
</div>
<!-- /wp:gatherpress/rsvp-form -->';

		return array(
			'after a block with inner blocks' => array(
				'<!-- wp:group -->
<div class="wp-block-group"><!-- wp:paragraph -->
<p>Before the form.</p>
<!-- /wp:paragraph --></div>
<!-- /wp:group -->

' . $form,
			),
			'nested in a group'               => array(
				'<!-- wp:paragraph -->
<p>Before the form.</p>
<!-- /wp:paragraph -->

<!-- wp:group -->
<div class="wp-block-group">' . $form . '</div>
<!-- /wp:group -->',
			),
		);
	}

	/**
	 * Tests the rendered schema id names a schema that save_form_schema stored.
	 *
	 * The render side and the save side must agree on the id, or
	 * validate_custom_fields() rejects every submission of the form.
	 *
	 * @since 0.36.0
	 * @covers ::transform_block_content
	 * @covers ::get_form_schema_id
	 * @covers ::find_form_schema_id_in_blocks
	 * @dataProvider data_rendered_schema_id_matches_saved_schema
	 *
	 * @param string $post_content Event content that holds one RSVP form.
	 *
	 * @return void
	 */
	public function test_rendered_schema_id_matches_saved_schema( string $post_content ): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type'    => Event::POST_TYPE,
				'post_content' => $post_content,
			)
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		$instance->save_form_schema( $post_id );

		$find_form = static function ( array $blocks ) use ( &$find_form ): ?array {
			foreach ( $blocks as $block ) {
				if ( 'gatherpress/rsvp-form' === $block['blockName'] ) {
					return $block;
				}

				$found = $find_form( $block['innerBlocks'] ?? array() );

				if ( null !== $found ) {
					return $found;
				}
			}

			return null;
		};

		$block                    = $find_form( parse_blocks( $post_content ) );
		$block['attrs']['postId'] = $post_id;
		$rendered                 = $instance->transform_block_content(
			'<div class="wp-block-gatherpress-rsvp-form"></div>',
			$block
		);

		preg_match( '/name="gatherpress_rsvp_form_schema_id" value="([^"]*)"/', $rendered, $matches );

		$schemas   = get_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', true );
		$schema_id = $matches[1] ?? '';

		$this->assertArrayHasKey( $schema_id, $schemas, 'The rendered schema id should name a stored schema.' );

		$route = Utility::invoke_hidden_method( Rest_Api::get_instance(), 'rsvp_form_route' );

		$this->assertTrue(
			call_user_func(
				$route['args']['args']['gatherpress_rsvp_form_schema_id']['validate_callback'],
				$schema_id
			),
			'The RSVP form REST route should accept the rendered schema id.'
		);
		$this->assertSame(
			array(),
			$instance->validate_custom_fields( $post_id, $schema_id, array( 'dietary' => 'none' ) ),
			'A submission from the rendered form should pass schema validation.'
		);
	}

	/**
	 * Tests two forms with the same layout each render their own schema id.
	 *
	 * A block's innerHTML holds only its wrapper and one blank line per inner
	 * block, so two forms with the same wrapper and number of fields used to
	 * match each other, and the second form rendered the first one's id.
	 *
	 * @since 0.36.1
	 * @covers ::get_form_schema_id
	 * @covers ::find_form_schema_id_in_blocks
	 * @covers ::blocks_match
	 * @covers ::extract_form_fields_from_inner_blocks
	 *
	 * @return void
	 */
	public function test_forms_with_the_same_layout_render_their_own_schema_id(): void {
		$instance     = Rsvp_Form::get_instance();
		$form         = function ( string $field ): string {
			return $this->rsvp_form(
				'<!-- wp:gatherpress/form-field ' . $field . ' -->
<div class="wp-block-gatherpress-form-field"></div>
<!-- /wp:gatherpress/form-field -->'
			);
		};
		$post_content = $form( '{"fieldName":"dietary","fieldType":"text","required":true}' )
			. "\n\n"
			. $form( '{"fieldName":"tshirt_size","fieldType":"text"}' );
		$post_id      = $this->factory()->post->create(
			array(
				'post_type'    => Event::POST_TYPE,
				'post_content' => $post_content,
			)
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		$instance->save_form_schema( $post_id );

		$schemas  = get_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', true );
		$rendered = $this->render_schema_ids( $post_id, $post_content );

		$this->assertCount( 2, array_unique( $rendered ), 'Each form should render its own schema id.' );
		$this->assertArrayHasKey(
			'dietary',
			$schemas[ $rendered[0] ]['fields'],
			'The first form should name its own schema.'
		);
		$this->assertArrayHasKey(
			'tshirt_size',
			$schemas[ $rendered[1] ]['fields'],
			'The second form should name its own schema.'
		);
		$this->assertSame(
			array(),
			$instance->validate_custom_fields( $post_id, $rendered[1], array( 'tshirt_size' => 'L' ) ),
			'The second form should not be held to the first form\'s required field.'
		);
	}

	/**
	 * Data provider for test_forms_with_the_same_wrapper_render_schema_ids.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string[]}>
	 */
	public function data_forms_with_the_same_wrapper(): array {
		$block   = static function ( string $name, string $attrs, string $inner = '' ): string {
			return '<!-- wp:' . $name . ' ' . $attrs . ' -->
<div>' . $inner . '</div>
<!-- /wp:' . $name . ' -->';
		};
		$dietary = '{"fieldName":"dietary","fieldType":"text"}';
		$tshirt  = '{"fieldName":"tshirt_size","fieldType":"text"}';

		return array(
			'inner blocks with different names'  => array(
				$block( 'gatherpress/form-field', $dietary ),
				$block( 'paragraph', $dietary ),
				array( 'form_0', 'form_2' ),
			),
			'inner blocks with different markup' => array(
				$block( 'gatherpress/form-field', $dietary, 'Dietary needs' ),
				$block( 'gatherpress/form-field', $dietary, 'T-shirt size' ),
				array( 'form_0', 'form_0' ),
			),
			'a difference nested deeper'         => array(
				$block( 'group', '{}', $block( 'gatherpress/form-field', $dietary ) ),
				$block( 'group', '{}', $block( 'gatherpress/form-field', $tshirt ) ),
				array( 'form_0', 'form_2' ),
			),
			'identical forms'                    => array(
				$block( 'gatherpress/form-field', $dietary ),
				$block( 'gatherpress/form-field', $dietary ),
				array( 'form_0', 'form_0' ),
			),
		);
	}

	/**
	 * Tests forms with the same wrapper are told apart by their fields.
	 *
	 * Forms with the same fields share the first form's id, whose schema
	 * holds the same fields as their own.
	 *
	 * @since 0.36.1
	 * @covers ::get_form_schema_id
	 * @covers ::find_form_schema_id_in_blocks
	 * @covers ::blocks_match
	 * @covers ::extract_form_fields_from_inner_blocks
	 * @dataProvider data_forms_with_the_same_wrapper
	 *
	 * @param string   $first    Inner markup of the first form.
	 * @param string   $second   Inner markup of the second form.
	 * @param string[] $expected The schema ids the forms should render.
	 *
	 * @return void
	 */
	public function test_forms_with_the_same_wrapper_render_schema_ids(
		string $first,
		string $second,
		array $expected
	): void {
		$post_content = $this->rsvp_form( $first ) . "\n\n" . $this->rsvp_form( $second );
		$post_id      = $this->factory()->post->create(
			array(
				'post_type'    => Event::POST_TYPE,
				'post_content' => $post_content,
			)
		);

		$this->assertSame( $expected, $this->render_schema_ids( $post_id, $post_content ) );
	}

	/**
	 * Data provider for test_hooked_block_in_a_form_keeps_its_schema_id.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function data_hooked_block_in_a_form(): array {
		$form      = function ( string $field_name ): string {
			return $this->rsvp_form(
				'<!-- wp:gatherpress/form-field {"fieldName":"' . $field_name . '","fieldType":"text"} -->
<div class="wp-block-gatherpress-form-field"></div>
<!-- /wp:gatherpress/form-field -->

<!-- wp:button -->
<div class="wp-block-button"><a class="wp-block-button__link wp-element-button">Submit</a></div>
<!-- /wp:button -->'
			);
		};
		$paragraph = '<!-- wp:paragraph -->
<p>Before the form.</p>
<!-- /wp:paragraph -->';
		$group     = '<!-- wp:group -->
<div class="wp-block-group">' . $form( 'dietary' ) . '</div>
<!-- /wp:group -->';

		return array(
			'one form, not the first block' => array( $paragraph . "\n\n" . $form( 'dietary' ) ),
			'one form, nested in a group'   => array( $paragraph . "\n\n" . $group ),
			'two forms, same layout'        => array( $form( 'dietary' ) . "\n\n" . $form( 'tshirt_size' ) ),
		);
	}

	/**
	 * Tests a block hooked into a form leaves the form on its own schema id.
	 *
	 * Block Hooks insert into the content before the form renders, so the
	 * rendered form has an inner block that the saved one does not.
	 *
	 * @since 0.36.1
	 * @covers ::get_form_schema_id
	 * @covers ::find_form_schema_id_in_blocks
	 * @covers ::blocks_match
	 * @dataProvider data_hooked_block_in_a_form
	 *
	 * @param string $post_content Event content holding the forms.
	 *
	 * @return void
	 */
	public function test_hooked_block_in_a_form_keeps_its_schema_id( string $post_content ): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type'    => Event::POST_TYPE,
				'post_content' => $post_content,
			)
		);
		$hook     = static function ( array $hooked, string $position, ?string $anchor, $context ): array {
			if ( 'after' === $position && 'core/button' === $anchor && $context instanceof WP_Post ) {
				$hooked[] = 'core/paragraph';
			}

			return $hooked;
		};

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		$instance->save_form_schema( $post_id );

		add_filter( 'hooked_block_types', $hook, 10, 4 );
		$hooked_content = apply_block_hooks_to_content_from_post_object( $post_content, get_post( $post_id ) );
		remove_filter( 'hooked_block_types', $hook, 10 );

		$this->assertStringContainsString( 'wp:paragraph', $hooked_content );
		$this->assertSame(
			array_keys( get_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', true ) ),
			$this->render_schema_ids( $post_id, $hooked_content ),
			'Each form should render the schema id stored for it.'
		);
	}

	/**
	 * Wrap inner block markup in an RSVP Form block.
	 *
	 * @since 0.36.1
	 *
	 * @param string $inner Inner block markup.
	 *
	 * @return string RSVP Form block markup.
	 */
	private function rsvp_form( string $inner ): string {
		return '<!-- wp:gatherpress/rsvp-form -->
<div class="wp-block-gatherpress-rsvp-form">
' . $inner . '
</div>
<!-- /wp:gatherpress/rsvp-form -->';
	}

	/**
	 * Render each RSVP form in the content, nested ones included, and collect its schema id.
	 *
	 * @since 0.36.1
	 *
	 * @param int    $post_id      The event post ID.
	 * @param string $post_content The event content.
	 *
	 * @return string[] One schema id per form, in order.
	 */
	private function render_schema_ids( int $post_id, string $post_content ): array {
		$forms   = array();
		$collect = static function ( array $blocks ) use ( &$collect, &$forms ): void {
			foreach ( $blocks as $block ) {
				if ( 'gatherpress/rsvp-form' === $block['blockName'] ) {
					$forms[] = $block;
				} else {
					$collect( $block['innerBlocks'] ?? array() );
				}
			}
		};

		$collect( parse_blocks( $post_content ) );

		$schema_ids = array();

		foreach ( $forms as $block ) {
			$block['attrs']['postId'] = $post_id;

			preg_match(
				'/name="gatherpress_rsvp_form_schema_id" value="([^"]*)"/',
				Rsvp_Form::get_instance()->transform_block_content(
					'<div class="wp-block-gatherpress-rsvp-form"></div>',
					$block
				),
				$matches
			);

			$schema_ids[] = $matches[1] ?? '';
		}

		return $schema_ids;
	}

	/**
	 * Tests a pinned input id is carried into the stored schema.
	 *
	 * Generated ids change on every render, so only an author-set id is
	 * worth storing.
	 *
	 * @since 0.36.0
	 * @covers ::extract_form_fields_from_inner_blocks
	 *
	 * @return void
	 */
	public function test_save_form_schema_carries_a_pinned_input_id(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type'    => Event::POST_TYPE,
				'post_content' => '<!-- wp:gatherpress/rsvp-form -->
					<div class="wp-block-gatherpress-rsvp-form">
						<!-- wp:gatherpress/form-field '
					. '{"fieldName":"pinned","fieldType":"text","inputId":"my_plugin_pinned"} -->
						<div class="wp-block-gatherpress-form-field"></div>
						<!-- /wp:gatherpress/form-field -->
						<!-- wp:gatherpress/form-field '
					. '{"fieldName":"loose","fieldType":"text"} -->
						<div class="wp-block-gatherpress-form-field"></div>
						<!-- /wp:gatherpress/form-field -->
					</div>
					<!-- /wp:gatherpress/rsvp-form -->',
			)
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$instance->save_form_schema( $post_id );

		$fields = get_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', true )['form_0']['fields'];

		$this->assertSame(
			'my_plugin_pinned',
			$fields['pinned']['input_id'],
			'A pinned id should be stored with the field.'
		);
		$this->assertArrayNotHasKey(
			'input_id',
			$fields['loose'],
			'A field with no pinned id should carry no input_id at all.'
		);
	}

	/**
	 * Tests a filtered schema survives a save with no RSVP Form block.
	 *
	 * The block-derived set is the only producer of the meta, so a post with
	 * no RSVP Form block used to take the delete branch and destroy a schema
	 * written by anything else.
	 *
	 * @since 0.36.0
	 * @covers ::save_form_schema
	 *
	 * @return void
	 */
	public function test_save_form_schema_keeps_a_filtered_schema(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type'    => Event::POST_TYPE,
				'post_content' => '<!-- wp:paragraph --><p>No form here.</p><!-- /wp:paragraph -->',
			)
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$external = array(
			'external_0' => array(
				'hash'   => 'external',
				'fields' => array(
					'dietary' => array(
						'name'        => 'dietary',
						'type'        => 'text',
						'required'    => true,
						'label'       => 'Dietary needs',
						'placeholder' => '',
					),
				),
			),
		);

		update_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', $external );

		// Without a filter the meta is destroyed, which is the bug.
		$instance->save_form_schema( $post_id );

		$this->assertSame(
			'',
			get_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', true ),
			'A post with no RSVP Form block still clears the block-derived meta.'
		);

		update_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', $external );

		$filter = static function ( array $schemas, int $filtered_post_id ) use ( $external ) {
			return array_merge( $schemas, $external ) + array( 'saw_post_id' => $filtered_post_id );
		};

		add_filter( 'gatherpress_rsvp_form_schemas', $filter, 10, 2 );
		$instance->save_form_schema( $post_id );
		remove_filter( 'gatherpress_rsvp_form_schemas', $filter, 10 );

		$stored = get_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', true );

		$this->assertArrayHasKey(
			'external_0',
			$stored,
			'A schema supplied by the filter should be stored.'
		);
		$this->assertSame(
			$post_id,
			$stored['saw_post_id'],
			'The filter should receive the post being saved.'
		);
	}

	/**
	 * Tests the filter receives the block-derived schemas.
	 *
	 * @since 0.36.0
	 * @covers ::save_form_schema
	 *
	 * @return void
	 */
	public function test_save_form_schema_filter_receives_block_schemas(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type'    => Event::POST_TYPE,
				'post_content' => '<!-- wp:gatherpress/rsvp-form -->
					<div class="wp-block-gatherpress-rsvp-form">
						<!-- wp:gatherpress/form-field '
					. '{"fieldName":"custom_field","fieldType":"text","required":true} -->
						<div class="wp-block-gatherpress-form-field"></div>
						<!-- /wp:gatherpress/form-field -->
					</div>
					<!-- /wp:gatherpress/rsvp-form -->',
			)
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$received = null;
		$filter   = static function ( array $schemas ) use ( &$received ) {
			$received = $schemas;

			return $schemas;
		};

		add_filter( 'gatherpress_rsvp_form_schemas', $filter );
		$instance->save_form_schema( $post_id );
		remove_filter( 'gatherpress_rsvp_form_schemas', $filter );

		$this->assertIsArray( $received, 'The filter should run on every save.' );
		$this->assertArrayHasKey(
			'form_0',
			$received,
			'The filter should receive the schemas derived from the blocks.'
		);
	}

	/**
	 * Tests the filter can clear the schemas.
	 *
	 * @since 0.36.0
	 * @covers ::save_form_schema
	 *
	 * @return void
	 */
	public function test_save_form_schema_filter_can_clear(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type'    => Event::POST_TYPE,
				'post_content' => '<!-- wp:gatherpress/rsvp-form -->
					<div class="wp-block-gatherpress-rsvp-form">
						<!-- wp:gatherpress/form-field '
					. '{"fieldName":"custom_field","fieldType":"text","required":true} -->
						<div class="wp-block-gatherpress-form-field"></div>
						<!-- /wp:gatherpress/form-field -->
					</div>
					<!-- /wp:gatherpress/rsvp-form -->',
			)
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		add_filter( 'gatherpress_rsvp_form_schemas', '__return_empty_array' );
		$instance->save_form_schema( $post_id );
		remove_filter( 'gatherpress_rsvp_form_schemas', '__return_empty_array' );

		$this->assertSame(
			'',
			get_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', true ),
			'An empty filtered result should still remove the meta.'
		);
	}

	/**
	 * Tests the save_form_schema method.
	 *
	 * Verifies that form schemas are correctly extracted and saved as post meta
	 * when a post is saved.
	 *
	 * @since 0.33.0
	 * @covers ::save_form_schema
	 * @covers ::extract_form_schemas_from_blocks
	 * @covers ::extract_form_fields_from_inner_blocks
	 *
	 * @return void
	 */
	public function test_save_form_schema(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type'    => Event::POST_TYPE,
				'post_content' => '<!-- wp:gatherpress/rsvp-form -->
					<div class="wp-block-gatherpress-rsvp-form">
						<!-- wp:gatherpress/form-field '
					. '{"fieldName":"custom_field","fieldType":"text","required":true} -->
						<div class="wp-block-gatherpress-form-field"></div>
						<!-- /wp:gatherpress/form-field -->
					</div>
					<!-- /wp:gatherpress/rsvp-form -->',
			)
		);

		// Set up user permissions.
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$instance->save_form_schema( $post_id );

		$schemas = get_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', true );

		$this->assertIsArray( $schemas );
		$this->assertArrayHasKey( 'form_0', $schemas );
		$this->assertArrayHasKey( 'fields', $schemas['form_0'] );
		$this->assertArrayHasKey( 'hash', $schemas['form_0'] );
		$this->assertArrayHasKey( 'custom_field', $schemas['form_0']['fields'] );

		$field_config = $schemas['form_0']['fields']['custom_field'];
		$this->assertEquals( 'custom_field', $field_config['name'] );
		$this->assertEquals( 'text', $field_config['type'] );
		$this->assertTrue( $field_config['required'] );
	}

	/**
	 * Tests save_form_schema with multiple forms.
	 *
	 * Verifies that multiple RSVP forms on the same post generate
	 * separate schemas with unique form IDs.
	 *
	 * @since 0.33.0
	 * @covers ::save_form_schema
	 * @covers ::extract_form_schemas_from_blocks
	 *
	 * @return void
	 */
	public function test_save_form_schema_multiple_forms(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type'    => Event::POST_TYPE,
				'post_content' => '<!-- wp:gatherpress/rsvp-form -->
<div class="wp-block-gatherpress-rsvp-form">
<!-- wp:gatherpress/form-field {"fieldName":"field1","fieldType":"text"} -->
<div class="wp-block-gatherpress-form-field"></div>
<!-- /wp:gatherpress/form-field -->
</div>
<!-- /wp:gatherpress/rsvp-form -->

<!-- wp:gatherpress/rsvp-form -->
<div class="wp-block-gatherpress-rsvp-form">
<!-- wp:gatherpress/form-field {"fieldName":"field2","fieldType":"email"} -->
<div class="wp-block-gatherpress-form-field"></div>
<!-- /wp:gatherpress/form-field -->
</div>
<!-- /wp:gatherpress/rsvp-form -->',
			)
		);

		// Set up user permissions.
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$instance->save_form_schema( $post_id );

		$schemas = get_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', true );

		$this->assertIsArray( $schemas );
		$this->assertNotEmpty( $schemas );

		// Check that we have the first form at minimum.
		$this->assertArrayHasKey( 'form_0', $schemas );
		$this->assertArrayHasKey( 'field1', $schemas['form_0']['fields'] );

		// If there's a second form, check it too.
		if ( isset( $schemas['form_1'] ) ) {
			$this->assertArrayHasKey( 'field2', $schemas['form_1']['fields'] );
		}
	}

	/**
	 * Tests save_form_schema removes schemas when no forms present.
	 *
	 * Verifies that form schema meta is deleted when a post no longer
	 * contains any RSVP forms.
	 *
	 * @since 0.33.0
	 * @covers ::save_form_schema
	 *
	 * @return void
	 */
	public function test_save_form_schema_removes_when_no_forms(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type'    => Event::POST_TYPE,
				'post_content' => '<!-- wp:paragraph --><p>No RSVP forms here</p><!-- /wp:paragraph -->',
			)
		);

		// Set up user permissions.
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		// First add some schema meta.
		update_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', array( 'form_0' => array() ) );

		$instance->save_form_schema( $post_id );

		$schemas = get_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', true );

		$this->assertEmpty( $schemas );
	}

	/**
	 * Tests save_form_schema skips when user cannot edit post.
	 *
	 * Verifies that form schema processing is skipped when user
	 * lacks permission to edit the post.
	 *
	 * @since 0.33.0
	 * @covers ::save_form_schema
	 *
	 * @return void
	 */
	public function test_save_form_schema_skips_without_permission(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type'    => Event::POST_TYPE,
				'post_content' => '<!-- wp:gatherpress/rsvp-form -->
<div class="wp-block-gatherpress-rsvp-form">
<!-- wp:gatherpress/form-field {"fieldName":"test_field","fieldType":"text"} -->
<div class="wp-block-gatherpress-form-field"></div>
<!-- /wp:gatherpress/form-field -->
</div>
<!-- /wp:gatherpress/rsvp-form -->',
			)
		);

		// Set current user to subscriber (no edit permissions).
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$instance->save_form_schema( $post_id );

		// Should not process schema without permission.
		$schemas = get_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', true );
		$this->assertEmpty( $schemas );
	}

	/**
	 * Tests the sanitize_custom_field_value method with text fields.
	 *
	 * Verifies that text field sanitization works correctly with
	 * sanitization and required field checking.
	 *
	 * @since 0.33.0
	 * @covers ::sanitize_custom_field_value
	 *
	 * @return void
	 */
	public function test_sanitize_custom_field_value_text(): void {
		$instance = Rsvp_Form::get_instance();

		// Test valid text field.
		$config = array(
			'type'     => 'text',
			'required' => false,
		);
		$result = $instance->sanitize_custom_field_value( 'Valid text input', $config );
		$this->assertEquals( 'Valid text input', $result );

		// Test required field with empty value.
		$config = array(
			'type'     => 'text',
			'required' => true,
		);
		$result = $instance->sanitize_custom_field_value( '', $config );
		$this->assertFalse( $result );

		// Test text sanitization.
		$result = $instance->sanitize_custom_field_value( '<script>alert("xss")</script>Safe text', $config );
		$this->assertEquals( 'Safe text', $result );
	}

	/**
	 * Tests the sanitize_custom_field_value method with email fields.
	 *
	 * Verifies that email field sanitization correctly validates
	 * email addresses and handles required fields.
	 *
	 * @since 0.33.0
	 * @covers ::sanitize_custom_field_value
	 *
	 * @return void
	 */
	public function test_sanitize_custom_field_value_email(): void {
		$instance = Rsvp_Form::get_instance();

		// Test valid email.
		$config = array(
			'type'     => 'email',
			'required' => false,
		);
		$result = $instance->sanitize_custom_field_value( 'test@example.com', $config );
		$this->assertEquals( 'test@example.com', $result );

		// Test invalid email.
		$result = $instance->sanitize_custom_field_value( 'not-an-email', $config );
		$this->assertFalse( $result );

		// Test required field with empty value.
		$config = array(
			'type'     => 'email',
			'required' => true,
		);
		$result = $instance->sanitize_custom_field_value( '', $config );
		$this->assertFalse( $result );
	}

	/**
	 * Tests the sanitize_custom_field_value method with number fields.
	 *
	 * Verifies that number field sanitization correctly validates
	 * numeric values and handles required fields.
	 *
	 * @since 0.33.0
	 * @covers ::sanitize_custom_field_value
	 *
	 * @return void
	 */
	public function test_sanitize_custom_field_value_number(): void {
		$instance = Rsvp_Form::get_instance();

		// Test valid integer.
		$config = array(
			'type'     => 'number',
			'required' => false,
		);
		$result = $instance->sanitize_custom_field_value( '42', $config );
		$this->assertEquals( 42.0, $result );

		// Test valid float.
		$result = $instance->sanitize_custom_field_value( '3.14', $config );
		$this->assertEquals( 3.14, $result );

		// Test invalid number.
		$result = $instance->sanitize_custom_field_value( 'not-a-number', $config );
		$this->assertFalse( $result );

		// Test required field with empty value.
		$config = array(
			'type'     => 'number',
			'required' => true,
		);
		$result = $instance->sanitize_custom_field_value( '', $config );
		$this->assertFalse( $result );
	}

	/**
	 * Tests the sanitize_custom_field_value method with select fields.
	 *
	 * Verifies that select field sanitization correctly validates
	 * against allowed options.
	 *
	 * @since 0.33.0
	 * @covers ::sanitize_custom_field_value
	 *
	 * @return void
	 */
	public function test_sanitize_custom_field_value_select(): void {
		$instance = Rsvp_Form::get_instance();

		// Test valid option.
		$config = array(
			'type'     => 'select',
			'required' => false,
			'options'  => array( 'option1', 'option2', 'option3' ),
		);
		$result = $instance->sanitize_custom_field_value( 'option2', $config );
		$this->assertEquals( 'option2', $result );

		// Test invalid option.
		$result = $instance->sanitize_custom_field_value( 'invalid-option', $config );
		$this->assertFalse( $result );

		// Test required field with empty value.
		$config = array(
			'type'     => 'select',
			'required' => true,
			'options'  => array( 'option1', 'option2', 'option3' ),
		);
		$result = $instance->sanitize_custom_field_value( '', $config );
		$this->assertFalse( $result );
	}

	/**
	 * Tests that a required select field persists an explicit "0" value.
	 *
	 * "0" is a real option value the schema preserves, so required validation
	 * must not treat it as an empty submit.
	 *
	 * @since 0.36.0
	 * @covers ::sanitize_custom_field_value
	 */
	public function test_sanitize_custom_field_value_select_preserves_zero(): void {
		$instance = Rsvp_Form::get_instance();

		$config = array(
			'type'     => 'select',
			'required' => true,
			'options'  => array( '0', '1' ),
		);

		$result = $instance->sanitize_custom_field_value( '0', $config );
		$this->assertSame( '0', $result );
	}

	/**
	 * Tests the sanitize_custom_field_value method with checkbox fields.
	 *
	 * Verifies that checkbox field sanitization correctly converts
	 * values to 1 or 0.
	 *
	 * @since 0.33.0
	 * @covers ::sanitize_custom_field_value
	 *
	 * @return void
	 */
	public function test_sanitize_custom_field_value_checkbox(): void {
		$instance = Rsvp_Form::get_instance();

		// Test checked checkbox.
		$config = array(
			'type'     => 'checkbox',
			'required' => false,
		);
		$result = $instance->sanitize_custom_field_value( 'on', $config );
		$this->assertEquals( 1, $result );

		// Test unchecked checkbox.
		$result = $instance->sanitize_custom_field_value( '', $config );
		$this->assertEquals( 0, $result );

		// Test various truthy values.
		$result = $instance->sanitize_custom_field_value( '1', $config );
		$this->assertEquals( 1, $result );

		$result = $instance->sanitize_custom_field_value( 'true', $config );
		$this->assertEquals( 1, $result );
	}

	/**
	 * Tests the sanitize_custom_field_value method with textarea fields.
	 *
	 * Verifies that textarea field sanitization correctly handles
	 * max length constraints.
	 *
	 * @since 0.33.0
	 * @covers ::sanitize_custom_field_value
	 *
	 * @return void
	 */
	public function test_sanitize_custom_field_value_textarea(): void {
		$instance = Rsvp_Form::get_instance();

		// Test valid textarea within length limit.
		$config = array(
			'type'       => 'textarea',
			'required'   => false,
			'max_length' => 100,
		);
		$value  = 'This is a valid textarea content.';
		$result = $instance->sanitize_custom_field_value( $value, $config );
		$this->assertEquals( $value, $result );

		// Test textarea exceeding length limit.
		$long_value = str_repeat( 'a', 101 );
		$result     = $instance->sanitize_custom_field_value( $long_value, $config );
		$this->assertFalse( $result );

		// Test default max length (1000).
		$config       = array(
			'type'     => 'textarea',
			'required' => false,
		);
		$medium_value = str_repeat( 'a', 500 );
		$result       = $instance->sanitize_custom_field_value( $medium_value, $config );
		$this->assertEquals( $medium_value, $result );
	}

	/**
	 * Create an event carrying a form schema with one field of each shape under test.
	 *
	 * @since 0.36.0
	 *
	 * @return int The event post ID.
	 */
	private function create_event_with_schema(): int {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		update_post_meta(
			$post_id,
			'gatherpress_rsvp_form_schemas',
			array(
				'form_0' => array(
					'hash'   => 'test',
					'fields' => array(
						'dietary' => array(
							'name'        => 'dietary',
							'type'        => 'text',
							'required'    => true,
							'label'       => 'Dietary needs',
							'placeholder' => '',
						),
						'contact' => array(
							'name'        => 'contact',
							'type'        => 'email',
							'required'    => false,
							'label'       => 'Backup email',
							'placeholder' => '',
						),
						'tshirt'  => array(
							'name'        => 'tshirt',
							'type'        => 'select',
							'required'    => false,
							'label'       => '',
							'placeholder' => '',
							'options'     => array( 'S', 'M', 'L' ),
						),
						'email'   => array(
							'name'        => 'email',
							'type'        => 'email',
							'required'    => true,
							'label'       => 'Email',
							'placeholder' => '',
						),
					),
				),
			)
		);

		return $post_id;
	}

	/**
	 * Data provider for custom-field validation.
	 *
	 * @since 0.36.0
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function data_custom_field_validation(): array {
		return array(
			'a missing required field is rejected'    => array(
				array(),
				array( 'dietary' ),
				'Dietary needs is required.',
			),
			'an empty required field is rejected'     => array(
				array( 'dietary' => '' ),
				array( 'dietary' ),
				'Dietary needs is required.',
			),
			'an invalid email is rejected'            => array(
				array(
					'dietary' => 'none',
					'contact' => 'not-an-email',
				),
				array( 'contact' ),
				'Backup email must be a valid email address.',
			),
			'a value outside the options is rejected' => array(
				array(
					'dietary' => 'none',
					'tshirt'  => 'XXL',
				),
				array( 'tshirt' ),
				'tshirt must be one of the available choices.',
			),
			'every failing field is reported'         => array(
				array( 'contact' => 'nope' ),
				array( 'dietary', 'contact' ),
				'Dietary needs is required. Backup email must be a valid email address.',
			),
			'an empty optional field is allowed'      => array(
				array(
					'dietary' => 'none',
					'contact' => '',
				),
				array(),
				'',
			),
			'valid values are accepted'               => array(
				array(
					'dietary' => 'none',
					'contact' => 'backup@example.com',
					'tshirt'  => 'M',
				),
				array(),
				'',
			),
		);
	}

	/**
	 * Tests validate_custom_fields against a stored schema.
	 *
	 * @since 0.36.0
	 * @covers ::validate_custom_fields
	 * @covers ::get_schema_fields
	 * @covers ::get_field_label
	 * @covers ::get_field_error_message
	 *
	 * @dataProvider data_custom_field_validation
	 *
	 * @param array<string, mixed> $values          Submitted values keyed by field name.
	 * @param string[]             $expected_fields The field names expected to fail.
	 * @param string               $expected_text   The messages, joined, that the failures should produce.
	 *
	 * @return void
	 */
	public function test_validate_custom_fields( array $values, array $expected_fields, string $expected_text ): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->create_event_with_schema();
		$errors   = $instance->validate_custom_fields( $post_id, 'form_0', $values );

		$this->assertSame(
			$expected_fields,
			array_keys( $errors ),
			'The failing fields should be reported, and only those.'
		);
		$this->assertSame(
			$expected_text,
			implode( ' ', $errors ),
			'Each failure should explain itself in terms of the field.'
		);
	}

	/**
	 * Tests validate_custom_fields ignores built-in fields.
	 *
	 * The schema carries an `email` field, but that one belongs to the RSVP
	 * form itself and is validated before custom fields are considered.
	 *
	 * @since 0.36.0
	 * @covers ::validate_custom_fields
	 *
	 * @return void
	 */
	public function test_validate_custom_fields_skips_built_in_fields(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->create_event_with_schema();
		$errors   = $instance->validate_custom_fields( $post_id, 'form_0', array( 'dietary' => 'none' ) );

		$this->assertSame(
			array(),
			$errors,
			'A missing built-in field should not be reported as a custom-field failure.'
		);
	}

	/**
	 * Tests an unrecognized schema id is rejected when the event defines a form.
	 *
	 * Resolving an unknown id to no fields would skip every required answer
	 * on the form, which is the bypass the validation exists to close.
	 *
	 * @since 0.36.0
	 * @covers ::validate_custom_fields
	 *
	 * @return void
	 */
	public function test_validate_custom_fields_rejects_an_unrecognized_schema(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->create_event_with_schema();

		foreach ( array( '', 'does_not_exist' ) as $form_schema_id ) {
			$errors = $instance->validate_custom_fields( $post_id, $form_schema_id, array( 'dietary' => 'none' ) );

			$this->assertSame(
				array( Rsvp_Form::SCHEMA_ID_FIELD ),
				array_keys( $errors ),
				'A submission naming no known schema should be rejected.'
			);
		}
	}

	/**
	 * Tests any schema id is accepted when the event defines no form.
	 *
	 * @since 0.36.0
	 * @covers ::validate_custom_fields
	 *
	 * @return void
	 */
	public function test_validate_custom_fields_without_a_schema(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$this->assertSame(
			array(),
			$instance->validate_custom_fields( $post_id, '', array() ),
			'An event with no stored schemas has nothing to validate.'
		);
		$this->assertSame(
			array(),
			$instance->validate_custom_fields( $post_id, 'does_not_exist', array() ),
			'An event with no stored schemas should not reject a schema id.'
		);
	}

	/**
	 * Tests a required answer that sanitizes away is rejected.
	 *
	 * Whitespace passes the requiredness check, because it is neither null
	 * nor '', but sanitizing trims it to nothing.
	 *
	 * @since 0.36.0
	 * @covers ::validate_custom_fields
	 *
	 * @return void
	 */
	public function test_validate_custom_fields_rejects_a_value_that_sanitizes_away(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->create_event_with_schema();

		$this->assertSame(
			array( 'dietary' => 'Dietary needs is required.' ),
			$instance->validate_custom_fields( $post_id, 'form_0', array( 'dietary' => '   ' ) ),
			'Whitespace is not an answer to a required field.'
		);
		$this->assertSame(
			array(),
			$instance->validate_custom_fields( $post_id, 'form_0', array( 'dietary' => '0' ) ),
			'An explicit zero is a real answer and should survive.'
		);
	}

	/**
	 * Data provider for values that are not scalars.
	 *
	 * @since 0.36.0
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function data_non_scalar_values(): array {
		return array(
			'a list'         => array( array( 'a', 'b' ) ),
			'a map'          => array( array( 'answer' => 'a' ) ),
			'an empty array' => array( array() ),
			'an object'      => array( new \stdClass() ),
		);
	}

	/**
	 * Tests a non-scalar value is rejected rather than fataling.
	 *
	 * A REST submission carries a decoded JSON body, so a field can arrive as
	 * an array. The sanitizers take strings and raise a TypeError otherwise.
	 *
	 * @since 0.36.0
	 * @covers ::sanitize_custom_field_value
	 *
	 * @dataProvider data_non_scalar_values
	 *
	 * @param mixed $value The value a client submitted for the field.
	 *
	 * @return void
	 */
	public function test_sanitize_custom_field_value_with_a_non_scalar( $value ): void {
		$instance = Rsvp_Form::get_instance();

		foreach ( array( 'text', 'email', 'number', 'textarea', 'select' ) as $type ) {
			$this->assertFalse(
				$instance->sanitize_custom_field_value(
					$value,
					array(
						'type'     => $type,
						'required' => true,
						'options'  => array( 'a' ),
					)
				),
				'A non-scalar value should be rejected rather than reaching the sanitizers.'
			);
		}
	}

	/**
	 * Tests a non-scalar value is reported against its field.
	 *
	 * @since 0.36.0
	 * @covers ::validate_custom_fields
	 *
	 * @return void
	 */
	public function test_validate_custom_fields_rejects_a_non_scalar(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->create_event_with_schema();

		$this->assertSame(
			array( 'dietary' ),
			array_keys(
				$instance->validate_custom_fields( $post_id, 'form_0', array( 'dietary' => array( 'a', 'b' ) ) )
			),
			'An array submitted for a text field should be reported, not fataled on.'
		);
	}

	/**
	 * Tests malformed select options are rejected rather than fataling.
	 *
	 * `in_array()` raises a TypeError when the haystack is not an array, and
	 * the stored schema can carry a scalar there.
	 *
	 * @since 0.36.0
	 * @covers ::sanitize_custom_field_value
	 *
	 * @return void
	 */
	public function test_sanitize_custom_field_value_with_malformed_options(): void {
		$instance = Rsvp_Form::get_instance();

		foreach ( array( 'select', 'radio' ) as $type ) {
			$this->assertFalse(
				$instance->sanitize_custom_field_value(
					'S',
					array(
						'type'     => $type,
						'required' => false,
						'options'  => 'S,M,L',
					)
				),
				'Scalar options should be rejected rather than raising a TypeError.'
			);
			$this->assertFalse(
				$instance->sanitize_custom_field_value(
					'S',
					array(
						'type'     => $type,
						'required' => false,
					)
				),
				'Absent options should be rejected.'
			);
		}
	}

	/**
	 * Data provider for malformed stored schemas.
	 *
	 * The schema is post meta, so its shape is whatever is in the database.
	 *
	 * @since 0.36.0
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function data_malformed_schemas(): array {
		return array(
			'the meta is a string'         => array( 'corrupted' ),
			'the meta is a number'         => array( 42 ),
			'the schema entry is a string' => array( array( 'form_0' => 'corrupted' ) ),
			'fields is a string'           => array( array( 'form_0' => array( 'fields' => 'corrupted' ) ) ),
			'fields is a number'           => array( array( 'form_0' => array( 'fields' => 7 ) ) ),
			'a field config is a string'   => array(
				array(
					'form_0' => array(
						'fields' => array( 'dietary' => 'corrupted' ),
					),
				),
			),
			'a field config is a number'   => array(
				array(
					'form_0' => array(
						'fields' => array( 'dietary' => 7 ),
					),
				),
			),
		);
	}

	/**
	 * Tests a malformed stored schema yields no fields rather than a fatal.
	 *
	 * `get_schema_fields()` declares an array return and its callers pass each
	 * config to `sanitize_custom_field_value()`, which is typed `array`, so an
	 * unchecked shape here is a fatal rather than a bad answer.
	 *
	 * @since 0.36.0
	 * @covers ::get_schema_fields
	 * @covers ::validate_custom_fields
	 * @covers ::validate_custom_fields_from_post
	 *
	 * @dataProvider data_malformed_schemas
	 *
	 * @param mixed $schemas The corrupted value stored in the schema meta.
	 *
	 * @return void
	 */
	public function test_malformed_schema_yields_no_fields( $schemas ): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		update_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', $schemas );

		$this->assertSame(
			array(),
			$instance->get_schema_fields( $post_id, 'form_0' ),
			'A malformed schema should yield no field definitions.'
		);
		$this->assertSame(
			array(),
			$instance->validate_custom_fields( $post_id, 'form_0', array( 'dietary' => 'none' ) ),
			'A malformed schema should validate rather than fail.'
		);
		$this->assertSame(
			array(),
			$instance->validate_custom_fields_from_post( $post_id, 'form_0' ),
			'Reading a malformed schema from POST should not fail.'
		);
	}

	/**
	 * Tests a usable field survives alongside a malformed sibling.
	 *
	 * @since 0.36.0
	 * @covers ::get_schema_fields
	 *
	 * @return void
	 */
	public function test_malformed_field_does_not_discard_its_siblings(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		update_post_meta(
			$post_id,
			'gatherpress_rsvp_form_schemas',
			array(
				'form_0' => array(
					'fields' => array(
						'broken'  => 'corrupted',
						'dietary' => array(
							'name'        => 'dietary',
							'type'        => 'text',
							'required'    => true,
							'label'       => 'Dietary needs',
							'placeholder' => '',
						),
					),
				),
			)
		);

		$this->assertSame(
			array( 'dietary' ),
			array_keys( $instance->get_schema_fields( $post_id, 'form_0' ) ),
			'The usable field should survive, the malformed one should be dropped.'
		);
		$this->assertSame(
			array( 'dietary' => 'Dietary needs is required.' ),
			$instance->validate_custom_fields( $post_id, 'form_0', array() ),
			'The usable field should still be enforced.'
		);
	}

	/**
	 * Tests the required message names the field.
	 *
	 * Invoked directly because the helper is private and called from a loop
	 * in the same class, which xdebug does not trace reliably.
	 *
	 * @since 0.36.0
	 * @covers ::get_required_message
	 *
	 * @return void
	 */
	public function test_get_required_message(): void {
		$instance = Rsvp_Form::get_instance();

		$this->assertSame(
			'Website is required.',
			Utility::invoke_hidden_method(
				$instance,
				'get_required_message',
				array( 'website', array( 'label' => 'Website' ) )
			),
			'The message should use the field label.'
		);
		$this->assertSame(
			'website is required.',
			Utility::invoke_hidden_method( $instance, 'get_required_message', array( 'website', array() ) ),
			'The message should fall back to the field name.'
		);
	}

	/**
	 * Tests validate_custom_fields_from_post reads the submitted values.
	 *
	 * @since 0.36.0
	 * @covers ::validate_custom_fields_from_post
	 *
	 * @return void
	 */
	public function test_validate_custom_fields_from_post(): void {
		$instance  = Rsvp_Form::get_instance();
		$post_id   = $this->create_event_with_schema();
		$submitted = array( 'dietary' => 'none' );

		$filter = static function ( $pre_value, $type, $var_name ) use ( &$submitted ) {
			if ( INPUT_POST !== $type ) {
				return $pre_value;
			}

			return $submitted[ $var_name ] ?? '';
		};

		add_filter( 'gatherpress_pre_get_http_input', $filter, 10, 3 );

		$errors = $instance->validate_custom_fields_from_post( $post_id, 'form_0' );

		$this->assertSame(
			array(),
			$errors,
			'A submission answering the required field should pass.'
		);

		$submitted = array();
		$errors    = $instance->validate_custom_fields_from_post( $post_id, 'form_0' );

		remove_filter( 'gatherpress_pre_get_http_input', $filter, 10 );

		$this->assertSame(
			array( 'dietary' ),
			array_keys( $errors ),
			'A submission leaving the required field blank should fail.'
		);
	}

	/**
	 * Tests the sanitize_custom_field_value method with radio fields.
	 *
	 * @since 0.36.0
	 * @covers ::sanitize_custom_field_value
	 *
	 * @return void
	 */
	public function test_sanitize_custom_field_value_radio(): void {
		$instance = Rsvp_Form::get_instance();
		$config   = array(
			'type'     => 'radio',
			'required' => false,
			'options'  => array( 'yes', 'no' ),
		);

		$this->assertSame(
			'yes',
			$instance->sanitize_custom_field_value( 'yes', $config ),
			'An option from the schema should be accepted.'
		);
		$this->assertFalse(
			$instance->sanitize_custom_field_value( 'maybe', $config ),
			'A value outside the schema options should be rejected.'
		);
	}

	/**
	 * Tests the sanitize_custom_field_value method rejects an empty required value.
	 *
	 * @since 0.36.0
	 * @covers ::sanitize_custom_field_value
	 *
	 * @return void
	 */
	public function test_sanitize_custom_field_value_required(): void {
		$instance = Rsvp_Form::get_instance();
		$config   = array(
			'type'     => 'text',
			'required' => true,
		);

		$this->assertFalse(
			$instance->sanitize_custom_field_value( '', $config ),
			'An empty string should be rejected for a required field.'
		);
		$this->assertFalse(
			$instance->sanitize_custom_field_value( null, $config ),
			'A missing value should be rejected for a required field.'
		);
		$this->assertSame(
			'0',
			$instance->sanitize_custom_field_value( '0', $config ),
			'An explicit zero is a real answer and should be accepted.'
		);
	}

	/**
	 * Tests the sanitize_custom_field_value method with URL fields.
	 *
	 * Verifies that URL field sanitization correctly validates
	 * URL format and handles required fields.
	 *
	 * @since 0.33.0
	 * @covers ::sanitize_custom_field_value
	 *
	 * @return void
	 */
	public function test_sanitize_custom_field_value_url(): void {
		$instance = Rsvp_Form::get_instance();

		// Test valid URL.
		$config = array(
			'type'     => 'url',
			'required' => false,
		);
		$result = $instance->sanitize_custom_field_value( 'https://example.com', $config );
		$this->assertEquals( 'https://example.com', $result );

		// Test invalid URL.
		$result = $instance->sanitize_custom_field_value( 'invalid://url with spaces', $config );
		$this->assertFalse( $result );

		// Test another invalid URL format.
		$result = $instance->sanitize_custom_field_value( 'just some text', $config );
		$this->assertFalse( $result );

		// Test required field with empty value.
		$config = array(
			'type'     => 'url',
			'required' => true,
		);
		$result = $instance->sanitize_custom_field_value( '', $config );
		$this->assertFalse( $result );
	}

	/**
	 * Tests the handle_form_visibility method with block attributes.
	 *
	 * Verifies that the method correctly shows/hides elements based on
	 * the success state parameter and gatherpressRsvpFormVisibility attributes.
	 *
	 * @since 0.33.0
	 * @covers ::handle_form_visibility
	 *
	 * @return void
	 */
	public function test_handle_form_visibility(): void {
		$instance = Rsvp_Form::get_instance();

		$html = '<form>
			<div class="wp-block-group" data-gatherpress-rsvp-form-visibility='
			. '"{&quot;onSuccess&quot;:&quot;show&quot;}">Success message</div>
			<div class="wp-block-gatherpress-form-field" data-gatherpress-rsvp-form-visibility='
			. '"{&quot;onSuccess&quot;:&quot;hide&quot;}">Name field</div>
			<div class="wp-block-buttons" data-gatherpress-rsvp-form-visibility='
			. '"{&quot;onSuccess&quot;:&quot;hide&quot;}">Submit Button</div>
		</form>';

		// Test with success = false (default state).
		$result_false = Utility::invoke_hidden_method( $instance, 'handle_form_visibility', array( $html, false ) );
		$this->assertStringContainsString( 'wp-block-group', $result_false );
		$this->assertStringContainsString( 'display: none;', $result_false );
		$this->assertStringContainsString( 'aria-hidden="true"', $result_false );

		// Test with success = true (successful submission).
		$result_true = Utility::invoke_hidden_method( $instance, 'handle_form_visibility', array( $html, true ) );
		$this->assertStringContainsString( 'wp-block-group', $result_true );

		// Check that blocks with onSuccess: 'show' do NOT have display: none.
		preg_match( '/<div[^>]*class="wp-block-group"[^>]*>/', $result_true, $group_matches );
		if ( ! empty( $group_matches[0] ) ) {
			$this->assertStringNotContainsString(
				'display: none;',
				$group_matches[0],
				'Success message should be visible'
			);
		}

		// Check that blocks with onSuccess: 'hide' DO have display: none.
		$this->assertStringContainsString(
			'style="display: none;" class="wp-block-gatherpress-form-field"',
			$result_true
		);
		$this->assertStringContainsString( 'aria-hidden="false"', $result_true );
	}

	/**
	 * Tests the handle_form_visibility method with no attributes.
	 *
	 * Verifies that forms without gatherpressRsvpFormVisibility attributes
	 * remain unchanged.
	 *
	 * @since 0.33.0
	 * @covers ::handle_form_visibility
	 *
	 * @return void
	 */
	public function test_handle_form_visibility_no_attributes(): void {
		$instance = Rsvp_Form::get_instance();

		$html = '<form>
			<div class="wp-block-group">Success message</div>
			<div class="wp-block-gatherpress-form-field">Name field</div>
			<div class="wp-block-button">Submit Button</div>
		</form>';

		// Test that HTML is returned unchanged when no visibility data attributes.
		$result = Utility::invoke_hidden_method( $instance, 'handle_form_visibility', array( $html, true ) );
		$this->assertEquals( $html, $result );
	}

	/**
	 * Tests the apply_visibility_attribute method with no gatherpressRsvpFormVisibility attribute.
	 *
	 * Verifies that blocks without gatherpressRsvpFormVisibility attribute are unchanged.
	 *
	 * @since 0.33.0
	 * @covers ::apply_visibility_attribute
	 *
	 * @return void
	 */
	public function test_apply_visibility_attribute_no_attribute(): void {
		$instance = Rsvp_Form::get_instance();

		$block_content = '<div class="wp-block-paragraph">Normal content</div>';
		$block         = array( 'attrs' => array() );

		$result = $instance->apply_visibility_attribute( $block_content, $block );
		$this->assertEquals( $block_content, $result );
		$this->assertStringNotContainsString( 'data-gatherpress-rsvp-form-visibility', $result );
	}

	/**
	 * Tests the apply_visibility_attribute method with default gatherpressRsvpFormVisibility.
	 *
	 * Verifies that blocks with gatherpressRsvpFormVisibility set to 'default' are unchanged.
	 *
	 * @since 0.33.0
	 * @covers ::apply_visibility_attribute
	 *
	 * @return void
	 */
	public function test_apply_visibility_attribute_default_value(): void {
		$instance = Rsvp_Form::get_instance();

		$block_content = '<div class="wp-block-paragraph">Normal content</div>';
		$block         = array(
			'attrs' => array( 'gatherpressRsvpFormVisibility' => 'default' ),
		);

		$result = $instance->apply_visibility_attribute( $block_content, $block );
		$this->assertEquals( $block_content, $result );
		$this->assertStringNotContainsString( 'data-gatherpress-rsvp-form-visibility', $result );
	}

	/**
	 * Tests apply_visibility_attribute with success state.
	 *
	 * Verifies that blocks with gatherpressRsvpFormVisibility attribute respond correctly to success state.
	 *
	 * @since 0.33.0
	 * @covers ::apply_visibility_attribute
	 *
	 * @return void
	 */
	public function test_apply_visibility_attribute_with_success(): void {
		$instance = Rsvp_Form::get_instance();

		// Mock GET parameter for success state using pre_ filter.
		add_filter(
			'gatherpress_pre_get_http_input',
			function ( $pre_value, $type, $var_name ) {
				if ( INPUT_GET === $type && 'gatherpress_rsvp_success' === $var_name ) {
					return 'true';
				}
				return null;
			},
			10,
			3
		);

		// Test block that shows on success.
		$block_content = '<div class="wp-block-group">Success message</div>';
		$block         = array(
			'blockName' => 'core/group',
			'attrs'     => array(
				'metadata' => array(
					'gatherpressRsvpFormVisibility' => array( 'onSuccess' => 'show' ),
				),
			),
		);

		$result = $instance->apply_visibility_attribute( $block_content, $block );
		$this->assertStringContainsString( 'data-gatherpress-rsvp-form-visibility', $result );
		$this->assertStringContainsString( '&quot;onSuccess&quot;:&quot;show&quot;', $result );

		// Test block that hides on success.
		$block_content = '<div class="wp-block-gatherpress-form-field">Name field</div>';
		$block         = array(
			'blockName' => 'gatherpress/form-field',
			'attrs'     => array(
				'metadata' => array(
					'gatherpressRsvpFormVisibility' => array( 'onSuccess' => 'hide' ),
				),
			),
		);

		$result = $instance->apply_visibility_attribute( $block_content, $block );
		$this->assertStringContainsString( 'data-gatherpress-rsvp-form-visibility', $result );
		$this->assertStringContainsString( '&quot;onSuccess&quot;:&quot;hide&quot;', $result );

		// Clean up filters.
		remove_all_filters( 'gatherpress_pre_get_http_input' );
	}

	/**
	 * Tests apply_visibility_attribute without success state.
	 *
	 * Verifies that blocks with gatherpressRsvpFormVisibility attribute respond correctly to default state.
	 *
	 * @since 0.33.0
	 * @covers ::apply_visibility_attribute
	 *
	 * @return void
	 */
	public function test_apply_visibility_attribute_without_success(): void {
		$instance = Rsvp_Form::get_instance();

		// Mock no success parameter using pre_ filter.
		add_filter(
			'gatherpress_pre_get_http_input',
			static function () {
				return null;
			}
		);

		// Test block that shows on success (not in success state).
		$block_content = '<div class="wp-block-group">Success message</div>';
		$block         = array(
			'blockName' => 'core/group',
			'attrs'     => array(
				'metadata' => array(
					'gatherpressRsvpFormVisibility' => array( 'onSuccess' => 'show' ),
				),
			),
		);

		$result = $instance->apply_visibility_attribute( $block_content, $block );
		$this->assertStringContainsString( 'data-gatherpress-rsvp-form-visibility', $result );
		$this->assertStringContainsString( '&quot;onSuccess&quot;:&quot;show&quot;', $result );

		// Test block that hides on success (not in success state).
		$block_content = '<div class="wp-block-gatherpress-form-field">Name field</div>';
		$block         = array(
			'blockName' => 'gatherpress/form-field',
			'attrs'     => array(
				'metadata' => array(
					'gatherpressRsvpFormVisibility' => array( 'onSuccess' => 'hide' ),
				),
			),
		);

		$result = $instance->apply_visibility_attribute( $block_content, $block );
		$this->assertStringContainsString( 'data-gatherpress-rsvp-form-visibility', $result );
		$this->assertStringContainsString( '&quot;onSuccess&quot;:&quot;hide&quot;', $result );

		// Clean up filters.
		remove_all_filters( 'gatherpress_pre_get_http_input' );
	}

	/**
	 * Tests process_custom_fields_for_form method with valid form submission.
	 *
	 * @covers ::process_custom_fields_for_form
	 */
	public function test_process_custom_fields_for_form_with_valid_submission(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Create an RSVP comment.
		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		// Set up form schema.
		$schemas = array(
			'form_0' => array(
				'fields' => array(
					'custom_text_field'  => array(
						'name' => 'custom_text_field',
						'type' => 'text',
					),
					'custom_email_field' => array(
						'name' => 'custom_email_field',
						'type' => 'email',
					),
				),
			),
		);
		add_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', $schemas );

		// Mock POST data using the test filter.
		$mock_post_data = array(
			'gatherpress_rsvp_form_schema_id' => 'form_0',
			'custom_text_field'               => 'C:\\Test Value',
			'custom_email_field'              => 'test@example.com',
			'author'                          => 'Built-in field', // Should be ignored.
		);

		$filter_callback = function ( $pre_value, $type, $var_name ) use ( $mock_post_data ) {
			if ( INPUT_POST === $type && isset( $mock_post_data[ $var_name ] ) ) {
				return $mock_post_data[ $var_name ];
			}
			return $pre_value;
		};

		add_filter( 'gatherpress_pre_get_http_input', $filter_callback, 10, 3 );

		$instance = Rsvp_Form::get_instance();
		$instance->process_custom_fields_for_form( $comment_id );

		// Check that custom fields were saved.
		$this->assertSame(
			'C:\\Test Value',
			get_comment_meta( $comment_id, 'gatherpress_custom_custom_text_field', true )
		);
		$this->assertEquals(
			'test@example.com',
			get_comment_meta( $comment_id, 'gatherpress_custom_custom_email_field', true )
		);

		// Check that built-in fields were not processed.
		$this->assertEquals( '', get_comment_meta( $comment_id, 'gatherpress_custom_author', true ) );

		// Clean up.
		remove_filter( 'gatherpress_pre_get_http_input', $filter_callback );
	}

	/**
	 * Tests that process_custom_fields_for_form persists an explicit "0" value.
	 *
	 * "0" is a falsy string, so the submit path must not drop it via empty().
	 *
	 * @since 0.36.0
	 * @covers ::process_custom_fields_for_form
	 */
	public function test_process_custom_fields_for_form_persists_zero_value(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Create an RSVP comment.
		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		// Set up form schema with a select field that allows "0".
		$schemas = array(
			'form_0' => array(
				'fields' => array(
					'custom_select_field' => array(
						'name'    => 'custom_select_field',
						'type'    => 'select',
						'options' => array( '0', '1' ),
					),
				),
			),
		);
		add_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', $schemas );

		// Mock POST data using the test filter.
		$mock_post_data = array(
			'gatherpress_rsvp_form_schema_id' => 'form_0',
			'custom_select_field'             => '0',
		);

		$filter_callback = function ( $pre_value, $type, $var_name ) use ( $mock_post_data ) {
			if ( INPUT_POST === $type && isset( $mock_post_data[ $var_name ] ) ) {
				return $mock_post_data[ $var_name ];
			}
			return $pre_value;
		};

		add_filter( 'gatherpress_pre_get_http_input', $filter_callback, 10, 3 );

		$instance = Rsvp_Form::get_instance();
		$instance->process_custom_fields_for_form( $comment_id );

		// The "0" value must be stored, not skipped as empty.
		$this->assertEquals(
			'0',
			get_comment_meta( $comment_id, 'gatherpress_custom_custom_select_field', true )
		);

		// Clean up.
		remove_filter( 'gatherpress_pre_get_http_input', $filter_callback );
	}

	/**
	 * Tests process_custom_fields_for_form method with no form schema ID.
	 *
	 * @covers ::process_custom_fields_for_form
	 */
	public function test_process_custom_fields_for_form_no_schema_id(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		// Mock POST data without form schema ID.
		$filter_callback = function ( $pre_value, $type, $var_name ) {
			if ( INPUT_POST === $type && 'custom_field' === $var_name ) {
				return 'Should not be processed';
			}
			return $pre_value;
		};

		add_filter( 'gatherpress_pre_get_http_input', $filter_callback, 10, 3 );

		$instance = Rsvp_Form::get_instance();
		$instance->process_custom_fields_for_form( $comment_id );

		// Should not create any custom field meta.
		$this->assertEquals( '', get_comment_meta( $comment_id, 'gatherpress_custom_custom_field', true ) );

		// Clean up.
		remove_filter( 'gatherpress_pre_get_http_input', $filter_callback );
	}

	/**
	 * Tests process_custom_fields_for_form method with invalid comment.
	 *
	 * @covers ::process_custom_fields_for_form
	 */
	public function test_process_custom_fields_for_form_invalid_comment(): void {
		// Create a regular comment (not RSVP type).
		$comment_id = $this->factory->comment->create(
			array(
				'comment_type' => '',
			)
		);

		$filter_callback = function ( $pre_value, $type, $var_name ) {
			if ( INPUT_POST === $type ) {
				if ( 'gatherpress_rsvp_form_schema_id' === $var_name ) {
					return 'form_0';
				}
				if ( 'custom_field' === $var_name ) {
					return 'Should not be processed';
				}
			}
			return $pre_value;
		};

		add_filter( 'gatherpress_pre_get_http_input', $filter_callback, 10, 3 );

		$instance = Rsvp_Form::get_instance();
		$instance->process_custom_fields_for_form( $comment_id );

		// Should not create any meta since it's not an RSVP comment.
		$this->assertEquals( '', get_comment_meta( $comment_id, 'gatherpress_custom_custom_field', true ) );

		// Clean up.
		remove_filter( 'gatherpress_pre_get_http_input', $filter_callback );
	}

	/**
	 * Tests process_custom_fields_for_form method with nonexistent comment.
	 *
	 * @covers ::process_custom_fields_for_form
	 */
	public function test_process_custom_fields_for_form_nonexistent_comment(): void {
		$filter_callback = function ( $pre_value, $type, $var_name ) {
			if ( INPUT_POST === $type ) {
				if ( 'gatherpress_rsvp_form_schema_id' === $var_name ) {
					return 'form_0';
				}
				if ( 'custom_field' === $var_name ) {
					return 'Should not be processed';
				}
			}
			return $pre_value;
		};

		add_filter( 'gatherpress_pre_get_http_input', $filter_callback, 10, 3 );

		$instance = Rsvp_Form::get_instance();

		// Should not throw errors with invalid comment ID.
		$instance->process_custom_fields_for_form( 99999 );

		// No exception should be thrown.
		$this->assertTrue( true );

		// Clean up.
		remove_filter( 'gatherpress_pre_get_http_input', $filter_callback );
	}

	/**
	 * Tests process_custom_fields_for_form method with no stored schema.
	 *
	 * @covers ::process_custom_fields_for_form
	 */
	public function test_process_custom_fields_for_form_no_stored_schema(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$filter_callback = function ( $pre_value, $type, $var_name ) {
			if ( INPUT_POST === $type ) {
				if ( 'gatherpress_rsvp_form_schema_id' === $var_name ) {
					return 'nonexistent_form';
				}
				if ( 'custom_field' === $var_name ) {
					return 'Should not be processed';
				}
			}
			return $pre_value;
		};

		add_filter( 'gatherpress_pre_get_http_input', $filter_callback, 10, 3 );

		$instance = Rsvp_Form::get_instance();
		$instance->process_custom_fields_for_form( $comment_id );

		// Should not create any meta since schema doesn't exist.
		$this->assertEquals( '', get_comment_meta( $comment_id, 'gatherpress_custom_custom_field', true ) );

		// Clean up.
		remove_filter( 'gatherpress_pre_get_http_input', $filter_callback );
	}

	/**
	 * Tests process_custom_fields_for_form method with empty field value.
	 *
	 * @covers ::process_custom_fields_for_form
	 */
	public function test_process_custom_fields_for_form_empty_field_value(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		// Set up form schema.
		$schemas = array(
			'form_0' => array(
				'fields' => array(
					'custom_field' => array(
						'name' => 'custom_field',
						'type' => 'text',
					),
				),
			),
		);
		add_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', $schemas );

		$filter_callback = function ( $pre_value, $type, $var_name ) {
			if ( INPUT_POST === $type ) {
				if ( 'gatherpress_rsvp_form_schema_id' === $var_name ) {
					return 'form_0';
				}
				if ( 'custom_field' === $var_name ) {
					return ''; // Empty value.
				}
			}
			return $pre_value;
		};

		add_filter( 'gatherpress_pre_get_http_input', $filter_callback, 10, 3 );

		$instance = Rsvp_Form::get_instance();
		$instance->process_custom_fields_for_form( $comment_id );

		// Should not create meta for empty field.
		$this->assertEquals( '', get_comment_meta( $comment_id, 'gatherpress_custom_custom_field', true ) );

		// Clean up.
		remove_filter( 'gatherpress_pre_get_http_input', $filter_callback );
	}

	/**
	 * Tests process_custom_fields_for_form method with field validation failure.
	 *
	 * @covers ::process_custom_fields_for_form
	 */
	public function test_process_custom_fields_for_form_validation_failure(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		// Set up form schema.
		$schemas = array(
			'form_0' => array(
				'fields' => array(
					'email_field' => array(
						'name' => 'email_field',
						'type' => 'email',
					),
				),
			),
		);
		add_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', $schemas );

		$filter_callback = function ( $pre_value, $type, $var_name ) {
			if ( INPUT_POST === $type ) {
				if ( 'gatherpress_rsvp_form_schema_id' === $var_name ) {
					return 'form_0';
				}
				if ( 'email_field' === $var_name ) {
					return 'invalid-email'; // Invalid email.
				}
			}
			return $pre_value;
		};

		add_filter( 'gatherpress_pre_get_http_input', $filter_callback, 10, 3 );

		$instance = Rsvp_Form::get_instance();
		$instance->process_custom_fields_for_form( $comment_id );

		// Should not save invalid email.
		$this->assertEquals( '', get_comment_meta( $comment_id, 'gatherpress_custom_email_field', true ) );

		// Clean up.
		remove_filter( 'gatherpress_pre_get_http_input', $filter_callback );
	}

	/**
	 * Tests the process_form_field_attributes method with guest count field.
	 *
	 * Verifies that the method correctly sets max attribute on guest count inputs
	 * based on the event's max guest limit setting.
	 *
	 * @since 0.33.0
	 * @covers ::process_form_field_attributes
	 *
	 * @return void
	 */
	public function test_process_form_field_attributes_sets_max_for_guest_field(): void {
		// Create an event with a max guest limit.
		$post_id = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		add_post_meta( $post_id, 'gatherpress_guest_limit', 5 );

		// Mock block content with guest count input field.
		$block_content = '<div class="wp-block-gatherpress-form-field">
			<label>Number of guests</label>
			<input type="number" name="gatherpress_rsvp_form_guests" min="0" placeholder="0">
		</div>';

		// Mock block data.
		$block = array(
			'attrs' => array(
				'postId' => $post_id,
			),
		);

		$instance = Rsvp_Form::get_instance();
		$result   = $instance->process_form_field_attributes( $block_content, $block );

		// Check that max attribute was set.
		$this->assertStringContainsString( 'max="5"', $result );
		$this->assertStringContainsString( 'name="gatherpress_rsvp_form_guests"', $result );
	}

	/**
	 * Tests the process_form_field_attributes method with no max limit set.
	 *
	 * Verifies that the method returns unmodified content when max guest limit
	 * meta is not set (returns empty).
	 *
	 * @since 0.33.0
	 * @covers ::process_form_field_attributes
	 *
	 * @return void
	 */
	public function test_process_form_field_attributes_skips_non_numeric_limit(): void {
		// A post whose type has no registered guest limit, so the meta reads as unset. An event's reads as the
		// site's default limit.
		$post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );

		// Mock block content with guest count input field.
		$block_content = '<div class="wp-block-gatherpress-form-field">
			<input type="number" name="gatherpress_rsvp_form_guests" min="0">
		</div>';

		// Mock block data.
		$block = array(
			'attrs' => array(
				'postId' => $post_id,
			),
		);

		$instance = Rsvp_Form::get_instance();
		$result   = $instance->process_form_field_attributes( $block_content, $block );

		// Check that content is unmodified (no max attribute added).
		$this->assertEquals( $block_content, $result );
		$this->assertStringNotContainsString( 'max=', $result );
	}

	/**
	 * Tests the process_form_field_attributes method with multiple guest inputs.
	 *
	 * Verifies that the method sets max attribute on all matching guest count inputs
	 * in the block content.
	 *
	 * @since 0.33.0
	 * @covers ::process_form_field_attributes
	 *
	 * @return void
	 */
	public function test_process_form_field_attributes_handles_multiple_guest_inputs(): void {
		// Create an event with a max guest limit.
		$post_id = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		add_post_meta( $post_id, 'gatherpress_guest_limit', 3 );

		// Mock block content with multiple guest count input fields.
		$block_content = '<div class="wp-block-gatherpress-form-field">
			<input type="number" name="gatherpress_rsvp_form_guests" min="0">
			<input type="hidden" name="other_field" value="test">
			<input type="number" name="gatherpress_rsvp_form_guests" min="0" placeholder="Additional guests">
		</div>';

		// Mock block data.
		$block = array(
			'attrs' => array(
				'postId' => $post_id,
			),
		);

		$instance = Rsvp_Form::get_instance();
		$result   = $instance->process_form_field_attributes( $block_content, $block );

		// Check that max attribute was set on both guest count inputs.
		$this->assertEquals( 2, substr_count( $result, 'max="3"' ) );
		$this->assertStringNotContainsString( 'name="other_field".*max=', $result );
	}

	/**
	 * Tests the process_form_field_attributes method with zero max guest limit.
	 *
	 * Verifies that the method sets max="0" when the event has zero guest limit.
	 *
	 * @since 0.33.0
	 * @covers ::process_form_field_attributes
	 *
	 * @return void
	 */
	public function test_process_form_field_attributes_handles_zero_limit(): void {
		// Create an event with zero max guest limit.
		$post_id = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		add_post_meta( $post_id, 'gatherpress_guest_limit', 0 );

		// Mock block content with guest count input field.
		$block_content = '<div class="wp-block-gatherpress-form-field">
			<input type="number" name="gatherpress_rsvp_form_guests">
		</div>';

		// Mock block data.
		$block = array(
			'attrs' => array(
				'postId' => $post_id,
			),
		);

		$instance = Rsvp_Form::get_instance();
		$result   = $instance->process_form_field_attributes( $block_content, $block );

		// Check that max attribute was set to 0.
		$this->assertStringContainsString( 'max="0"', $result );
	}

	/**
	 * Tests the process_form_field_attributes method with non-guest fields.
	 *
	 * Verifies that the method doesn't modify content with non-guest input fields.
	 *
	 * @since 0.33.0
	 * @covers ::process_form_field_attributes
	 *
	 * @return void
	 */
	public function test_process_form_field_attributes_ignores_non_guest_fields(): void {
		// Create an event with a max guest limit.
		$post_id = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		add_post_meta( $post_id, 'gatherpress_guest_limit', 5 );

		// Mock block content with non-guest input fields.
		$block_content = '<div class="wp-block-gatherpress-form-field">
			<input type="text" name="custom_field" placeholder="Name">
			<input type="email" name="email" placeholder="Email">
			<input type="checkbox" name="gatherpress_rsvp_form_anonymous" value="1">
		</div>';

		// Mock block data.
		$block = array(
			'attrs' => array(
				'postId' => $post_id,
			),
		);

		$instance = Rsvp_Form::get_instance();
		$result   = $instance->process_form_field_attributes( $block_content, $block );

		// Check that content is unmodified (no max attributes added).
		$this->assertEquals( $block_content, $result );
		$this->assertStringNotContainsString( 'max=', $result );
	}

	/**
	 * Tests the process_form_field_attributes method with no input fields.
	 *
	 * Verifies that the method returns unmodified content when there are no input fields.
	 *
	 * @since 0.33.0
	 * @covers ::process_form_field_attributes
	 *
	 * @return void
	 */
	public function test_process_form_field_attributes_with_no_input_fields(): void {
		// Create an event with a max guest limit.
		$post_id = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		add_post_meta( $post_id, 'gatherpress_guest_limit', 5 );

		// Mock block content with no input fields.
		$block_content = '<div class="wp-block-gatherpress-form-field">
			<p>This is just text content with no inputs.</p>
			<button type="submit">Submit</button>
		</div>';

		// Mock block data.
		$block = array(
			'attrs' => array(
				'postId' => $post_id,
			),
		);

		$instance = Rsvp_Form::get_instance();
		$result   = $instance->process_form_field_attributes( $block_content, $block );

		// Check that content is unmodified.
		$this->assertEquals( $block_content, $result );
	}

	/**
	 * Tests transform_block_content with non-event post type.
	 *
	 * @covers ::transform_block_content
	 */
	public function test_transform_block_content_non_event_post_type(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory->post->create(
			array(
				'post_type' => 'post', // Not an event.
			)
		);

		$block_content = '<div class="wp-block-gatherpress-rsvp-form">RSVP Form Content</div>';
		$block         = array(
			'blockName' => 'gatherpress/rsvp-form',
			'attrs'     => array(
				'postId' => $post_id,
			),
		);

		$result = $instance->transform_block_content( $block_content, $block );

		// Should return empty string for non-event posts.
		$this->assertEmpty( $result );
	}

	/**
	 * Tests transform_block_content with unpublished event.
	 *
	 * @covers ::transform_block_content
	 */
	public function test_transform_block_content_unpublished_event(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft', // Not published.
			)
		);

		$block_content = '<div class="wp-block-gatherpress-rsvp-form">RSVP Form Content</div>';
		$block         = array(
			'blockName' => 'gatherpress/rsvp-form',
			'attrs'     => array(
				'postId' => $post_id,
			),
		);

		$result = $instance->transform_block_content( $block_content, $block );

		// Should return empty string for unpublished events (when not in preview mode).
		$this->assertEmpty( $result );
	}

	/**
	 * Tests transform_block_content keeps a password-protected event's form behind its password.
	 *
	 * In a block template the RSVP Form block renders outside the post
	 * content, where the password form would otherwise hide it.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::transform_block_content
	 *
	 * @return void
	 */
	public function test_transform_block_content_password_protected_event(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory->post->create(
			array(
				'post_type'     => Event::POST_TYPE,
				'post_password' => 'secret',
			)
		);

		$block_content = '<div class="wp-block-gatherpress-rsvp-form">RSVP Form Content</div>';
		$block         = array(
			'blockName' => 'gatherpress/rsvp-form',
			'attrs'     => array(
				'postId' => $post_id,
			),
		);

		$this->assertSame(
			'',
			$instance->transform_block_content( $block_content, $block ),
			'A password-protected event should keep its RSVP form from a viewer without the password.'
		);

		require_once ABSPATH . WPINC . '/class-phpass.php';

		// The cookie WordPress sets once a viewer enters the post password.
		$_COOKIE[ 'wp-postpass_' . COOKIEHASH ] = ( new PasswordHash( 8, true ) )->HashPassword( 'secret' );

		$result = $instance->transform_block_content( $block_content, $block );

		unset( $_COOKIE[ 'wp-postpass_' . COOKIEHASH ] );

		$this->assertStringStartsWith(
			'<form',
			$result,
			'A password-protected event should show its RSVP form to a viewer with the password.'
		);
	}

	/**
	 * Tests transform_block_content with past event.
	 *
	 * @covers ::transform_block_content
	 */
	public function test_transform_block_content_past_event(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$event    = new Event( $post_id );

		// Set event to be in the past.
		$start = new \DateTime( 'now' );
		$end   = new \DateTime( 'now' );
		$start->modify( '-3 hours' );
		$end->modify( '-1 hours' );

		$params = array(
			'datetime_start' => $start->format( Event::DATETIME_FORMAT ),
			'datetime_end'   => $end->format( Event::DATETIME_FORMAT ),
		);
		$event->save_datetimes( $params );

		$block_content = '<div class="wp-block-gatherpress-rsvp-form">RSVP Form Content</div>';
		$block         = array(
			'blockName' => 'gatherpress/rsvp-form',
			'attrs'     => array(
				'postId' => $post_id,
			),
		);

		$result = $instance->transform_block_content( $block_content, $block );

		// Should include past event data attribute.
		$this->assertStringContainsString( 'data-gatherpress-event-state="past"', $result );
	}

	/**
	 * Tests transform_block_content with canceled event.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::transform_block_content
	 * @covers ::get_canceled_notice
	 */
	public function test_transform_block_content_canceled_event(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		( new Event_Status( $post_id ) )->set( 'canceled' );

		$block_content = '<div class="wp-block-gatherpress-rsvp-form">RSVP Form Content</div>';
		$block         = array(
			'blockName'   => 'gatherpress/rsvp-form',
			'attrs'       => array(
				'postId' => $post_id,
			),
			'innerBlocks' => array(),
		);

		$result = $instance->transform_block_content( $block_content, $block );

		$this->assertStringContainsString( 'data-gatherpress-event-state="canceled"', $result );
		$this->assertStringContainsString(
			'>Registration for this event is closed because the event has been canceled.</p>',
			$result,
			'A form saved without a canceled notice gets the default one.'
		);

		$block['innerBlocks'] = array(
			array(
				'blockName'   => 'core/group',
				'attrs'       => array(),
				'innerBlocks' => array(
					array(
						'blockName'   => 'core/paragraph',
						'attrs'       => array(
							'metadata' => array(
								'gatherpressRsvpFormVisibility' => array( 'whenCanceled' => 'show' ),
							),
						),
						'innerBlocks' => array(),
					),
				),
			),
		);

		$result = $instance->transform_block_content( $block_content, $block );

		$this->assertStringNotContainsString(
			'Registration for this event is closed because the event has been canceled.',
			$result,
			'A form with its own canceled notice gets no default one.'
		);
	}

	/**
	 * Tests that a block inside a canceled event's form follows the canceled rules.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::apply_visibility_attribute
	 * @covers ::handle_form_visibility
	 *
	 * @return void
	 */
	public function test_visibility_for_a_canceled_event(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		( new Event_Status( $post_id ) )->set( 'canceled' );

		$result = $instance->apply_visibility_attribute(
			'<div class="notice">Canceled</div>',
			array(
				'attrs' => array(
					'postId'   => $post_id,
					'metadata' => array(
						'gatherpressRsvpFormVisibility' => array( 'whenPast' => 'hide' ),
					),
				),
			)
		);

		$this->assertStringContainsString( 'data-gatherpress-event-state="canceled"', $result );
		$this->assertStringContainsString( 'display: none;', $result );

		$html   = '<form data-gatherpress-event-state="canceled">'
			. '<div data-gatherpress-rsvp-form-visibility=\'{"whenCanceled":"show"}\'>Notice</div>'
			. '<div data-gatherpress-rsvp-form-visibility=\'{"onSuccess":"hide"}\'>Field</div>'
			. '</form>';
		$result = Utility::invoke_hidden_method( $instance, 'handle_form_visibility', array( $html, false ) );

		$this->assertMatchesRegularExpression( '/<div aria-hidden="false"[^>]*>Notice/', $result );
		$this->assertMatchesRegularExpression( '/<div aria-hidden="true" style="display: none;"[^>]*>Field/', $result );
	}

	/**
	 * Tests save_form_schema with autosave.
	 *
	 * @covers ::save_form_schema
	 */
	public function test_save_form_schema_autosave(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Create autosave using WordPress autosave mechanism.
		$_POST['wp_autosave'] = array(
			'post_ID'      => $post_id,
			'post_content' => '<!-- wp:gatherpress/rsvp-form --><div></div><!-- /wp:gatherpress/rsvp-form -->',
		);

		$autosave_id = wp_create_post_autosave(
			array(
				'post_ID'      => $post_id,
				'post_content' => '<!-- wp:gatherpress/rsvp-form --><div></div><!-- /wp:gatherpress/rsvp-form -->',
			)
		);

		if ( is_int( $autosave_id ) ) {
			// Should not process autosaves.
			$instance->save_form_schema( $autosave_id );

			// Check that no schema was created for autosave.
			$schemas = get_post_meta( $autosave_id, 'gatherpress_rsvp_form_schemas', true );
			$this->assertEmpty( $schemas );
		} else {
			// Autosave wasn't created, just verify wp_is_post_autosave works.
			$this->assertTrue( true );
		}

		unset( $_POST['wp_autosave'] );
	}

	/**
	 * Tests save_form_schema with revision.
	 *
	 * @covers ::save_form_schema
	 */
	public function test_save_form_schema_revision(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Create a revision.
		$revision_id = wp_save_post_revision( $post_id );

		if ( $revision_id ) {
			// Should not process revisions.
			$instance->save_form_schema( $revision_id );

			// Check that no schema was created for revision.
			$schemas = get_post_meta( $revision_id, 'gatherpress_rsvp_form_schemas', true );
			$this->assertEmpty( $schemas );
		} else {
			// If revision wasn't created, just verify the test ran.
			$this->assertTrue( true );
		}
	}

	/**
	 * Tests extract_form_fields with select field type.
	 *
	 * @covers ::save_form_schema
	 * @covers ::extract_form_schemas_from_blocks
	 * @covers ::extract_form_fields_from_inner_blocks
	 */
	public function test_extract_form_fields_select_type(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory->post->create(
			array(
				'post_type'    => Event::POST_TYPE,
				'post_content' => '<!-- wp:gatherpress/rsvp-form -->
					<div class="wp-block-gatherpress-rsvp-form">
						<!-- wp:gatherpress/form-field '
					. '{"fieldName":"select_field","fieldType":"select",'
					. '"radioOptions":[{"label":"Option 1","value":"option-1"},'
					. '{"label":"Option 2","value":"option-2"},{"label":"Option 3",'
					. '"value":"option-3"}]} -->
						<div class="wp-block-gatherpress-form-field"></div>
						<!-- /wp:gatherpress/form-field -->
					</div>
					<!-- /wp:gatherpress/rsvp-form -->',
			)
		);

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$instance->save_form_schema( $post_id );

		$schemas = get_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', true );

		$this->assertArrayHasKey( 'select_field', $schemas['form_0']['fields'] );
		$this->assertEquals( 'select', $schemas['form_0']['fields']['select_field']['type'] );
		$this->assertEquals(
			array( 'option-1', 'option-2', 'option-3' ),
			$schemas['form_0']['fields']['select_field']['options']
		);
	}

	/**
	 * Tests sanitized options from current and legacy field attributes.
	 *
	 * @since 0.36.0
	 * @covers ::get_field_options
	 */
	public function test_get_field_options(): void {
		$instance = Rsvp_Form::get_instance();

		$radio_options = Utility::invoke_hidden_method(
			$instance,
			'get_field_options',
			array(
				array(
					'radioOptions' => array(
						array(
							'label' => 'Small',
							'value' => 'small',
						),
						array(
							'label' => 'Large',
							'value' => 'large',
						),
					),
				),
			)
		);

		$legacy_options = Utility::invoke_hidden_method(
			$instance,
			'get_field_options',
			array( array( 'options' => array( ' First ', 'Second' ) ) )
		);

		$this->assertSame( array( 'small', 'large' ), $radio_options );
		$this->assertSame( array( 'First', 'Second' ), $legacy_options );

		$string_options = Utility::invoke_hidden_method(
			$instance,
			'get_field_options',
			array(
				array(
					'radioOptions' => array(
						'Keep Me',
						array(
							'label' => 'Object',
							'value' => 'object',
						),
					),
				),
			)
		);

		$this->assertSame( array( 'Keep Me', 'object' ), $string_options );

		$fallback_options = Utility::invoke_hidden_method(
			$instance,
			'get_field_options',
			array(
				array(
					'radioOptions' => array(
						array(
							'label' => 'No value',
							'value' => '',
						),
						array(
							'label' => 'Zero',
							'value' => '0',
						),
					),
				),
			)
		);

		$this->assertSame( array( 'No value', '0' ), $fallback_options );
	}

	/**
	 * Tests extract_form_fields with textarea field type.
	 *
	 * @covers ::save_form_schema
	 * @covers ::extract_form_fields_from_inner_blocks
	 */
	public function test_extract_form_fields_textarea_type(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory->post->create(
			array(
				'post_type'    => Event::POST_TYPE,
				'post_content' => '<!-- wp:gatherpress/rsvp-form -->
					<div class="wp-block-gatherpress-rsvp-form">
						<!-- wp:gatherpress/form-field '
					. '{"fieldName":"message_field","fieldType":"textarea","maxLength":500} -->
						<div class="wp-block-gatherpress-form-field"></div>
						<!-- /wp:gatherpress/form-field -->
					</div>
					<!-- /wp:gatherpress/rsvp-form -->',
			)
		);

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$instance->save_form_schema( $post_id );

		$schemas = get_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', true );

		$this->assertArrayHasKey( 'message_field', $schemas['form_0']['fields'] );
		$this->assertEquals( 'textarea', $schemas['form_0']['fields']['message_field']['type'] );
		$this->assertEquals( 500, $schemas['form_0']['fields']['message_field']['max_length'] );
	}

	/**
	 * Tests determine_visibility with whenPast set.
	 *
	 * @covers ::apply_visibility_attribute
	 */
	public function test_determine_visibility_with_when_past(): void {
		$instance = Rsvp_Form::get_instance();
		$post     = $this->mock->post()->get();
		$post_id  = $post->ID;

		// Set global post.
		$this->go_to( get_permalink( $post_id ) );

		$block_content = '<div class="wp-block-paragraph">Content</div>';
		$block         = array(
			'blockName' => 'core/paragraph',
			'attrs'     => array(
				'metadata' => array(
					'gatherpressRsvpFormVisibility' => array( 'whenPast' => 'show' ),
				),
			),
		);

		$result = $instance->apply_visibility_attribute( $block_content, $block );

		// Should include visibility data attribute.
		$this->assertStringContainsString( 'data-gatherpress-rsvp-form-visibility', $result );
		$this->assertStringContainsString( 'whenPast', $result );
	}

	/**
	 * Tests get_post_id_from_context without postId attribute.
	 *
	 * @covers ::get_post_id_from_context
	 * @covers ::apply_visibility_attribute
	 */
	public function test_get_post_id_from_context_fallback(): void {
		$instance = Rsvp_Form::get_instance();
		$post     = $this->mock->post()->get();

		// Set global post.
		$this->go_to( get_permalink( $post->ID ) );

		$block_content = '<div class="wp-block-paragraph">Content</div>';
		$block         = array(
			'blockName' => 'core/paragraph',
			'attrs'     => array(
				'metadata' => array(
					'gatherpressRsvpFormVisibility' => array( 'onSuccess' => 'show' ),
				),
			),
		);

		// Should use global post ID.
		$result = $instance->apply_visibility_attribute( $block_content, $block );

		$this->assertStringContainsString( 'data-gatherpress-rsvp-form-visibility', $result );
	}

	/**
	 * Tests apply_visibility_attribute with empty block content.
	 *
	 * @covers ::apply_visibility_attribute
	 */
	public function test_apply_visibility_attribute_empty_content(): void {
		$instance = Rsvp_Form::get_instance();

		$block_content = '';
		$block         = array(
			'blockName' => 'core/paragraph',
			'attrs'     => array(
				'metadata' => array(
					'gatherpressRsvpFormVisibility' => array( 'onSuccess' => 'show' ),
				),
			),
		);

		$result = $instance->apply_visibility_attribute( $block_content, $block );

		// Should return empty string unchanged.
		$this->assertEmpty( $result );
	}

	/**
	 * Tests save_form_schema with empty post content.
	 *
	 * @covers ::save_form_schema
	 */
	public function test_save_form_schema_empty_content(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory->post->create(
			array(
				'post_type'    => Event::POST_TYPE,
				'post_content' => '', // Empty content.
			)
		);

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$instance->save_form_schema( $post_id );

		// Should not create schemas for empty content.
		$schemas = get_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', true );
		$this->assertEmpty( $schemas );
	}

	/**
	 * Tests extract_form_fields with nested form fields.
	 *
	 * @covers ::save_form_schema
	 * @covers ::extract_form_fields_from_inner_blocks
	 */
	public function test_extract_form_fields_nested_blocks(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory->post->create(
			array(
				'post_type'    => Event::POST_TYPE,
				'post_content' => '<!-- wp:gatherpress/rsvp-form -->
					<div class="wp-block-gatherpress-rsvp-form">
						<!-- wp:group -->
						<div class="wp-block-group">
							<!-- wp:gatherpress/form-field {"fieldName":"nested_field","fieldType":"text"} -->
							<div class="wp-block-gatherpress-form-field"></div>
							<!-- /wp:gatherpress/form-field -->
						</div>
						<!-- /wp:group -->
					</div>
					<!-- /wp:gatherpress/rsvp-form -->',
			)
		);

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$instance->save_form_schema( $post_id );

		$schemas = get_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', true );

		// Should find nested field.
		$this->assertArrayHasKey( 'nested_field', $schemas['form_0']['fields'] );
	}

	/**
	 * Tests extract_form_fields with radio field type.
	 *
	 * @covers ::save_form_schema
	 * @covers ::extract_form_fields_from_inner_blocks
	 */
	public function test_extract_form_fields_radio_type(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory->post->create(
			array(
				'post_type'    => Event::POST_TYPE,
				'post_content' => '<!-- wp:gatherpress/rsvp-form -->
					<div class="wp-block-gatherpress-rsvp-form">
						<!-- wp:gatherpress/form-field '
					. '{"fieldName":"radio_field","fieldType":"radio",'
					. '"radioOptions":[{"label":"Yes","value":"yes"},'
					. '{"label":"No","value":"no"},{"label":"Maybe","value":"maybe"}]} -->
						<div class="wp-block-gatherpress-form-field"></div>
						<!-- /wp:gatherpress/form-field -->
					</div>
					<!-- /wp:gatherpress/rsvp-form -->',
			)
		);

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$instance->save_form_schema( $post_id );

		$schemas = get_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', true );

		$this->assertArrayHasKey( 'radio_field', $schemas['form_0']['fields'] );
		$this->assertEquals( 'radio', $schemas['form_0']['fields']['radio_field']['type'] );
		$this->assertEquals( array( 'yes', 'no', 'maybe' ), $schemas['form_0']['fields']['radio_field']['options'] );
	}

	/**
	 * Tests extract_form_fields with email field type validation.
	 *
	 * @covers ::save_form_schema
	 * @covers ::extract_form_fields_from_inner_blocks
	 */
	public function test_extract_form_fields_email_validation(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory->post->create(
			array(
				'post_type'    => Event::POST_TYPE,
				'post_content' => '<!-- wp:gatherpress/rsvp-form -->
					<div class="wp-block-gatherpress-rsvp-form">
						<!-- wp:gatherpress/form-field {"fieldName":"email_field","fieldType":"email"} -->
						<div class="wp-block-gatherpress-form-field"></div>
						<!-- /wp:gatherpress/form-field -->
					</div>
					<!-- /wp:gatherpress/rsvp-form -->',
			)
		);

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$instance->save_form_schema( $post_id );

		$schemas = get_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', true );

		$this->assertArrayHasKey( 'email_field', $schemas['form_0']['fields'] );
		$this->assertEquals( 'email', $schemas['form_0']['fields']['email_field']['type'] );
		$this->assertEquals( 'email', $schemas['form_0']['fields']['email_field']['validation'] );
	}

	/**
	 * Tests transform_block_content returns empty when event object creation fails.
	 *
	 * @covers ::transform_block_content
	 * @return void
	 */
	public function test_transform_block_content_invalid_event_object(): void {
		$instance = Rsvp_Form::get_instance();

		// Create a regular post (not an event) to trigger event object creation failure.
		$post_id = $this->factory->post->create(
			array(
				'post_type'   => 'post',
				'post_status' => 'publish',
			)
		);

		$block = array(
			'blockName' => 'gatherpress/rsvp-form',
			'attrs'     => array(
				'postId' => $post_id,
			),
		);

		$result = $instance->transform_block_content( '<div class="wp-block-gatherpress-rsvp-form"></div>', $block );

		$this->assertSame(
			'',
			$result,
			'Failed to assert transform_block_content returns empty string for invalid event object.'
		);
	}

	/**
	 * Tests apply_visibility_attribute with past event and postId attribute.
	 *
	 * @covers ::apply_visibility_attribute
	 * @covers ::get_post_id_from_context
	 * @return void
	 */
	public function test_apply_visibility_attribute_past_event_with_post_id(): void {
		$instance = Rsvp_Form::get_instance();

		// Create a past event.
		$post_id = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$event   = new Event( $post_id );

		$start = new \DateTime( 'now' );
		$end   = new \DateTime( 'now' );
		$start->modify( '-3 hours' );
		$end->modify( '-1 hours' );

		$params = array(
			'datetime_start' => $start->format( Event::DATETIME_FORMAT ),
			'datetime_end'   => $end->format( Event::DATETIME_FORMAT ),
		);
		$event->save_datetimes( $params );

		$block_content = '<div class="wp-block-paragraph">Content</div>';
		$block         = array(
			'blockName' => 'core/paragraph',
			'attrs'     => array(
				'postId'   => $post_id,
				'metadata' => array(
					'gatherpressRsvpFormVisibility' => array( 'whenPast' => 'show' ),
				),
			),
		);

		$result = $instance->apply_visibility_attribute( $block_content, $block );

		$this->assertStringContainsString(
			'data-gatherpress-event-state="past"',
			$result,
			'Failed to assert past event state attribute is set.'
		);
		$this->assertStringContainsString(
			'data-gatherpress-rsvp-form-visibility',
			$result,
			'Failed to assert visibility attribute is set.'
		);
	}

	/**
	 * Tests apply_visibility_attribute returns unchanged content when tag processor fails.
	 *
	 * Covers: return $block_content;
	 *
	 * @covers ::apply_visibility_attribute
	 */
	public function test_apply_visibility_attribute_no_tag_found(): void {
		$instance = Rsvp_Form::get_instance();

		// Malformed HTML that has no valid tag for the processor to find.
		$block_content = 'Plain text with no tags';
		$block         = array(
			'blockName' => 'core/paragraph',
			'attrs'     => array(
				'metadata' => array(
					'gatherpressRsvpFormVisibility' => array( 'onSuccess' => 'show' ),
				),
			),
		);

		$result = $instance->apply_visibility_attribute( $block_content, $block );

		$this->assertEquals( $block_content, $result, 'Should return unchanged content when no valid tag found' );
	}

	/**
	 * Tests apply_visibility_rule private method.
	 *
	 * @covers ::apply_visibility_rule
	 */
	public function test_apply_visibility_rule(): void {
		$instance = Rsvp_Form::get_instance();

		// Test with show visibility.
		$html = '<div class="test-block">Content</div>';
		$tag  = new WP_HTML_Tag_Processor( $html );
		$tag->next_tag();

		Utility::invoke_hidden_method(
			$instance,
			'apply_visibility_rule',
			array(
				$tag,
				'{"onSuccess":"show"}',
				true, // is_success.
			)
		);

		$result = $tag->get_updated_html();

		$this->assertStringContainsString( 'aria-hidden="false"', $result );
		$this->assertStringContainsString( 'aria-live="polite"', $result );
		$this->assertStringContainsString( 'role="status"', $result );

		// Test with hide visibility.
		$html = '<div class="test-block">Content</div>';
		$tag  = new WP_HTML_Tag_Processor( $html );
		$tag->next_tag();

		Utility::invoke_hidden_method(
			$instance,
			'apply_visibility_rule',
			array(
				$tag,
				'{"onSuccess":"hide"}',
				true, // is_success.
			)
		);

		$result = $tag->get_updated_html();

		$this->assertStringContainsString( 'display: none;', $result );
		$this->assertStringContainsString( 'aria-hidden="true"', $result );
	}

	/**
	 * Tests extract_form_schemas_from_blocks with nested RSVP forms.
	 *
	 * Covers: nested schema prefixing.
	 *
	 * @covers ::save_form_schema
	 * @covers ::extract_form_schemas_from_blocks
	 */
	public function test_extract_form_schemas_nested_forms(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory->post->create(
			array(
				'post_type'    => Event::POST_TYPE,
				'post_content' => '<!-- wp:group -->
					<div class="wp-block-group">
						<!-- wp:gatherpress/rsvp-form -->
						<div class="wp-block-gatherpress-rsvp-form">
							<!-- wp:gatherpress/form-field {"fieldName":"nested_field","fieldType":"text"} -->
							<div class="wp-block-gatherpress-form-field"></div>
							<!-- /wp:gatherpress/form-field -->
						</div>
						<!-- /wp:gatherpress/rsvp-form -->
					</div>
					<!-- /wp:group -->',
			)
		);

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$instance->save_form_schema( $post_id );

		$schemas = get_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', true );

		$this->assertIsArray( $schemas );
		$this->assertNotEmpty( $schemas );

		// Should have a prefixed form ID for nested form.
		$has_prefixed_key = false;
		foreach ( array_keys( $schemas ) as $key ) {
			if ( str_contains( $key, '_form_' ) ) {
				$has_prefixed_key = true;
				break;
			}
		}

		$this->assertTrue( $has_prefixed_key, 'Nested forms should have prefixed form IDs' );
	}

	/**
	 * Tests get_form_schema_id with no post content.
	 *
	 * Covers: return 'form_0'; // Fallback.
	 *
	 * @covers ::get_form_schema_id
	 */
	public function test_get_form_schema_id_no_content(): void {
		$instance = Rsvp_Form::get_instance();

		// Create post with empty content.
		$post_id = $this->factory->post->create(
			array(
				'post_type'    => Event::POST_TYPE,
				'post_content' => '',
			)
		);

		$block = array(
			'blockName' => 'gatherpress/rsvp-form',
		);

		$result = Utility::invoke_hidden_method(
			$instance,
			'get_form_schema_id',
			array( $post_id, $block )
		);

		$this->assertEquals( 'form_0', $result, 'Should return form_0 as fallback when no content' );
	}

	/**
	 * Tests find_form_schema_id_in_blocks private method.
	 *
	 * @covers ::find_form_schema_id_in_blocks
	 */
	public function test_find_form_schema_id_in_blocks(): void {
		$instance = Rsvp_Form::get_instance();

		$blocks = array(
			array(
				'blockName' => 'core/paragraph',
				'innerHTML' => '<p>Some content</p>',
			),
			array(
				'blockName'   => 'gatherpress/rsvp-form',
				'innerHTML'   => '<div class="form1"></div>',
				'innerBlocks' => array(),
			),
			array(
				'blockName'   => 'gatherpress/rsvp-form',
				'innerHTML'   => '<div class="form2"></div>',
				'innerBlocks' => array(),
			),
		);

		$target_block = array(
			'blockName'   => 'gatherpress/rsvp-form',
			'innerHTML'   => '<div class="form2"></div>',
			'innerBlocks' => array(),
		);

		$result = Utility::invoke_hidden_method(
			$instance,
			'find_form_schema_id_in_blocks',
			array( $blocks, $target_block )
		);

		$this->assertSame( 'form_2', $result, 'Should find the second form at index 2' );
	}

	/**
	 * Tests find_form_schema_id_in_blocks with nested blocks.
	 *
	 * @covers ::find_form_schema_id_in_blocks
	 */
	public function test_find_form_schema_id_in_blocks_nested(): void {
		$instance = Rsvp_Form::get_instance();

		$target_block = array(
			'blockName'   => 'gatherpress/rsvp-form',
			'innerHTML'   => '<div class="nested-form"></div>',
			'innerBlocks' => array(),
		);

		$blocks = array(
			array(
				'blockName' => 'core/paragraph',
				'innerHTML' => '<p>Some content</p>',
			),
			array(
				'blockName'   => 'core/group',
				'innerHTML'   => '<div></div>',
				'innerBlocks' => array(
					$target_block,
				),
			),
		);

		$result = Utility::invoke_hidden_method(
			$instance,
			'find_form_schema_id_in_blocks',
			array( $blocks, $target_block )
		);

		// Found at index 0 inside the block at index 1, prefixed the way the saved schema is.
		$this->assertSame( '1_form_0', $result, 'Should find the nested form with a parent-prefixed ID' );
	}

	/**
	 * Tests find_form_schema_id_in_blocks returns null when block not found.
	 *
	 * @covers ::find_form_schema_id_in_blocks
	 */
	public function test_find_form_schema_id_in_blocks_not_found(): void {
		$instance = Rsvp_Form::get_instance();

		$blocks = array(
			array(
				'blockName' => 'core/paragraph',
				'innerHTML' => '<p>Some content</p>',
			),
		);

		$target_block = array(
			'blockName'   => 'gatherpress/rsvp-form',
			'innerHTML'   => '<div class="nonexistent"></div>',
			'innerBlocks' => array(),
		);

		$result = Utility::invoke_hidden_method(
			$instance,
			'find_form_schema_id_in_blocks',
			array( $blocks, $target_block )
		);

		$this->assertNull( $result, 'Should return null when block not found' );
	}

	/**
	 * Tests blocks_match private method.
	 *
	 * @covers ::blocks_match
	 */
	public function test_blocks_match(): void {
		$instance = Rsvp_Form::get_instance();

		$block1 = array(
			'innerHTML' => '<div class="matching-content">Test</div>',
		);

		$block2 = array(
			'innerHTML' => '<div class="matching-content">Test</div>',
		);

		$block3 = array(
			'innerHTML' => '<div class="different-content">Test</div>',
		);

		$result = Utility::invoke_hidden_method(
			$instance,
			'blocks_match',
			array( $block1, $block2 )
		);

		$this->assertTrue( $result, 'Blocks with same innerHTML should match' );

		$result = Utility::invoke_hidden_method(
			$instance,
			'blocks_match',
			array( $block1, $block3 )
		);

		$this->assertFalse( $result, 'Blocks with different innerHTML should not match' );
	}

	/**
	 * Tests blocks_match with empty innerHTML.
	 *
	 * @covers ::blocks_match
	 */
	public function test_blocks_match_empty(): void {
		$instance = Rsvp_Form::get_instance();

		$block1 = array();
		$block2 = array();

		$result = Utility::invoke_hidden_method(
			$instance,
			'blocks_match',
			array( $block1, $block2 )
		);

		$this->assertTrue( $result, 'Blocks with no innerHTML should match (both empty strings)' );
	}

	/**
	 * Tests process_custom_fields_for_form with no fields in schema.
	 *
	 * Covers: return;
	 *
	 * @covers ::process_custom_fields_for_form
	 */
	public function test_process_custom_fields_for_form_no_fields(): void {
		$instance = Rsvp_Form::get_instance();

		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => \GatherPress\Core\Rsvp::COMMENT_TYPE,
			)
		);

		// Set up schema with no fields.
		$schemas = array(
			'form_0' => array(
				'fields' => array(), // Empty fields array.
			),
		);
		add_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', $schemas );

		$filter_callback = function ( $pre_value, $type, $var_name ) {
			if ( INPUT_POST === $type && 'gatherpress_rsvp_form_schema_id' === $var_name ) {
				return 'form_0';
			}
			return $pre_value;
		};

		add_filter( 'gatherpress_pre_get_http_input', $filter_callback, 10, 3 );

		// Should not throw errors with empty fields.
		$instance->process_custom_fields_for_form( $comment_id );

		$this->assertTrue( true, 'Should handle empty fields array without errors' );

		remove_filter( 'gatherpress_pre_get_http_input', $filter_callback );
	}

	/**
	 * Tests process_custom_fields_for_form skips built-in fields.
	 *
	 * Covers: continue;
	 *
	 * @covers ::process_custom_fields_for_form
	 */
	public function test_process_custom_fields_for_form_skips_built_in_fields(): void {
		$instance = Rsvp_Form::get_instance();

		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => \GatherPress\Core\Rsvp::COMMENT_TYPE,
			)
		);

		// Set up schema with built-in fields and a custom field.
		$schemas = array(
			'form_0' => array(
				'fields' => array(
					'author'                           => array(
						'name' => 'author',
						'type' => 'text',
					),
					'email'                            => array(
						'name' => 'email',
						'type' => 'email',
					),
					'gatherpress_rsvp_form_guests'     => array(
						'name' => 'gatherpress_rsvp_form_guests',
						'type' => 'number',
					),
					'gatherpress_rsvp_form_anonymous'  => array(
						'name' => 'gatherpress_rsvp_form_anonymous',
						'type' => 'checkbox',
					),
					'gatherpress_event_updates_opt_in' => array(
						'name' => 'gatherpress_event_updates_opt_in',
						'type' => 'checkbox',
					),
					'my_custom_field'                  => array(
						'name' => 'my_custom_field',
						'type' => 'text',
					),
				),
			),
		);
		add_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', $schemas );

		$filter_callback = function ( $pre_value, $type, $var_name ) {
			if ( INPUT_POST === $type ) {
				if ( 'gatherpress_rsvp_form_schema_id' === $var_name ) {
					return 'form_0';
				}
				// Return values for built-in fields.
				if ( 'author' === $var_name ) {
					return 'Test Author';
				}
				if ( 'email' === $var_name ) {
					return 'test@example.com';
				}
				if ( 'gatherpress_rsvp_form_guests' === $var_name ) {
					return '2';
				}
				if ( 'gatherpress_rsvp_form_anonymous' === $var_name ) {
					return '1';
				}
				if ( 'gatherpress_event_updates_opt_in' === $var_name ) {
					return '1';
				}
				if ( 'my_custom_field' === $var_name ) {
					return 'Custom Value';
				}
			}
			return $pre_value;
		};

		add_filter( 'gatherpress_pre_get_http_input', $filter_callback, 10, 3 );

		$instance->process_custom_fields_for_form( $comment_id );

		// Verify all built-in fields were NOT saved with gatherpress_custom_ prefix.
		$this->assertEmpty(
			get_comment_meta( $comment_id, 'gatherpress_custom_author', true ),
			'Built-in field "author" should not be saved as custom field'
		);
		$this->assertEmpty(
			get_comment_meta( $comment_id, 'gatherpress_custom_email', true ),
			'Built-in field "email" should not be saved as custom field'
		);
		$this->assertEmpty(
			get_comment_meta( $comment_id, 'gatherpress_custom_gatherpress_rsvp_form_guests', true ),
			'Built-in field "gatherpress_rsvp_form_guests" should not be saved as custom field'
		);
		$this->assertEmpty(
			get_comment_meta( $comment_id, 'gatherpress_custom_gatherpress_rsvp_form_anonymous', true ),
			'Built-in field "gatherpress_rsvp_form_anonymous" should not be saved as custom field'
		);
		$this->assertEmpty(
			get_comment_meta( $comment_id, 'gatherpress_custom_gatherpress_event_updates_opt_in', true ),
			'Built-in field "gatherpress_event_updates_opt_in" should not be saved as custom field'
		);

		// Verify custom field IS saved with gatherpress_custom_ prefix.
		$this->assertEquals(
			'Custom Value',
			get_comment_meta( $comment_id, 'gatherpress_custom_my_custom_field', true ),
			'Custom field should be saved with custom prefix'
		);

		remove_filter( 'gatherpress_pre_get_http_input', $filter_callback );
	}

	/**
	 * Tests apply_visibility_rule with null visibility rule.
	 *
	 * Covers: Early return when ! $visibility_rule.
	 *
	 * @covers ::apply_visibility_rule
	 * @return void
	 */
	public function test_apply_visibility_rule_null_rule(): void {
		$instance = Rsvp_Form::get_instance();

		$html = '<div class="test">Content</div>';
		$tag  = new WP_HTML_Tag_Processor( $html );
		$tag->next_tag();

		// Call apply_visibility_rule with null visibility_rule.
		Utility::invoke_hidden_method(
			$instance,
			'apply_visibility_rule',
			array( $tag, null, false )
		);

		// Tag should remain unchanged.
		$this->assertNull(
			$tag->get_attribute( 'style' ),
			'Should not add style attribute when visibility_rule is null.'
		);
		$this->assertNull(
			$tag->get_attribute( 'aria-hidden' ),
			'Should not add aria-hidden when visibility_rule is null.'
		);
	}

	/**
	 * Tests that transform_block_content returns empty string when per-event RSVP is disabled.
	 *
	 * @covers ::transform_block_content
	 *
	 * @return void
	 */
	public function test_transform_block_content_rsvp_disabled_per_event(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);

		Settings::get_instance()->set( 'rsvp_mode', 'per_event_enabled' );
		update_post_meta( $post_id, 'gatherpress_enable_rsvp', 0 );

		$block_content = '<div class="wp-block-gatherpress-rsvp-form">RSVP Form Content</div>';
		$block         = array(
			'blockName' => 'gatherpress/rsvp-form',
			'attrs'     => array( 'postId' => $post_id ),
		);

		$result = $instance->transform_block_content( $block_content, $block );

		$this->assertSame( '', $result, 'Should return empty string when per-event RSVP is disabled.' );

		delete_post_meta( $post_id, 'gatherpress_enable_rsvp' );
		Settings::get_instance()->set( 'rsvp_mode', 'enabled' );
	}

	/**
	 * Tests that transform_block_content returns empty string when open RSVP is disabled sitewide.
	 *
	 * @covers ::transform_block_content
	 *
	 * @return void
	 */
	public function test_transform_block_content_open_rsvp_disabled(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);

		// Disable open RSVP sitewide (override the setUp default).
		Settings::get_instance()->set( 'enable_open_rsvp', false );

		$block_content = '<div class="wp-block-gatherpress-rsvp-form">RSVP Form Content</div>';
		$block         = array(
			'blockName' => 'gatherpress/rsvp-form',
			'attrs'     => array( 'postId' => $post_id ),
		);

		$result = $instance->transform_block_content( $block_content, $block );

		$this->assertSame( '', $result, 'Should return empty string when open RSVP is disabled sitewide.' );
	}

	/**
	 * Tests that transform_block_content returns empty string when open RSVP is disabled per event.
	 *
	 * @covers ::transform_block_content
	 *
	 * @return void
	 */
	public function test_transform_block_content_open_rsvp_disabled_per_event(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);

		// Sitewide open RSVP is enabled (setUp default), but disabled for this event.
		update_post_meta( $post_id, 'gatherpress_enable_open_rsvp', 0 );

		$block_content = '<div class="wp-block-gatherpress-rsvp-form">RSVP Form Content</div>';
		$block         = array(
			'blockName' => 'gatherpress/rsvp-form',
			'attrs'     => array( 'postId' => $post_id ),
		);

		$result = $instance->transform_block_content( $block_content, $block );

		$this->assertSame( '', $result, 'Should return empty string when open RSVP is disabled for this event.' );
	}

	/**
	 * Builds a returned submission the way Rsvp\Form reads one back.
	 *
	 * @since 0.37.0
	 *
	 * @param array<string, mixed> $overrides Keys to change.
	 *
	 * @return array<string, mixed> The submission.
	 */
	private function make_returned_submission( array $overrides = array() ): array {
		return array_merge(
			array(
				'token'          => 'abcdefghijABCDEFGHIJ',
				'post_id'        => 0,
				'form_schema_id' => 'form_0',
				'errors'         => array(),
				'form_error'     => '',
				'values'         => array(),
			),
			$overrides
		);
	}

	/**
	 * Sets the returned submission the RSVP Form block is rendering.
	 *
	 * @since 0.37.0
	 *
	 * @param array<string, mixed>|null $submission The submission, or null for none.
	 *
	 * @return void
	 */
	private function set_returned_form( ?array $submission ): void {
		$instance = Rsvp_Form::get_instance();

		Utility::set_and_get_hidden_property( $instance, 'returned_form', $submission );
		Utility::set_and_get_hidden_property( $instance, 'shown_errors', array() );
		Utility::set_and_get_hidden_property( $instance, 'autofocus_claimed', false );
	}

	/**
	 * Stores a submission under a token in the URL, the way a rejected submission does.
	 *
	 * @since 0.37.0
	 *
	 * @param array<string, mixed> $submission The submission.
	 *
	 * @return void
	 */
	private function store_returned_submission( array $submission ): void {
		$form  = Form::get_instance();
		$token = $submission['token'];

		unset( $submission['token'] );
		set_transient( Form::RETURN_TRANSIENT_PREFIX . $token, $submission, Form::RETURN_EXPIRATION );
		add_filter(
			'gatherpress_pre_get_http_input',
			static function ( $pre_value, $type, $var_name ) use ( $token ) {
				return INPUT_GET === $type && Form::RETURN_QUERY_ARG === $var_name ? $token : $pre_value;
			},
			10,
			3
		);
		Utility::set_and_get_hidden_property( $form, 'returned_submission', null );
		Utility::set_and_get_hidden_property( $form, 'returned_submission_read', false );
		Utility::set_and_get_hidden_property( Rsvp_Form::get_instance(), 'returned_form_taken', false );
	}

	/**
	 * Clears the returned submission state of both singletons.
	 *
	 * @since 0.37.0
	 *
	 * @return void
	 */
	private function reset_returned_state(): void {
		$form = Form::get_instance();

		$this->set_returned_form( null );
		Utility::set_and_get_hidden_property( Rsvp_Form::get_instance(), 'returned_form_taken', false );
		Utility::set_and_get_hidden_property( $form, 'returned_submission', null );
		Utility::set_and_get_hidden_property( $form, 'returned_submission_read', false );
	}

	/**
	 * Returns the content of an event with one RSVP Form holding two fields.
	 *
	 * @since 0.37.0
	 *
	 * @return string The post content.
	 */
	private function get_returned_form_content(): string {
		return '<!-- wp:gatherpress/rsvp-form -->
<div class="wp-block-gatherpress-rsvp-form">
<!-- wp:gatherpress/form-field {"fieldName":"dietary","fieldType":"text","inputId":"dietary-input"} /-->
<!-- wp:gatherpress/form-field {"fieldName":"contact","fieldType":"email","inputId":"contact-input"} /-->
</div>
<!-- /wp:gatherpress/rsvp-form -->';
	}

	/**
	 * Tests begin_returned_form leaves other blocks alone.
	 *
	 * @since 0.37.0
	 * @covers ::begin_returned_form
	 *
	 * @return void
	 */
	public function test_begin_returned_form_ignores_other_blocks(): void {
		$instance   = Rsvp_Form::get_instance();
		$submission = $this->make_returned_submission();
		$block      = array(
			'blockName' => 'core/paragraph',
			'attrs'     => array(),
		);

		$this->set_returned_form( $submission );

		$this->assertSame( $block, $instance->begin_returned_form( $block ), 'The block should come back unchanged.' );
		$this->assertSame(
			$submission,
			Utility::get_hidden_property( $instance, 'returned_form' ),
			'A field inside the form should not end the returned form.'
		);
	}

	/**
	 * Tests begin_returned_form picks up the submission of the form it came from.
	 *
	 * @since 0.37.0
	 * @covers ::begin_returned_form
	 *
	 * @return void
	 */
	public function test_begin_returned_form_matches_the_submitted_form(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type'    => Event::POST_TYPE,
				'post_content' => $this->get_returned_form_content(),
			)
		);
		$block    = parse_blocks( $this->get_returned_form_content() )[0];

		$block['attrs']['postId'] = $post_id;

		$submission = $this->make_returned_submission( array( 'post_id' => $post_id ) );

		$this->store_returned_submission( $submission );
		$this->assertSame( $block, $instance->begin_returned_form( $block ), 'The block should come back unchanged.' );
		$this->assertSame(
			$submission,
			Utility::get_hidden_property( $instance, 'returned_form' ),
			'The form should take the submission.'
		);
		$this->assertFalse(
			get_transient( Form::RETURN_TRANSIENT_PREFIX . $submission['token'] ),
			'The submission should be shown once.'
		);
	}

	/**
	 * Tests begin_returned_form leaves a submission from another form waiting.
	 *
	 * @since 0.37.0
	 * @covers ::begin_returned_form
	 *
	 * @return void
	 */
	public function test_begin_returned_form_skips_another_form(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type'    => Event::POST_TYPE,
				'post_content' => $this->get_returned_form_content(),
			)
		);
		$block    = parse_blocks( $this->get_returned_form_content() )[0];

		$block['attrs']['postId'] = $post_id;

		$this->store_returned_submission( $this->make_returned_submission( array( 'post_id' => $post_id + 1 ) ) );
		$instance->begin_returned_form( $block );
		$this->assertNull(
			Utility::get_hidden_property( $instance, 'returned_form' ),
			'Another event\'s submission should not be shown.'
		);

		$this->store_returned_submission(
			$this->make_returned_submission(
				array(
					'post_id'        => $post_id,
					'form_schema_id' => 'form_2',
				)
			)
		);
		$instance->begin_returned_form( $block );
		$this->assertNull(
			Utility::get_hidden_property( $instance, 'returned_form' ),
			'Another form\'s submission should not be shown.'
		);
		$this->assertNotFalse(
			get_transient( Form::RETURN_TRANSIENT_PREFIX . 'abcdefghijABCDEFGHIJ' ),
			'The submission should wait for its own form.'
		);
	}

	/**
	 * Tests only the first of two identical forms takes the submission.
	 *
	 * @since 0.37.0
	 * @covers ::begin_returned_form
	 *
	 * @return void
	 */
	public function test_begin_returned_form_takes_the_first_identical_form(): void {
		$content = $this->get_returned_form_content() . "\n\n" . $this->get_returned_form_content();
		$post_id = $this->factory()->post->create(
			array(
				'post_type'    => Event::POST_TYPE,
				'post_content' => $content,
			)
		);

		$this->go_to( get_permalink( $post_id ) );
		$this->store_returned_submission(
			$this->make_returned_submission(
				array(
					'post_id' => $post_id,
					'errors'  => array( 'dietary' => 'Dietary needs is required.' ),
				)
			)
		);

		$html = do_blocks( $content );

		$this->assertSame(
			2,
			substr_count( $html, 'class="wp-block-gatherpress-rsvp-form"' ),
			'Both forms should render.'
		);
		$this->assertSame(
			1,
			substr_count( $html, '<p class="gatherpress-field-error"' ),
			'Only one form should show the error.'
		);
		$this->assertSame( 1, substr_count( $html, 'autofocus="autofocus"' ), 'Only one field should take the focus.' );
	}

	/**
	 * Tests get_returned_field hands each field its value and error, and the first error the focus.
	 *
	 * @since 0.37.0
	 * @covers ::get_returned_field
	 *
	 * @return void
	 */
	public function test_get_returned_field(): void {
		$instance = Rsvp_Form::get_instance();
		$none     = array(
			'value'     => null,
			'error'     => '',
			'autofocus' => false,
		);

		$this->set_returned_form( null );
		$this->assertSame(
			$none,
			$instance->get_returned_field( 'dietary' ),
			'Outside a returned form a field keeps its own state.'
		);

		$this->set_returned_form(
			$this->make_returned_submission(
				array(
					'errors' => array(
						'dietary' => 'Dietary needs is required.',
						'size'    => 'Size is required.',
					),
					'values' => array(
						'dietary' => '',
						'contact' => 'backup@example.com',
					),
				)
			)
		);

		$this->assertSame(
			array(
				'value'     => 'backup@example.com',
				'error'     => '',
				'autofocus' => false,
			),
			$instance->get_returned_field( 'contact' ),
			'A valid field should get its value back.'
		);
		$this->assertSame(
			array(
				'value'     => '',
				'error'     => 'Dietary needs is required.',
				'autofocus' => true,
			),
			$instance->get_returned_field( 'dietary' ),
			'The first invalid field should take the focus.'
		);
		$this->assertSame(
			array(
				'value'     => null,
				'error'     => 'Size is required.',
				'autofocus' => false,
			),
			$instance->get_returned_field( 'size' ),
			'Only one field should take the focus.'
		);
		$this->assertSame(
			$none,
			$instance->get_returned_field( 'unknown' ),
			'A field the submission lacks keeps its own state.'
		);
		$this->assertSame(
			array(
				'dietary' => true,
				'size'    => true,
			),
			Utility::get_hidden_property( $instance, 'shown_errors' ),
			'Each error a field showed should be recorded.'
		);
	}

	/**
	 * Tests add_returned_form_error shows the form message and any error no field showed.
	 *
	 * @since 0.37.0
	 * @covers ::add_returned_form_error
	 *
	 * @return void
	 */
	public function test_add_returned_form_error(): void {
		$instance = Rsvp_Form::get_instance();
		$html     = '<form class="wp-block-gatherpress-rsvp-form" data-label="a &gt; b"><input name="author" /></form>';

		$this->set_returned_form( null );
		$this->assertSame(
			$html,
			Utility::invoke_hidden_method(
				$instance,
				'add_returned_form_error',
				array( $html, $this->make_returned_submission() )
			),
			'Without a message the form should be unchanged.'
		);

		$this->assertSame(
			'<form class="wp-block-gatherpress-rsvp-form" data-label="a &gt; b">'
				. '<div class="gatherpress-form-error" role="alert" tabindex="-1" autofocus>'
				. 'You&#039;ve already RSVP&#039;d &lt;here&gt;.</div><input name="author" /></form>',
			Utility::invoke_hidden_method(
				$instance,
				'add_returned_form_error',
				array(
					$html,
					$this->make_returned_submission( array( 'form_error' => 'You\'ve already RSVP\'d <here>.' ) ),
				)
			),
			'The message should open the form and take the focus.'
		);

		Utility::set_and_get_hidden_property( $instance, 'shown_errors', array( 'dietary' => true ) );
		Utility::set_and_get_hidden_property( $instance, 'autofocus_claimed', true );

		$this->assertSame(
			'<form class="wp-block-gatherpress-rsvp-form" data-label="a &gt; b">'
				. '<div class="gatherpress-form-error" role="alert" tabindex="-1">'
				. 'Size is required.</div><input name="author" /></form>',
			Utility::invoke_hidden_method(
				$instance,
				'add_returned_form_error',
				array(
					$html,
					$this->make_returned_submission(
						array(
							'errors' => array(
								'dietary' => 'Dietary needs is required.',
								'size'    => 'Size is required.',
							),
						)
					),
				)
			),
			'Only the error no field showed should reach the form, without taking the focus.'
		);
	}

	/**
	 * Tests transform_block_content adds the returned form's message and ends the returned form.
	 *
	 * @since 0.37.0
	 * @covers ::transform_block_content
	 *
	 * @return void
	 */
	public function test_transform_block_content_returned_form(): void {
		$instance = Rsvp_Form::get_instance();
		$post_id  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$content  = '<div class="wp-block-gatherpress-rsvp-form">Fields</div>';
		$block    = array(
			'blockName' => 'gatherpress/rsvp-form',
			'attrs'     => array( 'postId' => $post_id ),
		);

		$this->set_returned_form( $this->make_returned_submission( array( 'form_error' => 'Duplicate.' ) ) );

		$html = $instance->transform_block_content( $content, $block );

		$this->assertStringContainsString(
			'<div class="gatherpress-form-error" role="alert" tabindex="-1" autofocus>Duplicate.</div>',
			$html
		);
		$this->assertNull(
			Utility::get_hidden_property( $instance, 'returned_form' ),
			'The next form should start clean.'
		);

		$this->set_returned_form( $this->make_returned_submission() );

		$html = $instance->transform_block_content( $content, $block );

		$this->assertStringNotContainsString( 'gatherpress-form-error', $html, 'Without a message nothing is added.' );
	}

	/**
	 * Tests a rejected submission renders back into its form with its values and errors.
	 *
	 * @since 0.37.0
	 * @coversNothing
	 *
	 * @return void
	 */
	public function test_returned_form_renders_values_and_errors(): void {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'    => Event::POST_TYPE,
				'post_content' => $this->get_returned_form_content(),
			)
		);

		$this->go_to( get_permalink( $post_id ) );
		$this->store_returned_submission(
			$this->make_returned_submission(
				array(
					'post_id' => $post_id,
					'errors'  => array( 'dietary' => 'Dietary needs is required.' ),
					'values'  => array(
						'dietary' => '',
						'contact' => 'backup@example.com',
					),
				)
			)
		);

		$html = do_blocks( $this->get_returned_form_content() );

		$this->assertMatchesRegularExpression(
			'/<input[^>]*name="dietary"[^>]*aria-invalid="true"'
				. '[^>]*aria-describedby="dietary-input-error"[^>]*autofocus="autofocus"/',
			$html,
			'The invalid field should be marked, described by its error and focused.'
		);
		$this->assertStringContainsString( '<p class="gatherpress-field-error" id="dietary-input-error">', $html );
		$this->assertStringContainsString( 'Dietary needs is required.', $html );
		$this->assertMatchesRegularExpression(
			'/<input[^>]*name="contact"[^>]*value="backup@example.com"/',
			$html,
			'The valid field should keep its value.'
		);
		$this->assertStringNotContainsString( 'gatherpress-form-error', $html, 'Every error had a field to show it.' );
	}

	/**
	 * The form says when RSVPs open, in place of its fields, until they do.
	 *
	 * @since TBD
	 *
	 * @covers ::transform_block_content
	 *
	 * @return void
	 */
	public function test_transform_block_content_before_rsvps_open(): void {
		add_filter( 'gatherpress_date_format', static fn(): string => 'F j, Y' );
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-05 19:00:00',
				'datetime_end'   => '2099-01-05 21:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '30*24' );

		$this->assertSame(
			'<div class="form"><p class="gatherpress-rsvp--opens">RSVPs open on December 6, 2098.</p></div>',
			Rsvp_Form::get_instance()->transform_block_content(
				'<div class="form">Fields</div>',
				array(
					'blockName' => 'gatherpress/rsvp-form',
					'attrs'     => array( 'postId' => $post_id ),
				)
			)
		);
	}

	/**
	 * A form with its own content for before RSVPs open shows that, and hides its fields.
	 *
	 * @since TBD
	 *
	 * @covers ::transform_block_content
	 * @covers ::apply_visibility_attribute
	 * @covers ::apply_visibility_rule
	 * @covers ::handle_form_visibility
	 *
	 * @return void
	 */
	public function test_form_with_its_own_content_before_rsvps_open(): void {
		add_filter( 'gatherpress_date_format', static fn(): string => 'F j, Y' );

		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$page_id = $this->factory()->post->create( array( 'post_type' => 'page' ) );
		$content = sprintf(
			'<!-- wp:gatherpress/rsvp-form {"postId":%d} --><div class="wp-block-gatherpress-rsvp-form">'
				. '<!-- wp:paragraph {"className":"soon","metadata":{'
				. '"gatherpressRsvpFormVisibility":{"whenNotOpenYet":"show"}}} -->'
				. '<p class="soon">RSVPs open on [F j, Y].</p><!-- /wp:paragraph -->'
				. '<!-- wp:paragraph {"className":"field","metadata":{'
				. '"gatherpressRsvpFormVisibility":{"onSuccess":"hide","whenPast":"hide"}}} -->'
				. '<p class="field">Name</p><!-- /wp:paragraph -->'
				. '</div><!-- /wp:gatherpress/rsvp-form -->',
			$post_id
		);
		$hidden  = static function ( string $html, string $class_name ): bool {
			$tag = new WP_HTML_Tag_Processor( $html );
			$tag->next_tag( array( 'class_name' => $class_name ) );

			return str_contains( (string) $tag->get_attribute( 'style' ), 'display: none' );
		};

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-05 19:00:00',
				'datetime_end'   => '2099-01-05 21:00:00',
				'timezone'       => 'America/New_York',
			)
		);
		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '30*24' );

		// On the event's page, and on another page with the form set to the event.
		foreach ( array( $post_id, $page_id ) as $viewed_id ) {
			$this->go_to( get_permalink( $viewed_id ) );
			the_post();

			$output = do_blocks( $content );

			$this->assertStringContainsString( 'RSVPs open on December 6, 2098.', $output );
			$this->assertStringContainsString( 'data-gatherpress-event-state="not_open_yet"', $output );
			$this->assertFalse( $hidden( $output, 'soon' ), 'The notice shows.' );
			$this->assertTrue( $hidden( $output, 'field' ), 'The fields hide.' );
		}

		delete_post_meta( $post_id, Rsvp::OPENS_BEFORE_META );
		$output = do_blocks( $content );

		$this->assertTrue( $hidden( $output, 'soon' ), 'The notice hides once RSVPs are open.' );
		$this->assertFalse( $hidden( $output, 'field' ) );
	}

	/**
	 * Showing a block takes away the style that hid it, and keeps the rest.
	 *
	 * @since TBD
	 *
	 * @covers ::apply_visibility_rule
	 *
	 * @return void
	 */
	public function test_apply_visibility_rule_shows_a_hidden_block(): void {
		$tag = new WP_HTML_Tag_Processor( '<p style="color: red; display: none;" aria-hidden="true">Soon</p>' );
		$tag->next_tag();

		Utility::invoke_hidden_method(
			Rsvp_Form::get_instance(),
			'apply_visibility_rule',
			array( $tag, '{"whenNotOpenYet":"show"}', false, 'not_open_yet' )
		);

		$this->assertSame( 'color: red;', $tag->get_attribute( 'style' ) );
		$this->assertSame( 'false', $tag->get_attribute( 'aria-hidden' ) );
	}

	/**
	 * A block hidden for the current post's event shows in a form set to another event its rule doesn't apply to.
	 *
	 * @since TBD
	 *
	 * @covers ::apply_visibility_rule
	 * @covers ::handle_form_visibility
	 *
	 * @return void
	 */
	public function test_form_for_an_open_event_on_one_not_open_yet(): void {
		$ids = $this->factory()->post->create_many( 2, array( 'post_type' => Event::POST_TYPE ) );

		foreach ( $ids as $id ) {
			( new Event( $id ) )->save_datetimes(
				array(
					'datetime_start' => '2099-01-05 19:00:00',
					'datetime_end'   => '2099-01-05 21:00:00',
					'timezone'       => 'America/New_York',
				)
			);
		}

		update_post_meta( $ids[0], Rsvp::OPENS_BEFORE_META, '30*24' );
		$this->go_to( get_permalink( $ids[0] ) );
		the_post();

		$output = do_blocks(
			sprintf(
				'<!-- wp:gatherpress/rsvp-form {"postId":%d} --><div class="wp-block-gatherpress-rsvp-form">'
					. '<!-- wp:paragraph {"metadata":{"gatherpressRsvpFormVisibility":{"whenNotOpenYet":"hide"}}} -->'
					. '<p>Name</p><!-- /wp:paragraph --></div><!-- /wp:gatherpress/rsvp-form -->',
				$ids[1]
			)
		);

		$this->assertStringContainsString( '>Name</p>', $output );
		$this->assertStringNotContainsString( 'display: none', $output );
		$this->assertStringNotContainsString( 'aria-hidden="true"', $output );
	}

	/**
	 * After RSVPs close, a form shows its own content for that, or a message in its place.
	 *
	 * @since TBD
	 *
	 * @covers ::transform_block_content
	 *
	 * @return void
	 */
	public function test_form_after_rsvps_close(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$form    = static fn( string $rule ): string => sprintf(
			'<!-- wp:gatherpress/rsvp-form {"postId":%d} --><div class="wp-block-gatherpress-rsvp-form">'
				. '<!-- wp:paragraph {"metadata":{"gatherpressRsvpFormVisibility":{"%s":"show"}}} -->'
				. '<p>Too late since [Y]</p><!-- /wp:paragraph --></div><!-- /wp:gatherpress/rsvp-form -->',
			$post_id,
			$rule
		);

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', time() + 3 * HOUR_IN_SECONDS ),
				'timezone'       => 'UTC',
			)
		);
		update_post_meta( $post_id, Rsvp::CLOSES_BEFORE_META, '2*1' );
		$this->go_to( get_permalink( $post_id ) );
		the_post();

		$output = do_blocks( $form( 'whenClosed' ) );

		$this->assertMatchesRegularExpression( '/>Too late since \d{4}</', $output );
		$this->assertStringContainsString( 'data-gatherpress-event-state="closed"', $output );

		$output = do_blocks( $form( 'whenNotOpenYet' ) );

		$this->assertStringContainsString( '<p class="gatherpress-rsvp--closed">RSVPs closed on', $output );
		$this->assertStringNotContainsString( 'Too late', $output );
	}
}
