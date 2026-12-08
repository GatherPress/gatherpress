<?php
/**
 * The "Online_Event" class handles the functionality of the Online Event block,
 * ensuring proper context for its inner blocks.
 *
 * @package GatherPress\Core
 * @since 0.34.0
 */

namespace GatherPress\Core\Blocks;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Venue;
use GatherPress\Core\Venue\Setup;
use WP_Block;
use WP_HTML_Tag_Processor;
use WP_Post;

/**
 * Class responsible for managing the "Online Event" block and its functionality,
 * including providing postId context to inner blocks when an override is set.
 *
 * @since 0.34.0
 */
final class Online_Event {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Constant representing the Block Name.
	 *
	 * @since 0.34.0
	 * @var string
	 */
	const BLOCK_NAME = 'gatherpress/online-event';

	/**
	 * Class constructor.
	 *
	 * This method initializes the object and sets up necessary hooks.
	 *
	 * @since 0.34.0
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Set up hooks for various purposes.
	 *
	 * This method adds hooks for different purposes as needed.
	 *
	 * @since 0.34.0
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_filter( sprintf( 'render_block_%s', self::BLOCK_NAME ), array( $this, 'render_block' ), 10, 3 );
	}

	/**
	 * Renders the online event block with appropriate context.
	 *
	 * When the block has a postId attribute (override), this method
	 * ensures that postId is passed as context to inner blocks.
	 * The block is hidden if the event doesn't have the online-event term.
	 *
	 * @see https://developer.wordpress.org/reference/hooks/render_block_this-name/
	 *
	 * @since 0.34.0
	 *
	 * @param string|null               $block_content The block content.
	 * @param array<string, mixed>|null $block         The full block, including name and attributes.
	 * @param WP_Block                  $instance      The block instance.
	 *
	 * @return string
	 */
	public function render_block( ?string $block_content, ?array $block, WP_Block $instance ): string {
		// Handle null inputs early.
		if ( is_null( $block_content ) || is_null( $block ) ) {
			return is_string( $block_content ) ? $block_content : '';
		}

		// Check if block has a postId override attribute.
		$post_id = isset( $block['attrs']['postId'] ) ? intval( $block['attrs']['postId'] ) : get_the_ID();

		// get_the_ID() is false outside the loop.
		if ( false === $post_id || ! $this->has_online_event_term( $post_id ) ) {
			return '';
		}

		// An override is honored on the same terms a direct visit would be, and a
		// protected event in a Query Loop keeps where it takes place behind its password.
		if (
			( isset( $block['attrs']['postId'] ) && ! $this->can_view_post( $post_id ) )
			|| post_password_required( $post_id )
		) {
			return '';
		}

		// No override → render as-is. With override → re-render inner blocks
		// with the override postId as context. One return either way.
		return isset( $block['attrs']['postId'] )
			? $this->render_with_post_context( $post_id, $instance )
			: $block_content;
	}

	/**
	 * Checks if an event has the online-event term.
	 *
	 * @since 0.34.0
	 *
	 * @param int $post_id The post ID to check.
	 *
	 * @return bool True if the event has the online-event term, false otherwise.
	 */
	private function has_online_event_term( int $post_id ): bool {
		$event_post_type = (string) get_post_type( $post_id );

		// Only render for post types that support online events.
		if ( ! post_type_supports( $event_post_type, Venue::ONLINE_SUPPORT ) ) {
			return false;
		}

		$taxonomy    = Setup::get_instance()->taxonomy_for_event_post_type( $event_post_type );
		$venue_terms = get_the_terms( $post_id, $taxonomy );

		if ( ! is_array( $venue_terms ) ) {
			return false;
		}

		return ! empty(
			array_filter(
				$venue_terms,
				static function ( $term ): bool {
					return Setup::get_instance()->is_online_event_term_slug( $term->slug );
				}
			)
		);
	}

	/**
	 * Whether the current viewer could open an event directly.
	 *
	 * @since 0.35.3
	 *
	 * @param int $post_id The post to check.
	 *
	 * @return bool True for an event the viewer could open, password included.
	 */
	private function can_view_post( int $post_id ): bool {
		$post = get_post( $post_id );

		// Event::is_viewable() does not ask about a password, and a direct
		// visit to a protected event shows the form rather than the content.
		return $post instanceof WP_Post
			&& post_type_supports( $post->post_type, Event::SUPPORT )
			&& Event::is_viewable( $post->ID )
			&& ! post_password_required( $post );
	}

	/**
	 * Renders the block with post context override.
	 *
	 * Sets up the block context to use the override postId,
	 * then renders the inner blocks with that context.
	 *
	 * @since 0.34.0
	 *
	 * @param int      $post_id  The post ID to use as context.
	 * @param WP_Block $instance The block instance.
	 *
	 * @return string The rendered block content.
	 */
	private function render_with_post_context( int $post_id, WP_Block $instance ): string {
		// Use 'core/null' to prevent rendering block supports on inner blocks.
		$block_instance              = $instance->parsed_block;
		$block_instance['blockName'] = 'core/null';

		$filter_block_context = static function ( array $context ) use ( $post_id ): array {
			$context['postId'] = $post_id;
			return $context;
		};

		add_filter( 'render_block_context', $filter_block_context, PHP_INT_MIN );
		$block_content = ( new WP_Block( $block_instance ) )->render();
		remove_filter( 'render_block_context', $filter_block_context, PHP_INT_MIN );

		return $block_content;
	}

	/**
	 * Removes tooltip markup from the online event link text.
	 *
	 * The block template wraps "Online event" in a tooltip that says the link
	 * is for attendees only. That note explains why there is no link, so it
	 * must not stay in the name of a link that works. The tooltip element
	 * stays in place as a plain element, so its text and any other markup
	 * are kept. Saved content is changed only in the output.
	 *
	 * @since 0.37.0
	 *
	 * @param string $html The link text HTML.
	 *
	 * @return string The link text HTML without tooltip markup.
	 */
	public function remove_tooltips( string $html ): string {
		$tags = new WP_HTML_Tag_Processor( $html );

		while ( $tags->next_tag( array( 'class_name' => 'gatherpress-tooltip' ) ) ) {
			$tags->remove_class( 'gatherpress-tooltip' );
			$tags->remove_attribute( 'data-gatherpress-tooltip' );
			$tags->remove_attribute( 'data-gatherpress-tooltip-text-color' );
			$tags->remove_attribute( 'data-gatherpress-tooltip-bg-color' );
		}

		return $tags->get_updated_html();
	}

	/**
	 * Keeps only the text, line breaks and tooltips of the online event link text.
	 *
	 * The block's text only takes the tooltip format and line breaks, so this
	 * keeps what it can save, the same way the view script rebuilds it.
	 *
	 * @since 0.37.1
	 *
	 * @param string $html The link text HTML.
	 *
	 * @return string The link text HTML with only text, line breaks and tooltips.
	 */
	public function limit_link_text( string $html ): string {
		return wp_kses(
			$html,
			array(
				'br'   => array(),
				'span' => array(
					'class'                               => true,
					'data-gatherpress-tooltip'            => true,
					'data-gatherpress-tooltip-text-color' => true,
					'data-gatherpress-tooltip-bg-color'   => true,
					'tabindex'                            => true,
				),
			)
		);
	}
}
