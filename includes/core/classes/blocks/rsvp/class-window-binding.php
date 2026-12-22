<?php
/**
 * Lets blocks show when an event opens for RSVPs, through a block binding.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Blocks\Rsvp;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Blocks\Setup;
use GatherPress\Core\Rsvp as Core_Rsvp;
use GatherPress\Core\Traits\Singleton;
use WP_Block;

/**
 * Class Window_Binding.
 *
 * Its `key` argument picks the text: `opens_message` for the whole sentence,
 * or `opens_date` for the date alone, for organizers who write their own.
 *
 * @since TBD
 */
final class Window_Binding {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The binding source's name.
	 *
	 * @since TBD
	 * @var string
	 */
	const SOURCE = 'gatherpress/rsvp-window';

	/**
	 * The block context holding the event an RSVP block was set to, when it isn't the current post.
	 *
	 * @since TBD
	 * @var string
	 */
	const POST_ID_CONTEXT = 'gatherpress/rsvpPostId';

	/**
	 * Marks text that shows viewers their own time, until its block has rendered.
	 *
	 * WordPress sanitizes a bound value, which can remove the attributes the
	 * tooltip needs, so they are added afterward.
	 *
	 * @since TBD
	 * @var string
	 */
	const MARKER = '<span class="gatherpress-rsvp--opens-time">';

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
		// Priority 11: Blocks\Setup creates this class during init at priority 10, too late for a callback at 10.
		add_action( 'init', array( $this, 'register_source' ), 11 );
		add_filter( 'render_block', array( $this, 'add_viewer_time' ), 10, 3 );
	}

	/**
	 * Registers the binding source.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function register_source(): void {
		register_block_bindings_source(
			self::SOURCE,
			array(
				'label'              => _x( 'RSVP Window', 'Block Bindings Source', 'gatherpress' ),
				'get_value_callback' => array( $this, 'get_value' ),
				'uses_context'       => array( self::POST_ID_CONTEXT, 'postId' ),
			)
		);
	}

	/**
	 * The text for a bound attribute.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $source_args    The binding's arguments.
	 * @param WP_Block             $block          The bound block.
	 * @param string               $attribute_name The bound attribute.
	 *
	 * @return string|null The text, empty once RSVPs are open, or null for an unknown key.
	 */
	public function get_value( array $source_args, WP_Block $block, string $attribute_name ): ?string {
		$rsvp = $this->get_rsvp( $block );
		$text = match ( $source_args['key'] ?? 'opens_message' ) {
			'opens_message' => $rsvp->opens_message(),
			'opens_date'    => $rsvp->opens_date(),
			default         => null,
		};

		// Only a block's content takes markup. WordPress escapes the rest, such as a link's title.
		if ( ! $text || 'content' !== $attribute_name ) {
			return $text;
		}

		$text = esc_html( $text );

		return array() === $rsvp->opens_viewer_time() ? $text : self::MARKER . $text . '</span>';
	}

	/**
	 * Adds the viewer's own time to bound text, as the Event Date block does.
	 *
	 * @since TBD
	 *
	 * @param string               $block_content The block's HTML.
	 * @param array<string, mixed> $parsed_block  The parsed block.
	 * @param WP_Block|null        $block         Optional. The block. Code running the filter may leave it out.
	 *
	 * @return string The HTML, with a tooltip on text that names a time.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) -- $parsed_block is required by the filter's signature.
	 */
	public function add_viewer_time(
		string $block_content,
		array $parsed_block,
		?WP_Block $block = null
	): string {
		if ( null === $block || ! str_contains( $block_content, self::MARKER ) ) {
			return $block_content;
		}

		$viewer_time = $this->get_rsvp( $block )->opens_viewer_time();

		return (string) preg_replace_callback(
			'/' . preg_quote( self::MARKER, '/' ) . '([^<]*)<\/span>/',
			static fn( array $matches ): string => Setup::get_instance()->add_viewer_time( $matches[1], $viewer_time ),
			$block_content
		);
	}

	/**
	 * The RSVPs of the event a block shows.
	 *
	 * @since TBD
	 *
	 * @param WP_Block $block The block.
	 *
	 * @return Core_Rsvp The event's RSVPs, on the date being viewed.
	 */
	private function get_rsvp( WP_Block $block ): Core_Rsvp {
		$post_id = $block->context[ self::POST_ID_CONTEXT ] ?? $block->context['postId'] ?? get_the_ID();

		return new Core_Rsvp( is_numeric( $post_id ) ? (int) $post_id : 0 );
	}
}
