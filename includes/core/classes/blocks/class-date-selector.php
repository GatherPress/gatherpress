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
use GatherPress\Core\Event\Nearby_Dates;
use GatherPress\Core\Event\Occurrence;
use WP_Block;
use WP_Post;

/**
 * Class Date_Selector.
 *
 * A container for a repeating event's dates. Its Date Template renders them,
 * the Group around that lays them out, and its buttons scroll that Group.
 *
 * @since TBD
 */
final class Date_Selector {

	/**
	 * Build the block's renderer.
	 *
	 * @since TBD
	 *
	 * @param string   $content The rendered inner blocks.
	 * @param WP_Block $block   The block instance.
	 */
	public function __construct( protected readonly string $content, protected readonly WP_Block $block ) {}

	/**
	 * Render the block.
	 *
	 * @since TBD
	 *
	 * @return string The markup, or an empty string unless the event repeats and the viewer can see it.
	 */
	public function render(): string {
		$post = get_post( Setup::get_instance()->get_post_id( $this->block->parsed_block ) );

		if ( '' === trim( $this->content ) || ! $post instanceof WP_Post || ! self::get_active_date( $post ) ) {
			return '';
		}

		$context = array(
			'isScrollable'      => false,
			'canScrollPrevious' => false,
			'canScrollNext'     => false,
		);

		return sprintf(
			'<nav %1$s aria-label="%2$s" data-wp-interactive="gatherpress" %3$s'
			. ' data-wp-init="callbacks.initDateSelector">%4$s</nav>',
			get_block_wrapper_attributes(),
			esc_attr__( 'Event dates', 'gatherpress' ),
			wp_interactivity_data_wp_context( $context ),
			$this->content
		);
	}

	/**
	 * The date of an event being viewed, or its next one.
	 *
	 * A protected event's dates stay hidden with the rest of it.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $post The event.
	 *
	 * @return Occurrence|null The date, or null unless it's a repeating event the viewer can see.
	 */
	public static function get_active_date( WP_Post $post ): ?Occurrence {
		return post_type_supports( $post->post_type, Event::SUPPORT )
			&& Event::is_viewable( $post->ID )
			&& ! post_password_required( $post )
			? ( new Nearby_Dates( new Event( $post->ID ) ) )->active()
			: null;
	}
}
