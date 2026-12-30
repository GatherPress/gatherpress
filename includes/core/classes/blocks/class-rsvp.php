<?php
/**
 * The "RSVP" class manages the RSVP block and its variations,
 * primarily transforming block content and preparing it for output.
 *
 * @package GatherPress\Core
 * @since 0.33.0
 */

namespace GatherPress\Core\Blocks;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Blocks\Form_Field;
use GatherPress\Core\Blocks\General_Block;
use GatherPress\Core\Blocks\Rsvp\Window_Date;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Rsvp as Core_Rsvp;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Rsvp\Setup as Rsvp_Setup;
use GatherPress\Core\Rsvp\Window;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use WP_HTML_Processor;
use WP_HTML_Tag_Processor;

/**
 * Class responsible for managing the "RSVP" block and its variations,
 * including dynamic transformations and enhancements for interactive functionality.
 *
 * @since 0.33.0
 */
final class Rsvp {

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
	const BLOCK_NAME = 'gatherpress/rsvp';

	/**
	 * Query arg the RSVP endpoint adds to its redirect when an RSVP sent without JavaScript fails.
	 *
	 * Its value is the event's post ID, so only that event's RSVP blocks show the error.
	 *
	 * @since 0.37.0
	 * @var string
	 */
	const ERROR_QUERY_ARG = 'gatherpress_rsvp_error';

	/**
	 * Follows the event's ID in the error query argument when it doesn't allow the anonymous RSVP asked for.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const ANONYMOUS_ERROR_SUFFIX = '-anonymous';

	/**
	 * Query arg a magic link adds to its redirect after it confirms an RSVP.
	 *
	 * Its value is the RSVP's comment ID, so only blocks showing that RSVP show the confirmation.
	 *
	 * @since TBD
	 * @var string
	 */
	const CONFIRMED_QUERY_ARG = 'gatherpress_rsvp_confirmed';

	/**
	 * RSVP blocks rendered so far in this request, counted per event.
	 *
	 * @since 0.37.0
	 * @var array<int, int>
	 */
	private array $render_counts = array();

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

		add_filter( $render_block_hook, array( $this, 'transform_block_content' ), 10, 2 );
		add_filter( $render_block_hook, array( $this, 'apply_rsvp_button_interactivity' ) );
		// Priority 11 ensures this runs after transform_block_content which modifies the block structure.
		add_filter( $render_block_hook, array( $this, 'apply_guest_count_watch' ), 11 );
		// Priority 9 ensures this runs before transform_block_content to properly register form field hooks.
		add_filter( $render_block_hook, array( $this, 'apply_guests_input_interactivity' ), 9 );
		// Priority 12 so the RSVP buttons and fields already carry their interactivity attributes.
		add_filter( $render_block_hook, array( $this, 'submit_rsvp_without_javascript' ), 12, 2 );

		// Add hooks for conditional form field processing.
		$general_block = General_Block::get_instance();
		add_filter( $render_block_hook, array( $general_block, 'process_guests_field' ), 10, 2 );
		add_filter( $render_block_hook, array( $general_block, 'process_anonymous_field' ), 10, 2 );
	}

	/**
	 * Dynamically transforms and renders the content of the RSVP block and its inner blocks.
	 *
	 * This method processes the RSVP block content, applying dynamic attributes and interactivity
	 * settings. It also handles the rendering of inner blocks based on the current RSVP status
	 * and ensures proper serialization of inner block states for persistence. The method
	 * dynamically adjusts the block content based on the event's status (e.g., past or active).
	 *
	 * Key functionalities:
	 * - Adds `data-wp-interactive` attributes for interactivity.
	 * - Dynamically renders and serializes inner blocks for each RSVP status.
	 * - Ensures proper markup updates based on the RSVP status and event state.
	 * - Marks the disabled buttons of the past, canceled, not open yet and closed templates as unavailable.
	 *
	 * @since 0.33.0
	 * @since TBD    Carries the occurrence of a repeating event.
	 *
	 * @param string               $block_content The original HTML content of the block.
	 * @param array<string, mixed> $block         An associative array containing block data, including `blockName`
	 *                                            and `attrs`.
	 *
	 * @return string The updated block content with dynamically rendered inner blocks and attributes.
	 */
	public function transform_block_content( string $block_content, array $block ): string {
		$block_instance = Setup::get_instance();
		$post_id        = $block_instance->get_post_id( $block );

		// Validate that the post type supports RSVP and the viewer could open the
		// event: Event::is_viewable() does not ask about a password.
		if (
			! post_type_supports( (string) get_post_type( $post_id ), Core_Rsvp::SUPPORT ) ||
			! Event::is_viewable( $post_id ) ||
			post_password_required( $post_id )
		) {
			return '';
		}

		$rsvp = new Core_Rsvp( $post_id );

		if ( ! $rsvp->is_enabled() ) {
			return '';
		}

		$user_identifier = Rsvp_Setup::get_instance()->get_user_identifier( $post_id );
		$window          = $rsvp->window();
		$is_held_back    = '' !== $window->message();
		$statuses        = $this->get_statuses( $block );
		$window_markup   = $is_held_back
			? $this->render_window_state( $statuses[ $window->state() ] ?? null, $window )
			: '';

		unset( $statuses[ Window::NOT_OPEN_YET ], $statuses[ Window::CLOSED ] );

		// Outside the RSVP window, the block says when RSVPs open or closed, unless the viewer has a place to manage.
		if ( $is_held_back && ! $rsvp->is_open_to( $user_identifier ) ) {
			return $block_instance->replace_content( $block_content, $window_markup );
		}

		$event = new Event( $post_id );
		$tag   = new WP_HTML_Tag_Processor( $block_content );

		if ( $tag->next_tag() ) {
			/**
			 * Dynamically render inner blocks based on the saved RSVP status.
			 *
			 * This ensures that the block correctly renders the inner blocks
			 * for the currently selected RSVP status and updates the serialized
			 * inner blocks attribute. It addresses the issue of inner blocks
			 * not persisting properly when switching between statuses.
			 *
			 * The method generates dynamic markup for all statuses, wrapping each
			 * rendered inner block set in a container with a `data-rsvp-status`
			 * attribute.
			 */
			$user_data = $rsvp->get( $user_identifier ) ?? array();

			$filtered_data   = array_intersect_key(
				$user_data,
				array_flip( array( 'status', 'guests', 'anonymous' ) )
			);
			$filtered_status = ! empty( $filtered_data['status'] ) ? $filtered_data['status'] : 'no_status';

			if ( ( new Event_Status( $post_id ) )->is_canceled() ) {
				$inner_blocks_markup = $this->mark_disabled_buttons(
					do_blocks( $statuses['canceled'] ?? $this->get_default_canceled_template() )
				);
			} elseif ( $event->has_event_past() ) {
				$inner_blocks_markup = $this->mark_disabled_buttons(
					do_blocks( $statuses['past'] ?? '' )
				);
			} else {
				unset( $statuses['past'], $statuses['canceled'] );
				// Render inner blocks for all statuses.
				$inner_blocks_markup = '';

				$confirmation = $this->get_confirmation_markup(
					(int) ( $user_data['comment_id'] ?? 0 ),
					$filtered_status
				);

				foreach ( $statuses as $status => $serialized_inner_block ) {
					$is_current           = $status === $filtered_status;
					$inner_blocks_markup .= sprintf(
						'<div class="%s" data-rsvp-status="%s">%s%s</div>',
						esc_attr( $is_current ? '' : 'gatherpress--is-hidden' ),
						esc_attr( $status ),
						$is_current ? $confirmation : '',
						do_blocks( $serialized_inner_block )
					);
				}

				if ( $is_held_back ) {
					$inner_blocks_markup .= $this->get_window_status( $window, $window_markup );
				}

				// Set dynamic attributes for interactivity.
				$tag->set_attribute( 'data-wp-interactive', 'gatherpress' );
				$context = Occurrence_Link::get_instance()->context( $post_id );
				$tag->set_attribute( 'data-wp-context', wp_json_encode( $context ) );
				$tag->set_attribute( 'data-user-details', wp_json_encode( $filtered_data ) );
				$tag->set_attribute( 'data-wp-watch', 'callbacks.renderRsvpBlock' );
			}

			// Get the updated block content.
			$block_content = $tag->get_updated_html();

			// @todo: Replace this workaround with a method to properly update inner blocks
			// when https://github.com/WordPress/gutenberg/issues/60397 is resolved.
			preg_match( '/<div\b[^>]*>/i', $block_content, $matches );

			// Use the matched opening <div> tag or fallback to a generic <div>.
			$opening_div = $matches[0] ?? '<div>';

			// Close the block with a standard </div>.
			$closing_div = '</div>';

			// Construct the updated block content with the new inner blocks markup.
			$block_content = $opening_div . $inner_blocks_markup . $closing_div;
		}

		return $block_content;
	}

	/**
	 * Builds the confirmation the RSVP block shows after a magic link.
	 *
	 * The magic link redirects with the RSVP's comment ID (see
	 * `Rsvp\Setup::get_token_landing_url()`), so RSVP blocks of other events,
	 * or of other occurrences of a repeating event, show nothing, and neither does
	 * the block of another person's session. The message follows the RSVP's
	 * current status, which a full event can change to the waiting list on
	 * approval, and shows only for attending or the waiting list, so a
	 * hand-edited URL confirms nothing the person does not have. It goes
	 * inside the container of that status, which the view script hides when
	 * the person changes the RSVP, and the script then removes the message.
	 * The script also moves focus to it, so screen readers read it.
	 *
	 * @since TBD
	 *
	 * @param int    $comment_id The comment ID of the RSVP the block shows, or 0 without one.
	 * @param string $status     The RSVP's status.
	 *
	 * @return string The confirmation markup, or an empty string.
	 */
	private function get_confirmation_markup( int $comment_id, string $status ): string {
		if ( Utility::get_http_input( INPUT_GET, self::CONFIRMED_QUERY_ARG ) !== (string) $comment_id ) {
			return '';
		}

		$messages = array(
			'attending'    => __( 'Your RSVP is confirmed. You are attending.', 'gatherpress' ),
			'waiting_list' => __(
				'Your RSVP is confirmed. The event is full, so you are on the waiting list.',
				'gatherpress'
			),
		);

		if ( ! isset( $messages[ $status ] ) ) {
			return '';
		}

		return sprintf(
			'<p class="gatherpress-rsvp__notice gatherpress-rsvp__confirmation" tabindex="-1"'
			. ' data-wp-init="callbacks.focusRsvpConfirmation">%s</p>',
			esc_html( $messages[ $status ] )
		);
	}

	/**
	 * The inner blocks saved for each RSVP status.
	 *
	 * The status selected in the editor keeps its blocks as the block's own
	 * inner blocks, and the others keep theirs in an attribute.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $block The parsed block.
	 *
	 * @return array<string, string> The serialized blocks, keyed by status.
	 */
	private function get_statuses( array $block ): array {
		$attributes = $block['attrs'] ?? array();
		$selected   = $attributes['selectedStatus'] ?? 'no_status';
		$statuses   = json_decode( $attributes['serializedInnerBlocks'] ?? '', true );
		$statuses   = is_array( $statuses ) ? $statuses : array();

		$statuses[ $selected ] = serialize_blocks( $block['innerBlocks'] ?? array() );

		return $statuses;
	}

	/**
	 * Renders what the block shows before RSVPs open, or after they close.
	 *
	 * @since TBD
	 *
	 * @param string|null $blocks The status's serialized blocks, or null for a block saved before it had one.
	 * @param Window      $window The event's RSVP window.
	 *
	 * @return string The HTML.
	 */
	private function render_window_state( ?string $blocks, Window $window ): string {
		if ( null === $blocks ) {
			return Setup::get_instance()->get_window_markup( $window );
		}

		return $this->mark_disabled_buttons( ( new Window_Date( $window ) )->fill( do_blocks( $blocks ) ) );
	}

	/**
	 * The status shown to someone who gives up their place outside the RSVP window.
	 *
	 * They can't take the place back then, so the view script shows this
	 * instead of a status that offers it, and warns them before they cancel.
	 *
	 * @since TBD
	 *
	 * @param Window $window The event's RSVP window.
	 * @param string $markup What the block shows in its state.
	 *
	 * @return string The hidden status.
	 */
	private function get_window_status( Window $window, string $markup ): string {
		return sprintf(
			'<div class="gatherpress--is-hidden" data-rsvp-status="%s" data-cancel-warning="%s">%s</div>',
			esc_attr( $window->state() ),
			esc_attr( $window->cancel_warning() ),
			$markup
		);
	}

	/**
	 * Adds interactivity to RSVP buttons within the block content.
	 *
	 * This method scans the block content for elements with the class
	 * `gatherpress-rsvp--trigger-update`. If such an element is found, it checks for a
	 * nested `<a>` or `<button>` tag. The appropriate attributes for interactivity
	 * are added to either the nested tag or the containing element if no nested tag
	 * exists.
	 *
	 * @since 0.33.0
	 *
	 * @param string $block_content The original block content as a string.
	 *
	 * @return string The modified block content with interactivity attributes added.
	 */
	public function apply_rsvp_button_interactivity( string $block_content ): string {
		$tag = new WP_HTML_Tag_Processor( $block_content );

		// Process only tags with the specific class 'gatherpress-rsvp--trigger-update'.
		$rsvp_class = 'gatherpress-rsvp--trigger-update';

		while ( $tag->next_tag() ) {
			$class_attr = $tag->get_attribute( 'class' );

			// str_contains is used here to match BEM modifiers that extend the base class.
			// For example, 'gatherpress-rsvp--trigger-update__attending' includes the base class as a prefix.
			// A valueless attribute reads back as true.
			if ( is_string( $class_attr ) && str_contains( $class_attr, $rsvp_class ) ) {
				/**
				 * Class names split on whitespace.
				 *
				 * @var list<string> $classes A literal pattern cannot fail, so preg_split() never returns false.
				 */
				$classes = preg_split( '/\s+/', trim( $class_attr ) );

				$statuses       = array( 'attending', 'waiting-list', 'not-attending' );
				$matched_status = null;

				foreach ( $statuses as $status ) {
					$target_class = sprintf( '%s__%s', $rsvp_class, $status );
					if ( in_array( $target_class, $classes, true ) ) {
						$matched_status = $status;
						break;
					}
				}

				// Check if current element is an anchor or button.
				$is_actionable_element = in_array( $tag->get_tag(), array( 'A', 'BUTTON' ), true );

				if ( ! $is_actionable_element ) {
					// If not, check if the next element is an anchor or button.
					// @phpstan-ignore-next-line.
					$is_actionable_element = $tag->next_tag() &&
					in_array( $tag->get_tag(), array( 'A', 'BUTTON' ), true );
				}

				// A control marked unavailable by mark_disabled_buttons() stays
				// out of the Tab order and takes no click handler.
				$target_found = $is_actionable_element && 'true' !== $tag->get_attribute( 'aria-disabled' );

				// Apply RSVP attributes if target was found.
				if ( $target_found ) {
					// Links only get role="button", others get full keyboard handling.
					if ( 'A' === $tag->get_tag() ) {
						$tag->set_attribute( 'role', 'button' ); // For links acting as buttons.
					} else {
						$tag->set_attribute( 'tabindex', '0' );
						$tag->set_attribute( 'role', 'button' );
					}

					$tag->set_attribute( 'data-wp-interactive', 'gatherpress' );
					$tag->set_attribute( 'data-wp-on--click', 'actions.updateRsvp' );

					if ( ! empty( $matched_status ) ) {
						$tag->set_attribute( 'data-set-status', str_replace( '-', '_', $matched_status ) );
					}
				}
			}
		}

		return $tag->get_updated_html();
	}

	/**
	 * Marks the disabled buttons of a past or canceled event's RSVP template as unavailable.
	 *
	 * The default past and canceled templates hold a Button block with the
	 * `gatherpress--is-disabled` class, which only changes the pointer. The
	 * button inside still takes keyboard focus and announces itself as an
	 * operable button that does nothing. This adds `aria-disabled="true"` and
	 * `tabindex="-1"`, as the plugin does for its other disabled controls, so
	 * a screen reader announces the button as unavailable and Tab skips it.
	 * It runs on the rendered markup, so templates already saved in events
	 * get it too.
	 *
	 * @since 0.37.0
	 *
	 * @param string $markup The rendered inner blocks of the RSVP block.
	 *
	 * @return string The markup with its disabled buttons marked.
	 */
	private function mark_disabled_buttons( string $markup ): string {
		$processor = WP_HTML_Processor::create_fragment( $markup );

		$controls = array( 'A', 'BUTTON' );
		// Depths of the disabled elements that enclose the current tag. The
		// Button block puts the class on a wrapper, so a control can be any
		// descendant of a disabled element, but never a tag after it.
		$disabled_depths = array();

		while ( $processor?->next_tag() ) {
			$depth = $processor->get_current_depth();

			while ( ! empty( $disabled_depths ) && end( $disabled_depths ) >= $depth ) {
				array_pop( $disabled_depths );
			}

			$is_disabled = $processor->has_class( 'gatherpress--is-disabled' );
			$is_control  = in_array( $processor->get_tag(), $controls, true );

			if ( $is_control && ( $is_disabled || ! empty( $disabled_depths ) ) ) {
				$processor->set_attribute( 'aria-disabled', 'true' );
				$processor->set_attribute( 'tabindex', '-1' );
			}

			if ( $is_disabled ) {
				$disabled_depths[] = $depth;
			}
		}

		return $processor?->get_updated_html() ?? $markup;
	}

	/**
	 * The canceled template for an RSVP block saved before it had one.
	 *
	 * Matches the editor's default canceled template, a disabled button.
	 *
	 * @since 0.37.0
	 *
	 * @return string The serialized blocks.
	 */
	private function get_default_canceled_template(): string {
		return sprintf(
			'<!-- wp:buttons {"align":"center","layout":{"type":"flex","justifyContent":"center"}} -->'
			. '<div class="wp-block-buttons aligncenter">'
			. '<!-- wp:button {"tagName":"button","className":"gatherpress--is-disabled"} -->'
			. '<div class="wp-block-button gatherpress--is-disabled">'
			. '<button type="button" class="wp-block-button__link wp-element-button">%s</button>'
			. '</div><!-- /wp:button --></div><!-- /wp:buttons -->',
			esc_html_x( 'Canceled', 'Button label for canceled RSVP', 'gatherpress' )
		);
	}

	/**
	 * Lets the RSVP block save an RSVP when JavaScript is unavailable.
	 *
	 * The block gets a hidden POST form for the RSVP REST endpoint, and the
	 * RSVP buttons and fields join it through their `form` attribute, so the
	 * markup around them stays as it is. Each button submits the status it
	 * would send with JavaScript. The endpoint redirects back to this block
	 * (see `Rsvp\Rest_Api::redirect_rsvp_form_submission()`), which then
	 * renders the new status. With JavaScript, the click handlers cancel the
	 * submission.
	 *
	 * Logged-out visitors get the Login modal instead, and a past or
	 * canceled event, or one outside its RSVP window, takes none, so none of
	 * them gets the form.
	 *
	 * @since 0.37.0
	 *
	 * @param string               $block_content The RSVP block's HTML.
	 * @param array<string, mixed> $block         The parsed block data.
	 *
	 * @return string The HTML, able to save an RSVP without JavaScript.
	 */
	public function submit_rsvp_without_javascript( string $block_content, array $block ): string {
		$post_id         = Setup::get_instance()->get_post_id( $block );
		$user_identifier = Rsvp_Setup::get_instance()->get_user_identifier( $post_id );
		$tag             = new WP_HTML_Tag_Processor( $block_content );
		$has_wrapper     = $tag->next_tag();

		if (
			! $has_wrapper
			|| ! Utility::is_page_request()
			|| ! $user_identifier
			|| ( new Event( $post_id ) )->has_event_past()
			|| ( new Event_Status( $post_id ) )->is_canceled()
			|| ! ( new Core_Rsvp( $post_id ) )->is_open_to( $user_identifier )
		) {
			return $block_content;
		}

		$this->render_counts[ $post_id ] = ( $this->render_counts[ $post_id ] ?? 0 ) + 1;

		$suffix    = sprintf( '%d-%d', $post_id, $this->render_counts[ $post_id ] );
		$form_id   = sprintf( 'gatherpress-rsvp-form-%s', $suffix );
		$user_data = ( new Core_Rsvp( $post_id ) )->get( $user_identifier ) ?? array();
		$status    = ! empty( $user_data['status'] ) ? (string) $user_data['status'] : 'no_status';
		$anchor    = $tag->get_attribute( 'id' );

		// A valueless attribute reads back as true.
		if ( ! is_string( $anchor ) || '' === trim( $anchor ) ) {
			$anchor = sprintf( 'gatherpress-rsvp-%s', $suffix );

			$tag->set_attribute( 'id', $anchor );
		}

		$in_current_status = false;

		// Every status container has its own copy of the fields, and a form submits
		// hidden fields too, so only the shown container's elements join the form.
		while ( $tag->next_tag() ) {
			$container_status = $tag->get_attribute( 'data-rsvp-status' );

			if ( is_string( $container_status ) ) {
				$in_current_status = $status === $container_status;
			} elseif ( $in_current_status ) {
				$this->join_rsvp_form( $tag, $form_id, $status, $user_data );
			}
		}

		$block_content = $tag->get_updated_html();
		$markup        = $this->get_rsvp_form( $form_id, $post_id, $status, $anchor );

		$error = match ( Utility::get_http_input( INPUT_GET, self::ERROR_QUERY_ARG ) ) {
			(string) $post_id => __( 'Your RSVP could not be saved. Please try again.', 'gatherpress' ),
			$post_id . self::ANONYMOUS_ERROR_SUFFIX => __(
				// phpcs:ignore Generic.Files.LineLength.TooLong
				'This event doesn’t allow anonymous RSVPs, so your RSVP was not saved. If you RSVP now, your name will be shown.',
				'gatherpress'
			),
			default => '',
		};

		if ( '' !== $error ) {
			$markup .= sprintf( '<p class="gatherpress-rsvp__notice" role="alert">%s</p>', esc_html( $error ) );
		}

		// The block's opening tag ends at its first `>`; the processor escapes any inside attribute values.
		return substr_replace( $block_content, $markup, (int) strpos( $block_content, '>' ) + 1, 0 );
	}

	/**
	 * Connects one element of the RSVP block to its no-JavaScript form.
	 *
	 * - An RSVP button submits the status its `data-set-status` names, or
	 *   the one it toggles to: Attending from no status or Not Attending,
	 *   otherwise Not Attending, as the view script does.
	 * - A close button submits the current status, so a guest count or
	 *   anonymity change is saved. With JavaScript those save as they are
	 *   made. Before the visitor has an RSVP, closing saves nothing.
	 * - The guest count and anonymity fields join the form, showing the
	 *   saved values.
	 *
	 * @since 0.37.0
	 *
	 * @param WP_HTML_Tag_Processor $tag       Processor positioned on the element.
	 * @param string                $form_id   The id of the RSVP block's form.
	 * @param string                $status    The visitor's current RSVP status.
	 * @param array<string, mixed>  $user_data The visitor's saved RSVP.
	 *
	 * @return void
	 */
	private function join_rsvp_form(
		WP_HTML_Tag_Processor $tag,
		string $form_id,
		string $status,
		array $user_data
	): void {
		$is_button  = 'BUTTON' === $tag->get_tag();
		$field_name = $tag->get_attribute( 'name' );

		if ( $is_button && 'actions.updateRsvp' === $tag->get_attribute( 'data-wp-on--click' ) ) {
			$set_status = $tag->get_attribute( 'data-set-status' );
			$is_out     = in_array( $status, array( 'no_status', 'not_attending' ), true );
			$new_status = $is_out ? 'attending' : 'not_attending';

			if ( is_string( $set_status ) && '' !== $set_status ) {
				$new_status = $set_status;
			}

			$this->submit_rsvp_status( $tag, $form_id, $new_status );
		} elseif ( $is_button && 'no_status' !== $status && null !== $tag->get_attribute( 'data-close-modal' ) ) {
			$this->submit_rsvp_status( $tag, $form_id, $status );
		} elseif ( 'gatherpress_rsvp_guests' === $field_name ) {
			$tag->set_attribute( 'form', $form_id );
			$tag->set_attribute( 'value', (string) intval( $user_data['guests'] ?? 0 ) );
		} elseif ( 'gatherpress_rsvp_anonymous' === $field_name ) {
			$tag->set_attribute( 'form', $form_id );
			$tag->set_attribute( 'checked', ! empty( $user_data['anonymous'] ) );
		}
	}

	/**
	 * Makes a button submit the RSVP block's form with the given status.
	 *
	 * @since 0.37.0
	 *
	 * @param WP_HTML_Tag_Processor $tag     Processor positioned on the button.
	 * @param string                $form_id The id of the RSVP block's form.
	 * @param string                $status  The RSVP status to submit.
	 *
	 * @return void
	 */
	private function submit_rsvp_status( WP_HTML_Tag_Processor $tag, string $form_id, string $status ): void {
		$tag->set_attribute( 'type', 'submit' );
		$tag->set_attribute( 'form', $form_id );
		$tag->set_attribute( 'name', 'status' );
		$tag->set_attribute( 'value', $status );
	}

	/**
	 * Builds the hidden form the RSVP block posts to the RSVP REST endpoint.
	 *
	 * The endpoint redirects back to the block's id, with the modal and any
	 * dropdown closed. A logged-in viewer sends the REST nonce; a magic-link
	 * session is authorized by its cookie, as it is with JavaScript.
	 *
	 * @since 0.37.0
	 * @since TBD    Carries the occurrence of a repeating event.
	 *
	 * @param string $form_id The form's id.
	 * @param int    $post_id The event's post ID.
	 * @param string $status  The visitor's current RSVP status.
	 * @param string $anchor  The RSVP block's id.
	 *
	 * @return string The form's HTML.
	 */
	private function get_rsvp_form( string $form_id, int $post_id, string $status, string $anchor ): string {
		$fields = array(
			'post_id'              => (string) $post_id,
			'gatherpress_redirect' => Utility::get_current_url(
				array(
					Modal_Manager::OPEN_QUERY_ARG,
					Dropdown::OPEN_QUERY_ARG,
					self::ERROR_QUERY_ARG,
					self::CONFIRMED_QUERY_ARG,
				)
			) . '#' . $anchor,
		);

		if ( is_user_logged_in() ) {
			$fields['_wpnonce'] = wp_create_nonce( 'wp_rest' );
		}

		$recurrence_id = Occurrence_Link::get_instance()->resolve( $post_id );

		if ( null !== $recurrence_id ) {
			$fields['recurrence_id'] = $recurrence_id;
		}

		$html = '';

		// Enter in the guest count submits the form's first button, which keeps the current status.
		if ( 'no_status' !== $status ) {
			$html .= sprintf(
				'<button type="submit" name="status" value="%s" tabindex="-1"></button>',
				esc_attr( $status )
			);
		}

		foreach ( $fields as $name => $value ) {
			$html .= sprintf( '<input type="hidden" name="%s" value="%s">', esc_attr( $name ), esc_attr( $value ) );
		}

		return sprintf(
			'<form id="%s" method="post" action="%s" hidden>%s</form>',
			esc_attr( $form_id ),
			esc_url( rest_url( sprintf( '%s/event/rsvp', GATHERPRESS_REST_NAMESPACE ) ) ),
			$html
		);
	}

	/**
	 * Adds a data-wp-watch attribute to the Guest Count Display Block.
	 *
	 * This method processes the block content of the Guest Count Display Block and
	 * adds the `data-wp-watch` attribute to enable dynamic updates using the
	 * specified callback.
	 *
	 * @since 0.33.0
	 *
	 * @param string $block_content The original block content.
	 *
	 * @return string The modified block content with the data-wp-watch attribute applied.
	 */
	public function apply_guest_count_watch( string $block_content ): string {
		$tag = new WP_HTML_Tag_Processor( $block_content );

		$tag->next_tag();

		$user_details_attr = $tag->get_attribute( 'data-user-details' );

		$user_details = ( is_string( $user_details_attr ) && ! empty( $user_details_attr ) ) ?
			json_decode( $user_details_attr, true ) :
			array();

		while ( $tag->next_tag() ) {
			$class_attr = $tag->get_attribute( 'class' );

			if ( Utility::has_css_class( $class_attr, 'wp-block-gatherpress-rsvp-guest-count-display' ) ) {
				$tag->set_attribute( 'data-wp-watch', 'callbacks.updateGuestCountDisplay' );

				if ( empty( $user_details['guests'] ) ) {
					$tag->set_attribute( 'class', $class_attr . ' gatherpress--is-hidden' );
				}
			}
		}

		return $tag->get_updated_html();
	}

	/**
	 * Apply interactivity attributes to guest count form field.
	 *
	 * Processes form-field blocks within RSVP blocks, applying the guest count form field callback.
	 *
	 * @since 0.33.0
	 *
	 * @param string $block_content The block content to modify.
	 *
	 * @return string The modified block content with form field callbacks applied.
	 */
	public function apply_guests_input_interactivity( string $block_content ): string {
		// Apply form field callback for any form-field blocks within this RSVP block.
		$form_field_hook = sprintf( 'render_block_%s', Form_Field::BLOCK_NAME );

		add_filter( $form_field_hook, array( $this, 'handle_rsvp_form_fields' ), 10, 2 );

		return $block_content;
	}

	/**
	 * Handle RSVP-related form field rendering.
	 *
	 * Processes form-field blocks with RSVP-specific field names to either
	 * remove the field (if not permitted) or apply interactivity attributes.
	 *
	 * @since 0.33.0
	 *
	 * @param string               $block_content The form field block content.
	 * @param array<string, mixed> $block         The block data including attributes.
	 *
	 * @return string The modified block content or empty string if field should be hidden.
	 */
	public function handle_rsvp_form_fields( string $block_content, array $block ): string {
		$attributes = $block['attrs'] ?? array();
		$field_name = $attributes['fieldName'] ?? '';

		// Get the correct post ID for remaining logic.
		$block_instance = Setup::get_instance();
		$post_id        = $block_instance->get_post_id( $block );

		// Handle guest count field interactivity.
		if ( 'gatherpress_rsvp_guests' === $field_name ) {
			$rsvp        = new Core_Rsvp( $post_id );
			$is_closed   = Window::CLOSED === $rsvp->window()->state();
			$guest_limit = $rsvp->guest_limit_for( Rsvp_Setup::get_instance()->get_user_identifier( $post_id ) );

			// Apply interactivity attributes and max limit for guest count.
			$tag = new WP_HTML_Tag_Processor( $block_content );

			while ( $tag->next_tag( array( 'tag_name' => 'input' ) ) ) {
				$name_attr = $tag->get_attribute( 'name' );

				if ( 'gatherpress_rsvp_guests' === $name_attr ) {
					$tag->set_attribute( 'data-wp-interactive', 'gatherpress' );
					$tag->set_attribute( 'data-wp-watch', 'callbacks.setGuestCount' );
					$tag->set_attribute( 'data-wp-on--change', 'actions.updateGuestCount' );
					// The nonce is fetched on focus. The count is saved a moment after its last change,
					// or at once when the field loses focus.
					$tag->set_attribute( 'data-wp-on--focus', 'actions.prepareGuestCount' );
					$tag->set_attribute( 'data-wp-on--blur', 'actions.saveGuestCount' );
					$tag->set_attribute( 'max', (string) $guest_limit );

					// Once RSVPs close, the most guests there can be goes down with the saved count.
					if ( $is_closed ) {
						$tag->set_attribute( 'data-closed-guest-limit', (string) $guest_limit );
					}
				}
			}

			return $tag->get_updated_html();
		}

		// Handle anonymous checkbox field interactivity.
		if ( 'gatherpress_rsvp_anonymous' === $field_name ) {
			// Apply interactivity attributes for anonymous checkbox.
			$tag = new WP_HTML_Tag_Processor( $block_content );

			while ( $tag->next_tag( array( 'tag_name' => 'input' ) ) ) {
				$name_attr = $tag->get_attribute( 'name' );

				if ( 'gatherpress_rsvp_anonymous' === $name_attr ) {
					$tag->set_attribute( 'data-wp-interactive', 'gatherpress' );
					$tag->set_attribute( 'data-wp-on--change', 'actions.updateAnonymous' );
					$tag->set_attribute( 'data-wp-watch', 'callbacks.monitorAnonymousStatus' );
				}
			}

			return $tag->get_updated_html();
		}

		// Return unmodified content for non-RSVP form fields.
		return $block_content;
	}
}
