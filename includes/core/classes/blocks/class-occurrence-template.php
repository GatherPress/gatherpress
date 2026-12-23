<?php
/**
 * Renders the Occurrence Template block.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Blocks;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence\Nearby as Nearby_Occurrences;
use GatherPress\Core\Event\Occurrence\Occurrence;
use WP_Block;
use WP_HTML_Tag_Processor;
use WP_Post;

/**
 * Class Occurrence_Template.
 *
 * Renders its inner blocks once for each occurrence an Occurrence Selector lists, with that
 * occurrence as the event's current one, so any event block shows it. The occurrences come
 * out side by side without a wrapper, for the Group around them to lay out.
 *
 * @since TBD
 */
final class Occurrence_Template {

	/**
	 * The block's name.
	 *
	 * @since TBD
	 * @var string
	 */
	const BLOCK_NAME = 'gatherpress/occurrence-template';

	/**
	 * The class of each occurrence.
	 *
	 * @since TBD
	 * @var string
	 */
	const ITEM_CLASS = 'wp-block-gatherpress-occurrence-template';

	/**
	 * The inner blocks of a template saved without any, as in a hand-written pattern.
	 *
	 * The same as `TEMPLATE` in the block's `template.js`.
	 *
	 * @since TBD
	 * @var string
	 */
	const TEMPLATE = '<!-- wp:gatherpress/event-date {"displayType":"start","isLink":true,'
		. '"startDateFormat":"M j \\\\@ g:i A","showRepeat":false} /-->';

	/**
	 * The attributes of each occurrence's element.
	 *
	 * @since TBD
	 * @var string
	 */
	protected readonly string $wrapper;

	/**
	 * The attributes of the element of the occurrence being viewed.
	 *
	 * @since TBD
	 * @var string
	 */
	protected readonly string $active_wrapper;

	/**
	 * Build the block's renderer, while WordPress renders the block.
	 *
	 * @since TBD
	 *
	 * @param WP_Block $block The block instance.
	 */
	public function __construct( protected readonly WP_Block $block ) {
		// Read now, as rendering an occurrence's blocks changes which block these are for.
		$this->wrapper        = get_block_wrapper_attributes();
		$this->active_wrapper = get_block_wrapper_attributes( array( 'class' => 'gatherpress--is-active' ) );
	}

	/**
	 * Render the block.
	 *
	 * @since TBD
	 *
	 * @return string The occurrences, or an empty string unless the event repeats and the viewer can see it.
	 */
	public function render(): string {
		$context = $this->block->context;
		$post    = get_post(
			(int) ( $context['gatherpress/occurrenceSelectorPostId'] ?? $context['postId'] ?? get_the_ID() )
		);
		$active  = $post instanceof WP_Post ? Occurrence_Selector::get_active_occurrence( $post ) : null;
		$items   = '';

		if ( ! $post instanceof WP_Post || ! $active ) {
			return $items;
		}

		$occurrences = ( new Nearby_Occurrences( new Event( $post->ID ) ) )->around(
			$active,
			(int) ( $context['gatherpress/numberOfOccurrences'] ?? Nearby_Occurrences::DEFAULT_COUNT ),
			! empty( $context['gatherpress/includePastOccurrences'] )
		);

		foreach ( $occurrences as $occurrence ) {
			$items .= $this->render_occurrence(
				$post,
				$occurrence,
				$occurrence->recurrence_id === $active->recurrence_id
			);
		}

		return $items;
	}

	/**
	 * Render the template for one occurrence.
	 *
	 * @since TBD
	 *
	 * @param WP_Post    $post      The event.
	 * @param Occurrence $occurrence      The occurrence.
	 * @param bool       $is_active Whether it's the occurrence being viewed.
	 *
	 * @return string The item.
	 */
	protected function render_occurrence( WP_Post $post, Occurrence $occurrence, bool $is_active ): string {
		// A copy that carries the occurrence, as a loop's row does. The page's own post links to the
		// event's plain URL while that URL is being shown, as in a preview.
		$row = clone $post;

		foreach ( Current_Occurrence::from_occurrence( $occurrence ) as $field => $value ) {
			$row->{Current_Occurrence::PROPERTY_PREFIX . $field} = $value;
		}

		// What `setup_postdata()` sets, but without its `the_post` action, since no loop moved. Put back
		// afterward as it was: `wp_reset_postdata()` would leave a Query Loop's row with the page's content.
		$postdata = array( 'post' => $row ) + (array) generate_postdata( $row );
		$original = array_intersect_key( $GLOBALS, $postdata );

		self::set_globals( $postdata );

		try {
			return Current_Occurrence::get_instance()->with(
				$post->ID,
				$occurrence,
				fn(): string => $this->wrap_occurrence(
					$this->render_template( $row ),
					(string) get_permalink( $row ),
					$is_active
				)
			);
		} finally {
			self::set_globals( $original + array_fill_keys( array_keys( $postdata ), null ) );
		}
	}

	/**
	 * Set global variables.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $values The values, by name.
	 *
	 * @return void
	 */
	protected static function set_globals( array $values ): void {
		foreach ( $values as $name => $value ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Core's own.
			$GLOBALS[ $name ] = $value;
		}
	}

	/**
	 * Render the inner blocks, or the default template without any.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $row The event, carrying the occurrence to show.
	 *
	 * @return string The markup.
	 */
	protected function render_template( WP_Post $row ): string {
		$blocks  = $this->block->parsed_block['innerBlocks'] ?? array();
		$blocks  = $blocks ? $blocks : parse_blocks( self::TEMPLATE );
		$context = array(
			'postId'   => $row->ID,
			'postType' => $row->post_type,
		);
		$markup  = '';

		$add_context = static fn( array $block_context ): array => array_merge( $block_context, $context );

		// Priority 1, as core's Post Template: a Query Loop in the template adds its own after this one, so it wins.
		add_filter( 'render_block_context', $add_context, 1 );

		try {
			foreach ( $blocks as $block ) {
				$markup .= render_block( $block );
			}
		} finally {
			remove_filter( 'render_block_context', $add_context, 1 );
		}

		return $markup;
	}

	/**
	 * Wrap an occurrence in its item, marking the one being viewed.
	 *
	 * `aria-current` goes on the link to the occurrence's page, where screen
	 * readers announce it, or on the item when the template has no such link.
	 *
	 * @since TBD
	 *
	 * @param string $markup    The occurrence's markup.
	 * @param string $url       The occurrence's URL.
	 * @param bool   $is_active Whether it's the occurrence being viewed.
	 *
	 * @return string The item.
	 */
	protected function wrap_occurrence( string $markup, string $url, bool $is_active ): string {
		if ( ! $is_active ) {
			return sprintf( '<div %1$s>%2$s</div>', $this->wrapper, $markup );
		}

		$tags    = new WP_HTML_Tag_Processor( $markup );
		$current = ' aria-current="date"';

		while ( $tags->next_tag( array( 'tag_name' => 'a' ) ) ) {
			if ( $url === $tags->get_attribute( 'href' ) ) {
				$tags->set_attribute( 'aria-current', 'date' );

				$markup  = $tags->get_updated_html();
				$current = '';

				break;
			}
		}

		return sprintf(
			'<div %1$s%2$s>%3$s</div>',
			$this->active_wrapper,
			$current,
			$markup
		);
	}
}
