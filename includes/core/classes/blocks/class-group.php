<?php
/**
 * Adds to core's Group block on the site.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Blocks;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Traits\Singleton;
use WP_HTML_Tag_Processor;

/**
 * Class Group.
 *
 * Makes a Group with the Scrollable variation scroll sideways, and announces
 * one that lays out an Occurrence Template as a list.
 *
 * @since TBD
 */
final class Group {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The setting in a Group's `layout` that makes it scroll sideways.
	 *
	 * The same as `SCROLLABLE_KEY` in `src/helpers/scrollable.js`.
	 *
	 * @since TBD
	 * @var string
	 */
	const LAYOUT_KEY = 'gatherpressScrollable';

	/**
	 * The class of a Group that scrolls sideways.
	 *
	 * @since TBD
	 * @var string
	 */
	const SCROLLABLE_CLASS = 'gatherpress--is-scrollable';

	/**
	 * Tags a keyboard can reach, whose focus scrolls them into view.
	 *
	 * @since TBD
	 * @var string[]
	 */
	const FOCUSABLE_TAGS = array( 'A', 'BUTTON', 'INPUT', 'SELECT', 'TEXTAREA' );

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
		add_filter( 'render_block_core/group', array( $this, 'render_scrollable' ), 10, 2 );
		add_filter( 'render_block_core/group', array( $this, 'render_occurrence_list' ), 10, 2 );
	}

	/**
	 * Give a Scrollable Group the class that makes it scroll, and load its style.
	 *
	 * One with nothing to focus takes focus itself, so a keyboard can scroll it.
	 *
	 * @since TBD
	 *
	 * @param string               $block_content The Group's markup.
	 * @param array<string, mixed> $block         The parsed block.
	 *
	 * @return string The markup.
	 */
	public function render_scrollable( string $block_content, array $block ): string {
		$tags = new WP_HTML_Tag_Processor( $block_content );

		if ( ! self::is_scrollable( $block['attrs']['layout'] ?? null ) || ! $tags->next_tag() ) {
			return $block_content;
		}

		wp_enqueue_style( 'gatherpress-utility-style' );
		$tags->add_class( self::SCROLLABLE_CLASS );

		if ( ! self::has_focusable( $block_content ) ) {
			$tags->set_attribute( 'tabindex', '0' );
		}

		return $tags->get_updated_html();
	}

	/**
	 * Announce a Group that only lays out an Occurrence Template as a list of occurrences.
	 *
	 * With other blocks in it, the Group isn't a list, as those wouldn't be items of it.
	 *
	 * @since TBD
	 *
	 * @param string               $block_content The Group's markup.
	 * @param array<string, mixed> $block         The parsed block.
	 *
	 * @return string The markup.
	 */
	public function render_occurrence_list( string $block_content, array $block ): string {
		$tags = new WP_HTML_Tag_Processor( $block_content );

		if (
			array( Occurrence_Template::BLOCK_NAME ) !== array_column( $block['innerBlocks'] ?? array(), 'blockName' )
			|| ! $tags->next_tag()
		) {
			return $block_content;
		}

		$tags->set_bookmark( 'group' );

		$has_occurrences = false;

		while ( $tags->next_tag( array( 'class_name' => Occurrence_Template::ITEM_CLASS ) ) ) {
			$tags->set_attribute( 'role', 'listitem' );

			$has_occurrences = true;
		}

		if ( $has_occurrences ) {
			$tags->seek( 'group' );
			$tags->set_attribute( 'role', 'list' );
		}

		return $tags->get_updated_html();
	}

	/**
	 * Whether the markup has a tag a keyboard can reach.
	 *
	 * @since TBD
	 *
	 * @param string $markup The markup.
	 *
	 * @return bool True when it has one.
	 */
	protected static function has_focusable( string $markup ): bool {
		$tags = new WP_HTML_Tag_Processor( $markup );

		while ( $tags->next_tag() ) {
			if (
				in_array( $tags->get_tag(), self::FOCUSABLE_TAGS, true )
				&& null === $tags->get_attribute( 'disabled' )
				&& ( 'A' !== $tags->get_tag() || null !== $tags->get_attribute( 'href' ) )
				&& (
					'INPUT' !== $tags->get_tag()
					|| 'hidden' !== strtolower( (string) $tags->get_attribute( 'type' ) )
				)
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a Group with this layout scrolls sideways.
	 *
	 * One set to wrap or to stack its blocks has nothing to scroll.
	 *
	 * @since TBD
	 *
	 * @param mixed $layout The Group's `layout` attribute.
	 *
	 * @return bool True when it scrolls.
	 */
	protected static function is_scrollable( mixed $layout ): bool {
		return is_array( $layout )
			&& true === ( $layout[ self::LAYOUT_KEY ] ?? false )
			&& 'flex' === ( $layout['type'] ?? '' )
			&& 'nowrap' === ( $layout['flexWrap'] ?? '' )
			&& 'vertical' !== ( $layout['orientation'] ?? '' );
	}
}
