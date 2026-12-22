<?php
/**
 * The "Rsvp_Form" class handles the functionality of the RSVP Form block,
 * ensuring proper rendering and behavior for event registration.
 *
 * This class is responsible for transforming block content to convert the
 * container element to a form and processing RSVP submissions. It enables
 * visitors to register for events without requiring a site account.
 *
 * @package GatherPress\Core
 * @since 0.33.0
 */

namespace GatherPress\Core\Blocks;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Blocks\Form_Field;
use GatherPress\Core\Blocks\General_Block;
use GatherPress\Core\Blocks\Rsvp_Form\Schema_Source;
use GatherPress\Core\Blocks\Rsvp_Form\Visibility;
use GatherPress\Core\Capability;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Form;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use WP_Comment;
use WP_HTML_Tag_Processor;

/**
 * Class responsible for managing the "RSVP Form" block and its functionality,
 * including dynamic rendering and form processing.
 *
 * @since 0.33.0
 *
 * @phpstan-type FieldConfig array{
 *     name: string,
 *     type: string,
 *     required: bool,
 *     label: string,
 *     placeholder: string,
 *     validation?: string,
 *     options?: string[],
 *     max_length?: int,
 *     input_id?: string
 * }
 * @phpstan-type FormSchema array{fields: array<string, FieldConfig>, hash: string}
 * @phpstan-import-type ReturnedSubmission from Form
 */
final class Rsvp_Form {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Constant representing the Block Name.
	 *
	 * @since 0.33.0
	 * @var string
	 */
	const BLOCK_NAME = 'gatherpress/rsvp-form';

	/**
	 * The hidden input naming which stored schema a submission answers.
	 *
	 * Also the key a schema failure is reported under, since that failure
	 * belongs to the form rather than to any one field.
	 *
	 * @since 0.36.0
	 * @var string
	 */
	const SCHEMA_ID_FIELD = 'gatherpress_rsvp_form_schema_id';

	/**
	 * The hidden input that proves a submission came from a form shown for its event.
	 *
	 * @since 0.37.3
	 * @var string
	 */
	const SIGNATURE_FIELD = 'gatherpress_rsvp_form_signature';

	/**
	 * Built-in field names that should not be processed as custom fields.
	 *
	 * These fields are handled by WordPress core or other parts of the RSVP system.
	 *
	 * @since 0.33.0
	 * @var string[]
	 */
	const BUILT_IN_FIELDS = array(
		'author',
		'email',
		'gatherpress_rsvp_form_guests',
		'gatherpress_rsvp_form_anonymous',
		'gatherpress_event_updates_opt_in',
	);

	/**
	 * The rejected submission the RSVP Form being rendered came back with.
	 *
	 * Set before the form's fields render and cleared once the form itself
	 * has, so its fields can read their values and errors from it.
	 *
	 * @since 0.37.0
	 * @var ReturnedSubmission|null
	 */
	private ?array $returned_form = null;

	/**
	 * Whether a form on this page has taken the rejected submission.
	 *
	 * Identical forms for one event share a schema, so only the first is
	 * given the submission, rather than every copy showing its errors.
	 *
	 * @since 0.37.0
	 * @var bool
	 */
	private bool $returned_form_taken = false;

	/**
	 * Field names whose error a field of the returned form has shown.
	 *
	 * @since 0.37.0
	 * @var array<string, true>
	 */
	private array $shown_errors = array();

	/**
	 * Whether a field of the returned form has taken its autofocus.
	 *
	 * @since 0.37.0
	 * @var bool
	 */
	private bool $autofocus_claimed = false;

	/**
	 * Form ids given out on this page, so a repeated form gets its own.
	 *
	 * @since 0.37.0
	 * @var array<string, true>
	 */
	private array $form_ids = array();

	/**
	 * Class constructor.
	 *
	 * This method initializes the object and sets up necessary hooks.
	 *
	 * @since 0.33.0
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Set up hooks for various purposes.
	 *
	 * This method adds hooks for different purposes as needed.
	 *
	 * @since 0.33.0
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		$render_block_hook = sprintf( 'render_block_%s', self::BLOCK_NAME );

		add_filter( 'render_block_data', array( $this, 'begin_returned_form' ) );
		// Builds the <form> before the field filters below adjust its fields.
		add_filter( $render_block_hook, array( $this, 'transform_block_content' ), 9, 2 );
		add_filter( 'render_block', array( $this, 'apply_visibility_attribute' ), 10, 2 );
		add_action( 'save_post', array( $this, 'save_form_schema' ) );

		// Add hooks for conditional form field processing.
		$general_block = General_Block::get_instance();
		add_filter( $render_block_hook, array( $general_block, 'process_guests_field' ), 10, 2 );
		add_filter( $render_block_hook, array( $general_block, 'process_anonymous_field' ), 10, 2 );
		add_filter( $render_block_hook, array( $this, 'process_form_field_attributes' ), 10, 2 );
	}

	/**
	 * Signs an RSVP Form for the event it is shown for.
	 *
	 * The form carries this in a hidden field. Only a page that shows an RSVP
	 * Form for the event has it, wherever the form is placed: in the event's
	 * content, on another page with the event ID set, in a Query Loop, or in a
	 * template or pattern.
	 *
	 * @since 0.37.3
	 *
	 * @param int $post_id The event the form is shown for.
	 *
	 * @return string The signature.
	 */
	public static function sign_form( int $post_id ): string {
		$message = implode( '|', array( self::BLOCK_NAME, get_current_blog_id(), $post_id ) );

		return hash_hmac( 'sha256', $message, wp_salt( 'nonce' ) );
	}

	/**
	 * Whether an Open RSVP submission came from an RSVP Form shown for its event.
	 *
	 * Open RSVP is on by default, so the form's handlers take a submission
	 * only with the signature of a form shown for the event. Without one, an
	 * event that shows no form would take RSVPs, and send confirmation emails,
	 * that its organizer never asked for.
	 *
	 * @since 0.37.3
	 *
	 * @param int    $post_id   The event the submission is for.
	 * @param string $signature The signature that came with the submission.
	 *
	 * @return bool True when the submission may go on.
	 */
	public static function accepts_submission( int $post_id, string $signature ): bool {
		// An empty signature never matches, since the HMAC is never empty.
		$signed = hash_equals( self::sign_form( $post_id ), $signature );

		/**
		 * Filters whether an Open RSVP submission may go on.
		 *
		 * A submission is taken when it carries the signature of an RSVP Form
		 * shown for the event. Return true to take submissions from a client
		 * that shows its own form, such as a headless front end.
		 *
		 * @since 0.37.3
		 *
		 * @param bool $signed  Whether the submission carries a valid form signature.
		 * @param int  $post_id The event's post ID.
		 */
		return (bool) apply_filters( 'gatherpress_rsvp_form_accepts_submission', $signed, $post_id );
	}

	/**
	 * Transform block content to create a functional RSVP form.
	 *
	 * Converts the block's div container to a form element and adds necessary
	 * hidden inputs for RSVP processing. Sets the form action to wp-comments-post.php
	 * and method to POST to enable form submission handling through WordPress's
	 * comment system. Generates a unique form ID for redirect handling, and
	 * names the form "RSVP" for assistive technology.
	 *
	 * @since 0.33.0
	 * @since 0.37.0 Names the form.
	 * @since 0.37.3 Carries the form's signature for its event.
	 * @since TBD    Carries the date of a repeating event.
	 *
	 * @param string               $block_content The original block content.
	 * @param array<string, mixed> $block         The block instance array, used to determine the event.
	 *
	 * @return string The modified block content as a functional RSVP form.
	 */
	public function transform_block_content( string $block_content, array $block ): string {
		$block_instance = Setup::get_instance();
		$post_id        = $block_instance->get_post_id( $block );

		// Its fields have rendered, so the next form starts clean whichever
		// way this one returns.
		$returned            = $this->returned_form;
		$this->returned_form = null;

		// Validate that the post type supports RSVP, that the post is published
		// (unless previewing) and its password entered, and that RSVP is both
		// enabled and open. A single Rsvp() so we don't construct it twice on
		// the happy path.
		$rsvp  = new Rsvp( $post_id );
		$event = new Event( $post_id );

		if (
			! post_type_supports( (string) get_post_type( $post_id ), Rsvp::SUPPORT )
			|| ! Event::is_viewable( $post_id )
			|| post_password_required( $post_id )
			|| ! $rsvp->is_enabled()
			|| ! $rsvp->allows_open_rsvp()
		) {
			return '';
		}

		$opens_message = $rsvp->opens_message();

		if ( '' !== $opens_message ) {
			return $block_instance->replace_with_message( $block_content, $opens_message );
		}

		$is_canceled = ( new Event_Status( $post_id ) )->is_canceled();

		$schema_form_id = $this->get_form_schema_id( $post_id, $block );
		$unique_form_id = $this->generate_form_id( $post_id, $schema_form_id );

		$block_content = trim( $block_content );
		$block_content = (string) preg_replace( '/^<div\b/', '<form', $block_content );
		$hidden_fields = '<input type="hidden" name="comment_post_ID" value="' . intval( $post_id ) . '">' .
			'<input type="hidden" name="' . esc_attr( Rsvp::COMMENT_TYPE ) . '" value="1">' .
			'<input type="hidden" name="gatherpress_rsvp_form_id" value="' . esc_attr( $unique_form_id ) . '">' .
			'<input type="hidden" name="' . esc_attr( self::SCHEMA_ID_FIELD ) . '" ' .
			'value="' . esc_attr( $schema_form_id ) . '">' .
			'<input type="hidden" name="' . esc_attr( self::SIGNATURE_FIELD ) . '" value="'
				. esc_attr( self::sign_form( $post_id ) ) . '">' .
			$this->date_field( $post_id ) .
			// Names the form's page for wp_get_referer(), which a Referer
			// header cut to the origin by the Referrer-Policy cannot.
			wp_referer_field( false );
		$block_content = (string) preg_replace_callback(
			'/<\/div>$/',
			static fn() => $hidden_fields . '</form>',
			$block_content
		);

		// A form saved before canceled events had their own notice gets a default one.
		if ( $is_canceled && ! Visibility::has_canceled_notice( (array) ( $block['innerBlocks'] ?? array() ) ) ) {
			$notice        = $this->get_canceled_notice( $post_id );
			$block_content = (string) preg_replace_callback(
				'/^<form\b[^>]*>/',
				static fn( array $matches ): string => $matches[0] . $notice,
				$block_content
			);
		}

		$tag = new WP_HTML_Tag_Processor( $block_content );

		$tag->next_tag();
		$tag->set_attribute( 'action', site_url( 'wp-comments-post.php' ) );
		$tag->set_attribute( 'method', 'post' );
		$tag->set_attribute( 'id', $unique_form_id );

		// Name the form, so a screen reader can tell it from the theme's comment
		// form, which asks for the same Name and Email. A name the author set wins.
		if ( null === $tag->get_attribute( 'aria-label' ) && null === $tag->get_attribute( 'aria-labelledby' ) ) {
			$tag->set_attribute( 'aria-label', _x( 'RSVP', 'Accessible name of the RSVP form', 'gatherpress' ) );
		}

		// Add interactivity attributes for Ajax form handling.
		$tag->set_attribute( 'data-wp-interactive', 'gatherpress' );
		$tag->set_attribute( 'data-wp-init', 'callbacks.initRsvpForm' );
		$tag->set_attribute( 'data-wp-on--submit', 'actions.handleRsvpFormSubmit' );
		$context = Occurrence_Link::get_instance()->context( $post_id );
		$tag->set_attribute( 'data-wp-context', wp_json_encode( $context ) );

		// The form's error reporting runs in an Interactivity module, which
		// cannot import @wordpress/i18n, so the fallback message is rendered
		// here where it can still be translated.
		$tag->set_attribute(
			'data-gatherpress-error-message',
			__( 'Sorry, there was an issue processing your RSVP. Please try again.', 'gatherpress' )
		);

		// Add the event state when the event is canceled or has passed.
		if ( $is_canceled ) {
			$tag->set_attribute( 'data-gatherpress-event-state', 'canceled' );
		} elseif ( $event->has_event_past() ) {
			$tag->set_attribute( 'data-gatherpress-event-state', 'past' );
		}

		$updated_html = $tag->get_updated_html();

		if ( null !== $returned ) {
			$updated_html = $this->add_returned_form_error( $updated_html, $returned );
		}

		// Check if this is a successful form submission redirect.
		$success_param = Utility::get_http_input( INPUT_GET, 'gatherpress_rsvp_success' );
		$is_success    = 'true' === $success_param;

		// Handle visibility of form elements based on success state and data attributes.
		$updated_html = $this->handle_form_visibility( $updated_html, $is_success );

		return $updated_html;
	}

	/**
	 * Picks up a rejected submission for the RSVP Form about to render.
	 *
	 * Runs before the form's fields render, so each field can show its own
	 * value and error. Only the form the submission came from matches: the
	 * same event and the same form schema, and the first such form on the page.
	 *
	 * @since 0.37.0
	 *
	 * @param array<string, mixed> $parsed_block The block about to render.
	 *
	 * @return array<string, mixed> The block, unchanged.
	 */
	public function begin_returned_form( array $parsed_block ): array {
		if ( self::BLOCK_NAME !== ( $parsed_block['blockName'] ?? '' ) ) {
			return $parsed_block;
		}

		$this->returned_form     = null;
		$this->shown_errors      = array();
		$this->autofocus_claimed = false;

		$form       = Form::get_instance();
		$submission = $form->get_returned_submission();
		$post_id    = Setup::get_instance()->get_post_id( $parsed_block );

		if (
			! $this->returned_form_taken
			&& null !== $submission
			&& $submission['post_id'] === $post_id
			&& $submission['form_schema_id'] === $this->get_form_schema_id( $post_id, $parsed_block )
		) {
			$this->returned_form       = $submission;
			$this->returned_form_taken = true;
			$form->consume_returned_submission();
		}

		return $parsed_block;
	}

	/**
	 * Returns what a rejected submission left for one of the returned form's fields.
	 *
	 * The first field with an error also takes the form's autofocus, since
	 * without JavaScript nothing else can move focus to it.
	 *
	 * @since 0.37.0
	 *
	 * @param string $field_name The field's name.
	 *
	 * @return array<string, mixed> The submitted value, null when none was kept, its error, and whether it takes focus.
	 * @phpstan-return array{value: ?string, error: string, autofocus: bool}
	 */
	public function get_returned_field( string $field_name ): array {
		$returned = array(
			'value'     => $this->returned_form['values'][ $field_name ] ?? null,
			'error'     => $this->returned_form['errors'][ $field_name ] ?? '',
			'autofocus' => false,
		);

		if ( '' !== $returned['error'] ) {
			$returned['autofocus']             = ! $this->autofocus_claimed;
			$this->autofocus_claimed           = true;
			$this->shown_errors[ $field_name ] = true;
		}

		return $returned;
	}

	/**
	 * Adds a returned form's message to the top of the form.
	 *
	 * The message is the form's own, a duplicate RSVP for one, plus any field
	 * error whose field the form no longer shows, so nothing is dropped. It
	 * uses the markup form-errors.js gives the same message, and takes the
	 * autofocus when no field did.
	 *
	 * @since 0.37.0
	 *
	 * @param string               $html     The form's markup.
	 * @param array<string, mixed> $returned The submission the form came back with.
	 *
	 * @return string The markup with the message, or unchanged when there is none.
	 *
	 * @phpstan-param ReturnedSubmission $returned
	 */
	private function add_returned_form_error( string $html, array $returned ): string {
		$messages = array_filter(
			array_merge(
				array( $returned['form_error'] ),
				array_values( array_diff_key( $returned['errors'], $this->shown_errors ) )
			)
		);

		if ( empty( $messages ) ) {
			return $html;
		}

		$message = sprintf(
			'<div class="gatherpress-form-error" role="alert" tabindex="-1"%s>%s</div>',
			$this->autofocus_claimed ? '' : ' autofocus',
			esc_html( implode( ' ', $messages ) )
		);

		// The opening tag's attribute values are escaped, so its first ">" ends it.
		return (string) preg_replace_callback(
			'/^<form\b[^>]*>/',
			static fn( array $matches ): string => $matches[0] . $message,
			$html,
			1
		);
	}

	/**
	 * Apply visibility data attribute to blocks based on metadata.
	 *
	 * This filter runs on every block as it's being rendered. If a block has
	 * metadata.gatherpressRsvpFormVisibility set, adds the corresponding
	 * data attribute(s) to the rendered HTML and potentially hides the block
	 * based on event state.
	 *
	 * @since 0.33.0
	 *
	 * @param string               $block_content The rendered block content.
	 * @param array<string, mixed> $block         The block instance array.
	 *
	 * @return string The modified block content or empty string if block should be hidden.
	 */
	public function apply_visibility_attribute( string $block_content, array $block ): string {
		// Check if this block has a visibility setting in metadata.
		$visibility = $block['attrs']['metadata']['gatherpressRsvpFormVisibility'] ?? null;

		if ( ! $visibility || empty( $block_content ) ) {
			return $block_content;
		}

		// Check if event is canceled or has passed.
		$is_past     = false;
		$is_canceled = false;
		$post_id     = $this->get_post_id_from_context( $block );
		if ( $post_id ) {
			$event       = new Event( $post_id );
			$is_past     = $event->has_event_past();
			$is_canceled = ( new Event_Status( $post_id ) )->is_canceled();
		}

		// Check if this is a success redirect (form was just submitted).
		$is_success = 'true' === Utility::get_http_input( INPUT_GET, 'gatherpress_rsvp_success' );

		$visibility_json = (string) wp_json_encode( $visibility );

		// Determine if block should be visible using centralized logic.
		$should_show = ( new Visibility( $is_success, $is_past, $is_canceled ) )->should_show( $visibility_json );

		// Add the visibility data attribute(s) to the rendered block.
		$tag = new WP_HTML_Tag_Processor( $block_content );

		if ( $tag->next_tag() ) {
			// Store visibility as JSON.
			$tag->set_attribute( 'data-gatherpress-rsvp-form-visibility', $visibility_json );

			// Add event state for frontend JavaScript.
			if ( $is_canceled ) {
				$tag->set_attribute( 'data-gatherpress-event-state', 'canceled' );
			} elseif ( $is_past ) {
				$tag->set_attribute( 'data-gatherpress-event-state', 'past' );
			}

			// Apply server-side visibility to prevent FOUC (Flash of Unstyled Content).
			if ( false === $should_show ) {
				// Hide the element with display: none and aria-hidden.
				$existing_styles = $tag->get_attribute( 'style' ) ?? '';
				$updated_styles  = trim( $existing_styles . ' display: none;' );
				$tag->set_attribute( 'style', $updated_styles );
				$tag->set_attribute( 'aria-hidden', 'true' );
			} elseif ( true === $should_show ) {
				// Show the element explicitly.
				$tag->set_attribute( 'aria-hidden', 'false' );

				// Add accessibility attributes for success messages.
				if ( $is_success ) {
					$tag->set_attribute( 'aria-live', 'polite' );
					$tag->set_attribute( 'role', 'status' );
				}
			}

			return $tag->get_updated_html();
		}

		return $block_content;
	}

	/**
	 * Get the post ID from the block context.
	 *
	 * Attempts to find the event post ID by looking for a parent RSVP form block
	 * or from the current global post.
	 *
	 * @since 0.33.0
	 *
	 * @param array<string, mixed> $block The block instance array.
	 *
	 * @return int|null The post ID or null if not found.
	 */
	private function get_post_id_from_context( array $block ): ?int {
		// Try to get from postId attribute (post ID override support).
		if ( isset( $block['attrs']['postId'] ) ) {
			return intval( $block['attrs']['postId'] );
		}

		// Fall back to current post.
		$post_id = get_the_ID();
		return $post_id ? $post_id : null;
	}

	/**
	 * Handle visibility of form elements based on success state and block attributes.
	 *
	 * Uses the gatherpressRsvpFormVisibility attribute to determine which blocks should
	 * be shown or hidden based on form success state. This provides flexible control
	 * over any inner blocks within the RSVP form.
	 *
	 * @since 0.33.0
	 *
	 * @param string $html       The form HTML content.
	 * @param bool   $is_success Whether the form was successfully submitted.
	 *
	 * @return string The modified HTML with appropriate visibility.
	 */
	private function handle_form_visibility( string $html, bool $is_success ): string {
		$tag = new WP_HTML_Tag_Processor( $html );

		// Read the event state from the data attribute on the form element.
		$event_state = null;
		if ( $tag->next_tag( array( 'tag_name' => 'form' ) ) ) {
			$event_state = $tag->get_attribute( 'data-gatherpress-event-state' );
		}
		$is_past     = 'past' === $event_state;
		$is_canceled = 'canceled' === $event_state;

		// Reset to beginning and loop through all elements.
		$tag = new WP_HTML_Tag_Processor( $html );
		while ( $tag->next_tag() ) {
			$visibility_attr = $tag->get_attribute( 'data-gatherpress-rsvp-form-visibility' );

			// A valueless attribute reads back as true.
			if ( is_string( $visibility_attr ) && '' !== $visibility_attr ) {
				$this->apply_visibility_rule( $tag, $visibility_attr, $is_success, $is_past, $is_canceled );
			}
		}

		return $tag->get_updated_html();
	}


	/**
	 * Apply visibility rule to a specific HTML element.
	 *
	 * @since 0.33.0
	 *
	 * @param WP_HTML_Tag_Processor $tag             The HTML tag processor.
	 * @param string                $visibility_rule The visibility rule as a JSON object.
	 * @param bool                  $is_success      Whether the form was successfully submitted.
	 * @param bool                  $is_past         Whether the event has passed.
	 * @param bool                  $is_canceled     Whether the event is canceled.
	 *
	 * @return void
	 */
	private function apply_visibility_rule(
		WP_HTML_Tag_Processor $tag,
		?string $visibility_rule,
		bool $is_success,
		bool $is_past,
		bool $is_canceled = false
	): void {
		if ( ! $visibility_rule ) {
			return;
		}

		$should_show = ( new Visibility( $is_success, $is_past, $is_canceled ) )->should_show( $visibility_rule );

		// Apply visibility if determined.
		if ( false === $should_show ) {
			// Hide the element with display: none.
			$existing_styles = $tag->get_attribute( 'style' ) ?? '';
			$updated_styles  = trim( $existing_styles . ' display: none;' );
			$tag->set_attribute( 'style', $updated_styles );
			$tag->set_attribute( 'aria-hidden', 'true' );
		} elseif ( true === $should_show ) {
			// Show the element (remove any inline display: none).
			$tag->set_attribute( 'aria-hidden', 'false' );

			// Add accessibility attributes for success messages.
			if ( $is_success ) {
				$tag->set_attribute( 'aria-live', 'polite' );
				$tag->set_attribute( 'role', 'status' );
			}
		}
	}

	/**
	 * The default notice for a canceled event, rendered as a paragraph block.
	 *
	 * @since 0.37.0
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return string The notice markup.
	 */
	private function get_canceled_notice( int $post_id ): string {
		$singular = strtolower( Utility::post_type_label( 'singular_name', (string) get_post_type( $post_id ) ) );

		return do_blocks(
			sprintf(
				'<!-- wp:paragraph --><p>%s</p><!-- /wp:paragraph -->',
				esc_html(
					sprintf(
						/* translators: %1$s: Singular post type label, e.g. "event". */
						__( 'Registration for this %1$s is closed because the %1$s has been canceled.', 'gatherpress' ),
						$singular
					)
				)
			)
		);
	}

	/**
	 * Save the form schema when a post is saved.
	 *
	 * Extracts the form field configuration from RSVP Form blocks and stores
	 * it as post meta. This schema is later used to validate form submissions
	 * and prevent unauthorized field injection.
	 *
	 * @since 0.33.0
	 *
	 * @param int $post_id The post ID being saved.
	 *
	 * @return void
	 */
	public function save_form_schema( int $post_id ): void {
		// Check if this is an autosave or revision.
		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}

		// Check if user has permission to edit the post.
		if ( ! current_user_can( Capability::EDIT_POST, $post_id ) ) {
			return;
		}

		// Get the post content.
		$post = get_post( $post_id );
		if ( ! $post || empty( $post->post_content ) ) {
			return;
		}

		// Schema IDs are the list index, so the keys have to stay integers.
		$blocks  = array_values( parse_blocks( $post->post_content ) );
		$schemas = $this->extract_form_schemas_from_blocks( $blocks );

		/**
		 * Filters the RSVP form schemas about to be stored for a post.
		 *
		 * `gatherpress_rsvp_form_schemas` post meta is what every consumer
		 * reads to validate and persist custom fields, but this method is its
		 * only producer and it derives the set from the post's RSVP Form
		 * blocks. A post with no such block resolves to an empty set, which
		 * deletes the meta, so a schema written by anything other than the
		 * block editor is destroyed the next time the post is saved.
		 *
		 * This filter is how a consumer keeps its own schemas: return them
		 * alongside, or instead of, the block-derived set. The meta is only
		 * deleted when the filtered result is still empty, so returning
		 * anything non-empty keeps it.
		 *
		 * @example
		 *   Keep registration questions stored outside the block editor.
		 *
		 *   ```php
		 *   add_filter(
		 *       'gatherpress_rsvp_form_schemas',
		 *       function ( array $schemas, int $post_id ): array {
		 *           $mine = my_plugin_get_registration_schema( $post_id );
		 *
		 *           return $mine ? array_merge( $schemas, $mine ) : $schemas;
		 *       },
		 *       10,
		 *       2
		 *   );
		 *   ```
		 *
		 * @since 0.36.0
		 *
		 * @param array<string, mixed> $schemas Schemas derived from the post's RSVP Form blocks, keyed by form id.
		 * @param int                  $post_id The post being saved.
		 *
		 * @return array<string, mixed> The schemas to store, or an empty array to remove the meta.
		 */
		$schemas = (array) apply_filters( 'gatherpress_rsvp_form_schemas', $schemas, $post_id );

		if ( ! empty( $schemas ) ) {
			// Save schemas as post meta.
			update_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', $schemas );
		} else {
			// Remove schema meta if no RSVP forms found.
			delete_post_meta( $post_id, 'gatherpress_rsvp_form_schemas' );
		}
	}

	/**
	 * Extract form schemas from parsed blocks.
	 *
	 * Searches through blocks to find RSVP Form blocks and creates
	 * a separate schema for each form based on its position.
	 *
	 * @since 0.33.0
	 *
	 * @param array<int, array<string, mixed>> $blocks Array of parsed blocks.
	 *
	 * @return array<string, FormSchema> Array of form schemas keyed by form ID.
	 */
	private function extract_form_schemas_from_blocks( array $blocks ): array {
		$schemas = array();

		foreach ( $blocks as $index => $block ) {
			if ( self::BLOCK_NAME === $block['blockName'] ) {
				$form_id = 'form_' . $index;
				$fields  = $this->extract_form_fields_from_inner_blocks( $block['innerBlocks'] ?? array() );

				if ( ! empty( $fields ) ) {
					$schemas[ $form_id ] = array(
						'fields' => $fields,
						'hash'   => wp_hash( (string) wp_json_encode( $fields ) ),
					);
				}
			}

			// Recursively check inner blocks for nested RSVP forms.
			if ( ! empty( $block['innerBlocks'] ) ) {
				$nested_schemas = $this->extract_form_schemas_from_blocks( $block['innerBlocks'] );
				foreach ( $nested_schemas as $nested_form_id => $nested_schema ) {
					// Prefix nested forms with parent block index to maintain uniqueness.
					$prefixed_form_id             = $index . '_' . $nested_form_id;
					$schemas[ $prefixed_form_id ] = $nested_schema;
				}
			}
		}

		return $schemas;
	}

	/**
	 * Extract form fields from inner blocks of RSVP Form.
	 *
	 * Processes the inner blocks of an RSVP Form block to identify
	 * form field blocks and extract their configuration.
	 *
	 * @since 0.33.0
	 *
	 * @param array<int, array<string, mixed>> $inner_blocks Array of inner blocks.
	 *
	 * @return array<string, FieldConfig> Array of form field configurations keyed by field name.
	 */
	private function extract_form_fields_from_inner_blocks( array $inner_blocks ): array {
		$fields = array();

		foreach ( $inner_blocks as $inner_block ) {
			// Check for GatherPress form field blocks.
			if ( Form_Field::BLOCK_NAME === $inner_block['blockName'] ) {
				$attrs = $inner_block['attrs'] ?? array();

				if ( ! empty( $attrs['fieldName'] ) ) {
					$field_config = array(
						'name'        => sanitize_key( $attrs['fieldName'] ),
						'type'        => sanitize_text_field( $attrs['fieldType'] ?? 'text' ),
						'required'    => (bool) ( $attrs['required'] ?? false ),
						'label'       => sanitize_text_field( $attrs['label'] ?? '' ),
						'placeholder' => sanitize_text_field( $attrs['placeholder'] ?? '' ),
					);

					// Only carried when the author pinned one, so a schema
					// stays free of generated ids that change every render.
					$input_id = trim( sanitize_text_field( $attrs['inputId'] ?? '' ) );

					if ( '' !== $input_id ) {
						$field_config['input_id'] = $input_id;
					}

					// Add type-specific validation rules.
					switch ( $field_config['type'] ) {
						case 'email':
							$field_config['validation'] = 'email';
							break;
						case 'select':
						case 'radio':
							$field_config['options'] = $this->get_field_options( $attrs );
							break;
						case 'textarea':
							$field_config['max_length'] = intval( $attrs['maxLength'] ?? 1000 );
							break;
						default:
							// Nothing to see here. Other field types don't need special handling.
					}

					$fields[ $field_config['name'] ] = $field_config;
				}
			}

			// Recursively check inner blocks (e.g., group blocks containing form fields).
			if ( ! empty( $inner_block['innerBlocks'] ) ) {
				$nested_fields = $this->extract_form_fields_from_inner_blocks( $inner_block['innerBlocks'] );
				$fields        = array_merge( $fields, $nested_fields );
			}
		}

		return $fields;
	}

	/**
	 * Get sanitized options from form field attributes.
	 *
	 * Supports the current radioOptions attribute and the legacy options key.
	 *
	 * @since 0.36.0
	 *
	 * @param array<string, mixed> $attributes Form field attributes.
	 *
	 * @return string[] Sanitized option values.
	 */
	private function get_field_options( array $attributes ): array {
		$options = $attributes['radioOptions'] ?? $attributes['options'] ?? array();

		if ( isset( $attributes['radioOptions'] ) ) {
			$options = array_map(
				static function ( $option ): string {
					if ( ! is_array( $option ) ) {
						return sanitize_text_field( $option );
					}

					$value = $option['value'] ?? '';
					$value = '' === $value ? ( $option['label'] ?? '' ) : $value;
					return sanitize_text_field( $value );
				},
				(array) $options
			);
		} else {
			$options = array_map( 'sanitize_text_field', (array) $options );
		}

		return array_values(
			array_filter(
				$options,
				static function ( $option ): bool {
					return '' !== $option;
				}
			)
		);
	}

	/**
	 * Get the form schema ID for a specific RSVP Form block.
	 *
	 * Determines the position-based schema ID for this form block
	 * by parsing the content shown and finding its index.
	 *
	 * @since 0.33.0
	 * @since TBD    Parses the shown date's own content, for a date of a repeating event that has its own.
	 *
	 * @param int                  $post_id The post ID.
	 * @param array<string, mixed> $block   The current block being rendered.
	 *
	 * @return string The form schema ID (e.g., 'form_0', 'form_2', '4_form_1' for a nested form).
	 */
	private function get_form_schema_id( int $post_id, array $block ): string {
		$content = Schema_Source::content( $post_id );
		if ( '' === $content ) {
			return 'form_0'; // Fallback.
		}

		$blocks = array_values( parse_blocks( $content ) );

		return $this->find_form_schema_id_in_blocks( $blocks, $block ) ?? 'form_0';
	}

	/**
	 * Find the schema ID of the current form block in the blocks array.
	 *
	 * Recursively searches through blocks to find the current RSVP Form
	 * block. The ID is built the same way extract_form_schemas_from_blocks()
	 * builds it, so it names the schema stored for this form: `form_{index}`
	 * at the top level, prefixed with `{parent index}_` for each nesting level.
	 *
	 * @since 0.33.0
	 * @since 0.36.0 Renamed from find_form_index_in_blocks(), and returns the form schema ID rather than a block index.
	 *
	 * @param array<int, array<string, mixed>> $blocks       Array of parsed blocks.
	 * @param array<string, mixed>             $target_block The block we're looking for.
	 *
	 * @return string|null The form schema ID, or null when the form is not in the blocks.
	 */
	private function find_form_schema_id_in_blocks( array $blocks, array $target_block ): ?string {
		foreach ( $blocks as $index => $block ) {
			if (
				self::BLOCK_NAME === $block['blockName'] &&
				$this->blocks_match( $block, $target_block )
			) {
				return 'form_' . $index;
			}

			if ( ! empty( $block['innerBlocks'] ) ) {
				$nested_id = $this->find_form_schema_id_in_blocks( $block['innerBlocks'], $target_block );

				if ( null !== $nested_id ) {
					return $index . '_' . $nested_id;
				}
			}
		}

		return null;
	}

	/**
	 * Check if two blocks match based on their content.
	 *
	 * Compares blocks to determine if they are the same instance: their own
	 * markup, and the form fields their inner blocks hold. Forms with the same
	 * fields store the same schema, so either one's id fits both. Other inner
	 * blocks are left out, because Block Hooks can add them at render, and so
	 * are the form's own attributes, which can be filtered at render.
	 *
	 * @since 0.33.0
	 * @since 0.36.1 Also compares form fields. A block's innerHTML holds only its
	 *            wrapper, so two forms with the same wrapper and number of
	 *            fields matched each other.
	 *
	 * @param array<string, mixed> $block1 First block to compare.
	 * @param array<string, mixed> $block2 Second block to compare.
	 *
	 * @return bool True if blocks match.
	 */
	private function blocks_match( array $block1, array $block2 ): bool {
		return ( $block1['innerHTML'] ?? '' ) === ( $block2['innerHTML'] ?? '' )
			&& $this->extract_form_fields_from_inner_blocks( $block1['innerBlocks'] ?? array() )
				=== $this->extract_form_fields_from_inner_blocks( $block2['innerBlocks'] ?? array() );
	}

	/**
	 * Generate a unique form ID for RSVP redirect handling.
	 *
	 * The success redirect's anchor points at this id, so it is the same on
	 * every render of the page: built from the event and the form's schema
	 * id, with a numbered suffix when the form repeats on the page.
	 *
	 * @since 0.33.0
	 * @since 0.37.0 Built from the event and form schema id rather than uniqid().
	 *
	 * @param int    $post_id        The event post ID.
	 * @param string $form_schema_id The form's schema id.
	 *
	 * @return string Unique form ID.
	 */
	private function generate_form_id( int $post_id, string $form_schema_id ): string {
		$base    = sprintf( 'gatherpress_rsvp_%d_%s', $post_id, $form_schema_id );
		$form_id = $base;

		for ( $copy = 2; isset( $this->form_ids[ $form_id ] ); $copy++ ) {
			$form_id = $base . '-' . $copy;
		}

		$this->form_ids[ $form_id ] = true;

		return $form_id;
	}

	/**
	 * Process custom fields for form submissions.
	 *
	 * Validates and saves custom fields from form submissions
	 * using the same schema validation as the Ajax form handler.
	 *
	 * @since 0.33.0
	 *
	 * @param int $comment_id The comment ID of the RSVP.
	 *
	 * @return void
	 */
	public function process_custom_fields_for_form( int $comment_id ): void {
		$comment = get_comment( $comment_id );
		if ( ! $comment instanceof WP_Comment || ! Rsvp::is_comment_type( $comment ) ) {
			return;
		}

		$post_id        = (int) $comment->comment_post_ID;
		$form_schema_id = (string) Utility::get_http_input( INPUT_POST, self::SCHEMA_ID_FIELD );
		$fields         = $this->get_schema_fields( $post_id, $form_schema_id );

		// Process each custom field from the schema.
		foreach ( $fields as $field_name => $field_config ) {
			// Skip built-in fields.
			if ( in_array( $field_name, self::BUILT_IN_FIELDS, true ) ) {
				continue;
			}

			// get_http_input() returns '' for an absent field, never null.
			$field_value = Utility::get_http_input( INPUT_POST, $field_name );
			if ( '' === $field_value ) {
				continue;
			}

			// Validate and sanitize the field value using the same logic as the Ajax handler.
			$validated_value = $this->sanitize_custom_field_value( $field_value, $field_config );
			// update_comment_meta() unslashes, so slash to keep backslashes.
			if ( false !== $validated_value ) {
				update_comment_meta( $comment_id, 'gatherpress_custom_' . $field_name, wp_slash( $validated_value ) );
			}
		}
	}

	/**
	 * Get the custom field definitions for a stored form schema.
	 *
	 * @since 0.36.0
	 * @since TBD    Reads the schemas of the content shown for a date of a repeating event.
	 *
	 * @param int    $post_id        The event post ID the schema belongs to.
	 * @param string $form_schema_id The submitted form-schema id.
	 *
	 * The stored meta is whatever is in the database, so every level is
	 * type-checked. A schema that has been corrupted, hand-edited, or written
	 * by an older version yields no fields rather than a fatal downstream.
	 *
	 * @return array<string, mixed> The schema's field definitions, or an empty array when there are none.
	 * @phpstan-return array<string, FieldConfig>
	 */
	public function get_schema_fields( int $post_id, string $form_schema_id ): array {
		// Bail when the form-schema id is missing, when no schemas are stored
		// for this post, when the requested schema id isn't one of them, or
		// when the matched schema has no usable field definitions.
		$schemas = Schema_Source::schemas( $post_id );

		if ( '' === $form_schema_id
			|| ! is_array( $schemas )
			|| empty( $schemas[ $form_schema_id ]['fields'] )
			|| ! is_array( $schemas[ $form_schema_id ]['fields'] )
		) {
			return array();
		}

		/**
		 * Field definitions from the stored schema.
		 *
		 * Any field whose config is not an array is dropped, because callers
		 * pass each one to sanitize_custom_field_value(), which is typed
		 * `array $config`. Individual keys are still read defensively.
		 *
		 * @var array<string, FieldConfig> $fields
		 */
		$fields = array_filter( $schemas[ $form_schema_id ]['fields'], 'is_array' );

		return $fields;
	}

	/**
	 * Validate submitted values against a form schema's custom fields.
	 *
	 * Runs before the RSVP comment is created, so a submission that fails
	 * here is rejected outright rather than stored with answers missing.
	 *
	 * @since 0.36.0
	 * @since TBD    Reads the schemas of the content shown for a date of a repeating event.
	 *
	 * @param int                  $post_id        The event post ID the schema belongs to.
	 * @param string               $form_schema_id The submitted form-schema id.
	 * @param array<string, mixed> $values         Submitted values keyed by field name.
	 *
	 * @return array<string, string> Error messages keyed by field name. Empty when every value is acceptable.
	 */
	public function validate_custom_fields( int $post_id, string $form_schema_id, array $values ): array {
		$errors  = array();
		$schemas = Schema_Source::schemas( $post_id );

		// An event with no stored schemas has no custom fields to answer for.
		// A schema meta value that is not an array is corrupt rather than
		// absent, and there is nothing in it to enforce either.
		if ( ! is_array( $schemas ) || array() === $schemas ) {
			return $errors;
		}

		// The event defines at least one form, so the submission has to name
		// one of its schemas. Without this an unrecognized id resolves to no
		// fields, which skips every required answer on the form.
		if ( '' === $form_schema_id || ! isset( $schemas[ $form_schema_id ] ) ) {
			return array(
				self::SCHEMA_ID_FIELD => __(
					'This form could not be verified. Please reload the page and try again.',
					'gatherpress'
				),
			);
		}

		foreach ( $this->get_schema_fields( $post_id, $form_schema_id ) as $field_name => $field_config ) {
			// Skip built-in fields, which are validated by the RSVP form itself.
			if ( in_array( $field_name, self::BUILT_IN_FIELDS, true ) ) {
				continue;
			}

			$value    = $values[ $field_name ] ?? null;
			$required = ! empty( $field_config['required'] );

			// An explicit "0" is a real answer, so only null and '' count as unanswered.
			if ( null === $value || '' === $value ) {
				if ( $required ) {
					$errors[ $field_name ] = $this->get_required_message( $field_name, $field_config );
				}

				continue;
			}

			$sanitized = $this->sanitize_custom_field_value( $value, $field_config );

			if ( false === $sanitized ) {
				$errors[ $field_name ] = $this->get_field_error_message( $field_name, $field_config );

				continue;
			}

			// A required answer that sanitizes away, whitespace being the
			// usual case, is not an answer. An explicit "0" survives this
			// because it sanitizes to the string "0" rather than ''.
			if ( $required && '' === $sanitized ) {
				$errors[ $field_name ] = $this->get_required_message( $field_name, $field_config );
			}
		}

		return $errors;
	}

	/**
	 * Get the message for a required field that was left unanswered.
	 *
	 * @since 0.36.0
	 *
	 * @param string               $field_name   The field's name in the schema.
	 * @param array<string, mixed> $field_config The field configuration from the schema.
	 *
	 * @return string The message to show the submitter.
	 */
	private function get_required_message( string $field_name, array $field_config ): string {
		return sprintf(
			/* translators: %s: The form field's label. */
			__( '%s is required.', 'gatherpress' ),
			$this->get_field_label( $field_name, $field_config )
		);
	}

	/**
	 * Validate a traditional form submission's custom fields.
	 *
	 * Reads each value the same way the save path does, so validation and
	 * storage always see the same input.
	 *
	 * @since 0.36.0
	 *
	 * @param int    $post_id        The event post ID the schema belongs to.
	 * @param string $form_schema_id The submitted form-schema id.
	 *
	 * @return array<string, string> Error messages keyed by field name. Empty when every value is acceptable.
	 */
	public function validate_custom_fields_from_post( int $post_id, string $form_schema_id ): array {
		$values = array();

		foreach ( array_keys( $this->get_schema_fields( $post_id, $form_schema_id ) ) as $field_name ) {
			$values[ $field_name ] = Utility::get_http_input( INPUT_POST, (string) $field_name );
		}

		return $this->validate_custom_fields( $post_id, $form_schema_id, $values );
	}

	/**
	 * Get a field's display label, falling back to its name.
	 *
	 * @since 0.36.0
	 *
	 * @param string               $field_name   The field's name in the schema.
	 * @param array<string, mixed> $field_config The field configuration from the schema.
	 *
	 * @return string The label to show the submitter.
	 */
	private function get_field_label( string $field_name, array $field_config ): string {
		$label = trim( (string) ( $field_config['label'] ?? '' ) );

		return '' !== $label ? $label : $field_name;
	}

	/**
	 * Get the message explaining why a submitted value was rejected.
	 *
	 * @since 0.36.0
	 *
	 * @param string               $field_name   The field's name in the schema.
	 * @param array<string, mixed> $field_config The field configuration from the schema.
	 *
	 * @return string The message to show the submitter.
	 */
	private function get_field_error_message( string $field_name, array $field_config ): string {
		$label = $this->get_field_label( $field_name, $field_config );

		// A type that cannot fail sanitization never reaches here, so the
		// default arm covers an unknown or absent type rather than `text`.
		return match ( (string) ( $field_config['type'] ?? 'text' ) ) {
			'email' => sprintf(
				/* translators: %s: The form field's label. */
				__( '%s must be a valid email address.', 'gatherpress' ),
				$label
			),
			'url' => sprintf(
				/* translators: %s: The form field's label. */
				__( '%s must be a valid URL.', 'gatherpress' ),
				$label
			),
			'number' => sprintf(
				/* translators: %s: The form field's label. */
				__( '%s must be a number.', 'gatherpress' ),
				$label
			),
			'select', 'radio' => sprintf(
				/* translators: %s: The form field's label. */
				__( '%s must be one of the available choices.', 'gatherpress' ),
				$label
			),
			'textarea' => sprintf(
				/* translators: 1: The form field's label, 2: The maximum number of characters allowed. */
				__( '%1$s must be %2$s characters or fewer.', 'gatherpress' ),
				$label,
				number_format_i18n( (int) ( $field_config['max_length'] ?? 1000 ) )
			),
			default => sprintf(
				/* translators: %s: The form field's label. */
				__( '%s is not valid.', 'gatherpress' ),
				$label
			),
		};
	}

	/**
	 * Sanitize a custom field value against its configuration.
	 *
	 * Shared sanitization logic for both traditional and Ajax form submissions.
	 *
	 * @since 0.33.0
	 *
	 * The config is read from post meta, so individual keys are checked
	 * rather than assumed: a stored schema can carry the wrong type.
	 *
	 * @param mixed                $value  The field value to sanitize.
	 * @param array<string, mixed> $config The field configuration from the schema.
	 *
	 * @return mixed|false The sanitized value, or false if sanitization fails.
	 */
	public function sanitize_custom_field_value( $value, array $config ): mixed {
		// A REST submission carries a decoded JSON body, so a field can arrive
		// as an array or an object. The sanitizers below take strings and
		// raise a TypeError on anything else, so reject it as a bad answer.
		// Null is left alone: the required check below is what answers for it.
		if ( null !== $value && ! is_scalar( $value ) ) {
			return false;
		}

		// Handle required field validation. An explicit "0" is a real option
		// value (the schema preserves it), not an empty submit.
		if ( ! empty( $config['required'] ) && ( null === $value || '' === $value ) ) {
			return false;
		}

		// A scalar is still not a string: a JSON body can carry a bool or a
		// number, and the sanitizers below only take strings. Cast once, after
		// the requiredness check has had the raw value.
		$value = (string) $value;

		// Handle type-specific validation; assign to $result so the switch is a
		// dispatch (one return) rather than a 7-arm return chain.
		$result = false;

		switch ( (string) ( $config['type'] ?? 'text' ) ) {
			case 'email':
				$sanitized = sanitize_email( $value );
				$result    = is_email( $sanitized ) ? $sanitized : false;
				break;

			case 'url':
				$sanitized = esc_url_raw( $value );
				$result    = filter_var( $sanitized, FILTER_VALIDATE_URL ) ? $sanitized : false;
				break;

			case 'number':
				$result = is_numeric( $value ) ? floatval( $value ) : false;
				break;

			case 'select':
			case 'radio':
				// `??` only covers a null options key. A stored schema can
				// carry a scalar there, which in_array() rejects with a
				// TypeError rather than a false.
				$options   = $config['options'] ?? array();
				$sanitized = sanitize_text_field( $value );
				$result    = is_array( $options ) && in_array( $sanitized, $options, true ) ? $sanitized : false;
				break;

			case 'checkbox':
				$result = ! empty( $value ) ? 1 : 0;
				break;

			case 'textarea':
				$sanitized  = sanitize_textarea_field( $value );
				$max_length = (int) ( $config['max_length'] ?? 1000 );
				$result     = strlen( $sanitized ) <= $max_length ? $sanitized : false;
				break;

			case 'text':
			default:
				$result = sanitize_text_field( $value );
				break;
		}

		return $result;
	}

	/**
	 * Process form field attributes for RSVP Form fields.
	 *
	 * Sets the max attribute for guest count fields based on event settings.
	 *
	 * @since 0.33.0
	 *
	 * @param string               $block_content The block content.
	 * @param array<string, mixed> $block         The block data.
	 *
	 * @return string The processed block content.
	 */
	public function process_form_field_attributes( string $block_content, array $block ): string {
		// Get the correct post ID using override logic.
		$block_instance = Setup::get_instance();
		$post_id        = $block_instance->get_post_id( $block );

		// Get max guest limit from event settings.
		$guest_limit = get_post_meta( $post_id, 'gatherpress_guest_limit', true );

		// Only process if max guest limit is numeric.
		if ( ! is_numeric( $guest_limit ) ) {
			return $block_content;
		}

		// Set max attribute on guest count input fields.
		$tag = new WP_HTML_Tag_Processor( $block_content );

		while ( $tag->next_tag( array( 'tag_name' => 'input' ) ) ) {
			$name_attr = $tag->get_attribute( 'name' );

			if ( 'gatherpress_rsvp_form_guests' === $name_attr ) {
				$tag->set_attribute( 'max', (string) $guest_limit );
			}
		}

		return $tag->get_updated_html();
	}

	/**
	 * The hidden input naming the date of a repeating event the form RSVPs for.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return string The input, or an empty string for an event whose RSVPs aren't kept per date.
	 */
	private function date_field( int $post_id ): string {
		$date = Occurrence_Link::get_instance()->resolve( $post_id );

		return null === $date
			? ''
			: sprintf(
				'<input type="hidden" name="%s" value="%s">',
				esc_attr( Occurrence_Link::FORM_FIELD ),
				esc_attr( $date )
			);
	}
}
