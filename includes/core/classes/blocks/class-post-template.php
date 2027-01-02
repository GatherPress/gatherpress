<?php
/**
 * Gives each occurrence in a Query Loop its own key.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Blocks;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Query;
use GatherPress\Core\Traits\Singleton;
use WP_Block;
use WP_HTML_Tag_Processor;
use WP_Post;

/**
 * Class Post_Template.
 *
 * When a Query Loop changes pages without a full page load, core's Post
 * Template block keys each item by its post ID, and the browser reuses an item
 * whose key is on both pages. The occurrences of a repeating event share a post
 * ID, so an item was reused for another occurrence without its blocks starting
 * again, and RSVP Count kept the count of the occurrence before.
 *
 * Core has no filter on the key. It does ask for each item's classes while the
 * item's row is the global post, so a class marks the item with its occurrence
 * there, and the rendered block swaps that class for the key.
 *
 * @since TBD
 */
final class Post_Template {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Start of the class that marks an item with its occurrence until the block has rendered.
	 *
	 * @since TBD
	 * @var string
	 */
	const MARKER_PREFIX = 'gatherpress-occurrence-key-';

	/**
	 * The class core gives each item of a Post Template block.
	 *
	 * @since TBD
	 * @var string
	 */
	const ITEM_CLASS = 'wp-block-post';

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Set up hooks for various purposes.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_filter( 'post_class', array( $this, 'mark_occurrence' ), 10, 2 );
		add_filter( 'render_block_core/post-template', array( $this, 'key_occurrences' ), 10, 3 );
	}

	/**
	 * Mark a Post Template item with the occurrence its row stands for.
	 *
	 * Imported rules in two time zones can give two occurrences one recurrence ID, so
	 * the marker has the occurrence's start too.
	 *
	 * @since TBD
	 *
	 * @param string[]        $classes   The post's classes.
	 * @param string[]|string $css_class The classes asked for on top of the post's own. Core passes an array, but a
	 *                                   plugin that runs this filter itself may pass a string.
	 *
	 * @return string[] The classes, with the marker for an item that is an occurrence.
	 */
	public function mark_occurrence( array $classes, array|string $css_class ): array {
		$post       = get_post();
		$occurrence = $post instanceof WP_Post && in_array( self::ITEM_CLASS, (array) $css_class, true )
			? Current_Occurrence::from_post( $post )
			: null;

		if ( null !== $occurrence ) {
			$start     = preg_replace( '/\D/', '', $occurrence['datetime_start_gmt'] );
			$classes[] = self::MARKER_PREFIX . $start . '-' . $occurrence['recurrence_id'];
		}

		return $classes;
	}

	/**
	 * Add each marked item's occurrence to its key, and take the marker off.
	 *
	 * Core only gives items a key when the list changes pages without a full
	 * page load, so an item without one stays without. A list of each event
	 * once also has an occurrence on each row, the one it shows, but no two
	 * items of the same event, so its items keep core's keys.
	 *
	 * @since TBD
	 *
	 * @param string               $block_content The rendered Post Template block.
	 * @param array<string, mixed> $parsed_block  The parsed block.
	 * @param WP_Block             $instance      The block instance.
	 *
	 * @return string The block, with a key of its own for each occurrence.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) The filter passes the parsed block before the instance.
	 */
	public function key_occurrences( string $block_content, array $parsed_block, WP_Block $instance ): string {
		if ( ! str_contains( $block_content, self::MARKER_PREFIX ) ) {
			return $block_content;
		}

		$query = $instance->context['query'] ?? array();
		// A list that takes the page's query can still have the setting saved, but doesn't use it.
		$lists_each = ! empty( $query['inherit'] ) || (bool) ( $query[ Query::PER_OCCURRENCE_PARAM ] ?? true );
		$processor  = new WP_HTML_Tag_Processor( $block_content );
		$item       = array(
			'tag_name'   => 'li',
			'class_name' => self::ITEM_CLASS,
		);

		while ( $processor->next_tag( $item ) ) {
			$this->key_item( $processor, $lists_each );
		}

		return $processor->get_updated_html();
	}

	/**
	 * Take the marker off the item a processor is on, and add its occurrence to the item's key.
	 *
	 * @since TBD
	 *
	 * @param WP_HTML_Tag_Processor $processor  The processor, on an item.
	 * @param bool                  $lists_each Whether the list has an item for each occurrence, so its keys need it.
	 *
	 * @return void
	 */
	protected function key_item( WP_HTML_Tag_Processor $processor, bool $lists_each ): void {
		$pattern = '/(?:^|\s)' . self::MARKER_PREFIX . '(\S+)/';

		if ( 1 !== preg_match( $pattern, (string) $processor->get_attribute( 'class' ), $matches ) ) {
			return;
		}

		$key = $processor->get_attribute( 'data-wp-key' );

		$processor->remove_class( self::MARKER_PREFIX . $matches[1] );

		if ( $lists_each && is_string( $key ) ) {
			$processor->set_attribute( 'data-wp-key', $key . '-' . $matches[1] );
		}
	}
}
