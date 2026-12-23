<?php
/**
 * Renders the Date Selector block.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Blocks;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Event\Current_Occurrence;
use GatherPress\Core\Event\Nearby_Dates;
use GatherPress\Core\Event\Occurrence;
use WP_Block;
use WP_HTML_Tag_Processor;
use WP_Post;

/**
 * Class Date_Selector.
 *
 * Lists the dates of a repeating event, each linking to its page. The inner
 * blocks are a template, as in a Query Loop: they render once for each date,
 * with that date as the event's current one, so any event block shows it.
 *
 * @since TBD
 */
final class Date_Selector {

	/**
	 * The template of a block saved without inner blocks, as in a hand-written pattern.
	 *
	 * The same as `TEMPLATE` in the block's `template.js`.
	 *
	 * @since TBD
	 * @var string
	 */
	const TEMPLATE = '<!-- wp:gatherpress/event-date {"displayType":"start","isLink":true,'
		. '"startDateFormat":"M j, g:i a","showRepeat":false} /-->';

	/**
	 * Build the block's renderer.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $attributes The block attributes.
	 * @param WP_Block             $block      The block instance.
	 */
	public function __construct( protected readonly array $attributes, protected readonly WP_Block $block ) {}

	/**
	 * Render the block.
	 *
	 * @since TBD
	 *
	 * @return string The markup, or an empty string unless the event repeats and the viewer can see it.
	 */
	public function render(): string {
		$post   = $this->get_event_post();
		$nearby = $post ? new Nearby_Dates( new Event( $post->ID ) ) : null;
		$active = $nearby?->active();

		if ( ! $post || ! $nearby || ! $active ) {
			return '';
		}

		$dates = $nearby->around(
			$active,
			(int) ( $this->attributes['numberOfDates'] ?? Nearby_Dates::DEFAULT_COUNT ),
			! empty( $this->attributes['includePast'] )
		);
		$items = '';

		foreach ( $dates as $date ) {
			$items .= $this->render_date( $post, $date, $date->recurrence_id === $active->recurrence_id );
		}

		$context = array(
			'isScrollable'      => false,
			'canScrollPrevious' => false,
			'canScrollNext'     => false,
		);

		return sprintf(
			'<nav %1$s aria-label="%2$s" data-wp-interactive="gatherpress" %3$s'
			. ' data-wp-init="callbacks.initDateSelector">%4$s'
			. '<ul class="gatherpress-date-selector__list">%5$s</ul>%6$s</nav>',
			get_block_wrapper_attributes(),
			esc_attr__( 'Event dates', 'gatherpress' ),
			wp_interactivity_data_wp_context( $context ),
			self::render_control( 'previous', 'Previous', __( 'Previous event dates', 'gatherpress' ), '‹' ),
			$items,
			self::render_control( 'next', 'Next', __( 'Next event dates', 'gatherpress' ), '›' )
		);
	}

	/**
	 * The event the block lists the dates of.
	 *
	 * A protected event's dates stay hidden with the rest of it.
	 *
	 * @since TBD
	 *
	 * @return WP_Post|null The post, or null when it isn't an event the viewer can see.
	 */
	protected function get_event_post(): ?WP_Post {
		$post = get_post( Setup::get_instance()->get_post_id( $this->block->parsed_block ) );

		return $post instanceof WP_Post
			&& post_type_supports( $post->post_type, Event::SUPPORT )
			&& Event::is_viewable( $post->ID )
			&& ! post_password_required( $post )
			? $post
			: null;
	}

	/**
	 * Render a button that scrolls the list.
	 *
	 * Hidden until the view script finds that the dates don't fit, since it does nothing without the script.
	 *
	 * @since TBD
	 *
	 * @param string $slug      The direction, as its class names it.
	 * @param string $direction The direction, as the script's action and state name it.
	 * @param string $label     The button's accessible name.
	 * @param string $arrow     The arrow shown.
	 *
	 * @return string The markup.
	 */
	protected static function render_control( string $slug, string $direction, string $label, string $arrow ): string {
		return sprintf(
			'<button type="button" class="gatherpress-date-selector__control gatherpress--is-%1$s" aria-label="%3$s"'
			. ' data-wp-on--click="actions.scrollDates%2$s" data-wp-bind--disabled="!context.canScroll%2$s"'
			. ' data-wp-bind--hidden="!context.isScrollable" disabled hidden>'
			. '<span aria-hidden="true">%4$s</span></button>',
			esc_attr( $slug ),
			esc_attr( $direction ),
			esc_attr( $label ),
			esc_html( $arrow )
		);
	}

	/**
	 * Render the template for one date.
	 *
	 * @since TBD
	 *
	 * @param WP_Post    $post      The event.
	 * @param Occurrence $date      The date.
	 * @param bool       $is_active Whether it's the date being viewed.
	 *
	 * @return string The list item.
	 */
	protected function render_date( WP_Post $post, Occurrence $date, bool $is_active ): string {
		// A copy that carries the date, as a loop's row does. The page's own post links to the
		// event's plain URL while that URL is being shown, as in a preview.
		$row = clone $post;

		foreach ( Current_Occurrence::from_occurrence( $date ) as $field => $value ) {
			$row->{Current_Occurrence::PROPERTY_PREFIX . $field} = $value;
		}

		$original = $GLOBALS['post'] ?? null;

		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Put back below.
		$GLOBALS['post'] = $row;

		setup_postdata( $row );

		try {
			return Current_Occurrence::get_instance()->with(
				$post->ID,
				$date,
				fn(): string => self::wrap_date(
					$this->render_template( $row ),
					(string) get_permalink( $row ),
					$is_active
				)
			);
		} finally {
			wp_reset_postdata();

			$GLOBALS['post'] = $original;
		}
		// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	/**
	 * Render the inner blocks, or the default template without any.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $row The event, carrying the date to show.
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
	 * Wrap a date in its list item, marking the one being viewed.
	 *
	 * `aria-current` goes on the link to the date's page, where screen
	 * readers announce it, or on the item when the template has no such link.
	 *
	 * @since TBD
	 *
	 * @param string $markup    The date's markup.
	 * @param string $url       The date's URL.
	 * @param bool   $is_active Whether it's the date being viewed.
	 *
	 * @return string The list item.
	 */
	protected static function wrap_date( string $markup, string $url, bool $is_active ): string {
		if ( ! $is_active ) {
			return sprintf( '<li class="gatherpress-date-selector__date">%s</li>', $markup );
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
			'<li class="gatherpress-date-selector__date gatherpress--is-active"%s>%s</li>',
			$current,
			$markup
		);
	}
}
