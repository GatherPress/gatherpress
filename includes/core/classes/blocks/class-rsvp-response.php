<?php
/**
 * Class manages the RSVP Response block for GatherPress, preparing its output and
 * handling associated hooks for customizing functionality.
 *
 * @package GatherPress\Core
 * @since 0.30.0
 */

namespace GatherPress\Core\Blocks;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use WP_Comment;
use WP_HTML_Tag_Processor;

/**
 * Class Rsvp_Response.
 *
 * This class manages the RSVP Response block for GatherPress, handling the
 * preparation of block output and adding hooks for customizations.
 *
 * It ensures smooth integration with WordPress's block editor and REST API.
 *
 * @since 0.33.0
 */
final class Rsvp_Response {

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
	const BLOCK_NAME = 'gatherpress/rsvp-response';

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
		// Priority 11 ensures this runs after transform_block_content which modifies the block structure.
		add_filter( $render_block_hook, array( $this, 'attach_dropdown_interactivity' ), 11 );
		add_filter( 'get_avatar_comment_types', array( $this, 'add_rsvp_avatar_comment_type' ) );
		add_filter( 'get_avatar_data', array( $this, 'modify_avatar_for_gatherpress_rsvp' ), 10, 2 );
		add_filter( 'block_type_metadata', array( $this, 'add_rsvp_to_comment_ancestor' ) );
	}

	/**
	 * Transforms the content of a block before rendering.
	 *
	 * This method modifies the HTML content of the specified block by adding
	 * interactivity attributes if the block matches certain conditions.
	 * It uses the `WP_HTML_Tag_Processor` to locate and update the block's attributes.
	 *
	 * @since 0.33.0
	 * @since TBD    Carries the occurrence of a repeating event.
	 *
	 * @param string               $block_content The original HTML content of the block.
	 * @param array<string, mixed> $block         An associative array containing block data, including
	 *                                            `blockName` and attributes.
	 *
	 * @return string The modified block content with updated attributes.
	 */
	public function transform_block_content( string $block_content, array $block ): string {
		$block_instance = Setup::get_instance();
		$post_id        = $block_instance->get_post_id( $block );

		// Validate that the post type supports RSVP and the viewer may read its
		// roster: the same rule as the REST roster, so an organizer sees it on
		// a draft or private event and a password still guards it.
		if ( ! Event::can_read_rsvps( $post_id ) ) {
			return '';
		}

		if ( ! ( new Rsvp( $post_id ) )->is_enabled() ) {
			return '';
		}

		$rsvp               = new Rsvp( $post_id );
		$tag                = new WP_HTML_Tag_Processor( $block_content );
		$rsvp_limit_enabled = isset( $block['attrs']['rsvpLimitEnabled'] ) ?
			(string) $block['attrs']['rsvpLimitEnabled'] :
			'0';
		$rsvp_limit         = isset( $block['attrs']['rsvpLimit'] ) ? (string) $block['attrs']['rsvpLimit'] : '8';

		if ( $tag->next_tag() ) {
			$tag->set_attribute( 'data-limit-enabled', $rsvp_limit_enabled );
			$tag->set_attribute( 'data-limit', $rsvp_limit );

			$responses = $rsvp->responses();
			$counts    = array_reduce(
				array_filter(
					array_keys( $responses ),
					function ( $key ) {
						return 'all' !== $key;
					}
				),
				static function ( $collected_counts, $key ) use ( $responses ): array {
					return array_merge( $collected_counts, array( $key => $responses[ $key ]['count'] ) );
				},
				array()
			);

			$tag->set_attribute( 'data-wp-interactive', 'gatherpress' );
			$context = Occurrence_Link::get_instance()->context( $post_id );
			$tag->set_attribute( 'data-wp-context', wp_json_encode( $context ) );
			$tag->set_attribute( 'data-counts', wp_json_encode( $counts ) );

			$has_responses = ! empty( $counts['attending'] );

			do {
				$class_attr = $tag->get_attribute( 'class' );

				// A valueless attribute reads back as true.
				$class_attr = is_string( $class_attr ) ? $class_attr : '';

				if ( Utility::has_css_class( $class_attr, 'gatherpress-rsvp-response--no-responses' ) ) {
					if ( $has_responses ) {
						$updated_class  = str_replace(
							'gatherpress--is-visible',
							'',
							$class_attr
						);
						$updated_class .= ' gatherpress--is-hidden';
					} else {
						$updated_class  = str_replace(
							'gatherpress--is-hidden',
							'',
							$class_attr
						);
						$updated_class .= ' gatherpress--is-visible';
					}

					$tag->set_attribute( 'class', trim( $updated_class ) );
				}

				if ( Utility::has_css_class( $class_attr, 'gatherpress-rsvp-response--has-responses' ) ) {
					if ( $has_responses ) {
						$updated_class  = str_replace(
							'gatherpress--is-hidden',
							'',
							$class_attr
						);
						$updated_class .= ' gatherpress--is-visible';
					} else {
						$updated_class  = str_replace(
							'gatherpress--is-visible',
							'',
							$class_attr
						);
						$updated_class .= ' gatherpress--is-hidden';
					}

					$tag->set_attribute( 'class', trim( $updated_class ) );
				}
				// @phpstan-ignore-next-line
			} while ( $tag->next_tag() );

			// @phpstan-ignore-next-line
			$block_content = $tag->get_updated_html();
		}

		return $block_content;
	}

	/**
	 * Attaches interactivity to the dropdown block.
	 *
	 * Adds interactivity attributes to dropdown menu items with specific RSVP-related classes
	 * for use with the WordPress Interactivity API.
	 *
	 * @since 0.33.0
	 *
	 * @param string $block_content The block content to modify.
	 *
	 * @return string Modified block content with interactivity attributes.
	 */
	public function attach_dropdown_interactivity( string $block_content ): string {
		$tag = new WP_HTML_Tag_Processor( $block_content );
		$tag->next_tag();
		$counts_attr = $tag->get_attribute( 'data-counts' );

		$counts = ! empty( $counts_attr ) && is_string( $counts_attr ) ?
			json_decode( $counts_attr, true ) :
			array();

		if ( $tag->next_tag(
			array(
				'tag_name'   => 'a',
				'attributes' => array( 'class' => 'wp-block-gatherpress-dropdown__trigger' ),
			)
		) ) {
			$class_attr = $tag->get_attribute( 'class' );
			$tag->set_attribute( 'class', $class_attr . ' gatherpress--is-disabled' );

			$tag->next_token();

			// Swap the first `%d` literally, as view.js does, so any other `%` in the label is left alone.
			$trigger_text = implode(
				(string) intval( $counts['attending'] ?? 0 ),
				explode( '%d', $tag->get_modifiable_text(), 2 )
			);

			$tag->set_modifiable_text( $trigger_text );
		}

		if ( $tag->next_tag(
			array(
				'tag_name'   => 'div',
				'attributes' => array( 'class' => 'wp-block-gatherpress-dropdown__menu' ),
			)
		) ) {
			while ( $tag->next_tag(
				array(
					'tag_name'   => 'div',
					'attributes' => array( 'class' => 'wp-block-gatherpress-dropdown-item' ),
				)
			) ) {
				// Check if the current tag has any of the specified classes.
				$current_class = $tag->get_attribute( 'class' );

				if (
					is_string( $current_class ) &&
					preg_match(
						'/gatherpress--is-(attending|waiting-list|not-attending)/',
						$current_class,
						$matches
					) &&
					$tag->next_tag( array( 'tag_name' => 'a' ) )
				) {
					// Change for needed format.
					$status = str_replace( '-', '_', sanitize_key( $matches[1] ) );

					$tag->set_attribute( 'data-wp-interactive', 'gatherpress' );
					$tag->set_attribute( 'data-wp-watch', 'callbacks.processRsvpDropdown' );
					$tag->set_attribute( 'data-wp-on--click', 'actions.processRsvpSelection' );
					$tag->set_attribute( 'data-status', $status );
				}
			}
		}

		return $tag->get_updated_html();
	}

	/**
	 * Allows avatars for the `gatherpress_rsvp` comment type.
	 *
	 * Core only resolves avatars for the comment types in this list, so without
	 * it every RSVP gets an empty URL. Letting core resolve them also keeps any
	 * avatar another plugin provides through `pre_get_avatar_data`.
	 *
	 * @since TBD
	 *
	 * @param string[] $types Comment types that allow avatars.
	 *
	 * @return string[] The comment types, including `gatherpress_rsvp`.
	 */
	public function add_rsvp_avatar_comment_type( array $types ): array {
		$types[] = Rsvp::COMMENT_TYPE;

		return array_unique( $types );
	}

	/**
	 * Adjusts avatar data for the `gatherpress_rsvp` custom comment type.
	 *
	 * Core resolves the avatar itself (see `add_rsvp_avatar_comment_type()`).
	 * This method only replaces it with the default avatar when the responder
	 * asked to stay anonymous and the viewer cannot manage RSVPs, and cleans up
	 * `extra_attr`.
	 *
	 * @since 0.33.0
	 *
	 * @param array<string, mixed> $args    Array of arguments for the avatar data.
	 * @param mixed                $comment The comment object or other data passed to the filter.
	 *
	 * @return array<string, mixed> Modified array of avatar arguments, including the correct URL for the avatar.
	 */
	public function modify_avatar_for_gatherpress_rsvp( array $args, $comment ): array {
		// get_avatar_data also passes user IDs and email addresses here, and
		// is_comment_type() takes an int as a comment ID, so a user ID that
		// collides with an RSVP comment ID would match. The instanceof guard
		// keeps those callers out and satisfies the helper's typed parameter,
		// so unlike the comment-backed call sites this one keeps its guard.
		if (
			! $comment instanceof WP_Comment
			|| ! Rsvp::is_comment_type( $comment )
		) {
			return $args;
		}

		// Runs after any plugin has resolved an avatar, so an anonymous
		// responder's real avatar never reaches a viewer who cannot manage
		// RSVPs. The masked comment keeps its user ID, so core alone would
		// still find the account's avatar.
		if (
			get_comment_meta( (int) $comment->comment_ID, Rsvp::ANONYMOUS_META_KEY, true )
			&& ! current_user_can( Rsvp::CAPABILITY )
		) {
			$args['url']          = get_avatar_url(
				'',
				array(
					'force_default' => true,
					'size'          => $args['size'] ?? 96,
				)
			);
			$args['found_avatar'] = false;
		}

		// Preserve only style attributes from extra_attr to maintain WordPress core's
		// border styles (e.g., border-radius on avatars). Strip all other attributes
		// that third-party plugins (like Webmention) may inject, as they can cause
		// issues with JavaScript/React rendering.
		if ( ! empty( $args['extra_attr'] ) ) {
			if ( preg_match( '/style="([^"]*)"/', $args['extra_attr'], $matches ) ) {
				$args['extra_attr'] = sprintf( 'style="%s"', $matches[1] );
			} else {
				$args['extra_attr'] = '';
			}
		}

		return $args;
	}

	/**
	 * Adds the RSVP response block to the list of allowed ancestors for the comment author name block.
	 *
	 * This method modifies the `ancestor` property of the `core/comment-author-name` block's metadata
	 * to include the `gatherpress/rsvp-response` block. This allows the comment author name block
	 * to be used as a child of the RSVP response block.
	 *
	 * @since 0.33.0
	 *
	 * @param array<string, mixed> $metadata The block metadata for `core/comment-author-name`.
	 *
	 * @return array<string, mixed> The modified block metadata with the updated ancestor property.
	 */
	public function add_rsvp_to_comment_ancestor( array $metadata ): array {
		if ( isset( $metadata['name'] ) && 'core/comment-author-name' === $metadata['name'] ) {
			if ( isset( $metadata['ancestor'] ) && is_array( $metadata['ancestor'] ) ) {
				$metadata['ancestor'][] = 'gatherpress/rsvp-template';
			} else {
				$metadata['ancestor'] = array( 'gatherpress/rsvp-template' );
			}
		}

		return $metadata;
	}
}
