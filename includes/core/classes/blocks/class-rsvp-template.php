<?php
/**
 * Class responsible for managing the RSVP Template block for GatherPress,
 * including preparation of its output and handling hooks for customization and interactivity.
 *
 * @package GatherPress\Core
 * @since 0.33.0
 */

namespace GatherPress\Core\Blocks;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Assets;
use GatherPress\Core\Event;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Comment_Access;
use GatherPress\Core\Rsvp\Query as Rsvp_Query;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use WP_Block;
use WP_Block_Type_Registry;
use WP_HTML_Tag_Processor;

/**
 * Class Rsvp_Template.
 *
 * This class manages the RSVP Template block for GatherPress, handling the
 * preparation of block output and adding hooks for customizations.
 *
 * It ensures seamless integration with WordPress's block editor and dynamic functionality.
 *
 * @since 0.33.0
 */
final class Rsvp_Template {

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
	const BLOCK_NAME = 'gatherpress/rsvp-template';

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

		add_filter( $render_block_hook, array( $this, 'ensure_block_styles_loaded' ) );
		add_filter( $render_block_hook, array( $this, 'generate_rsvp_template_block' ), 10, 3 );
		add_filter( 'render_block_core/comment-author-name', array( $this, 'add_anonymous_tooltip' ), 10, 3 );
	}

	/**
	 * Ensures that the required block styles are loaded for the `gatherpress/rsvp-template` block.
	 *
	 * This function checks if the `gatherpress/rsvp-template` block contains inner blocks and retrieves
	 * their block names. It then enqueues the associated styles for each inner block dynamically.
	 *
	 * @since 0.33.0
	 *
	 * @param string $block_content The content of the current block being rendered.
	 *
	 * @return string The filtered block content.
	 */
	public function ensure_block_styles_loaded( string $block_content ): string {
		$tag = new WP_HTML_Tag_Processor( $block_content );

		$blocks_attr = $tag->next_tag() ? $tag->get_attribute( 'data-blocks' ) : null;

		// A valueless attribute reads back as true.
		if ( ! empty( $blocks_attr ) && is_string( $blocks_attr ) ) {
			$inner_blocks = (array) json_decode( $blocks_attr, true );
			$inner_blocks = Utility::get_block_names( $inner_blocks );

			foreach ( $inner_blocks as $inner_block ) {
				$block_registry = WP_Block_Type_Registry::get_instance();
				$block_type     = $block_registry->get_registered( $inner_block );

				if ( $block_type && ! empty( $block_type->style ) ) {
					wp_enqueue_style( $block_type->style );
				}
			}
		}

		return $block_content;
	}

	/**
	 * Dynamically generates the RSVP Template block content based on event responses.
	 *
	 * This method checks if the current block is the RSVP Template block and dynamically
	 * renders its content using the event's RSVP responses. If no valid responses are
	 * found, a default template is added to maintain the block structure and enable
	 * front-end API interactions.
	 *
	 * @since 0.33.0
	 *
	 * @param string               $block_content The original block content.
	 * @param array<string, mixed> $block         The parsed block data.
	 * @param WP_Block             $instance      The block instance.
	 *
	 * @return string The dynamically generated block content.
	 */
	public function generate_rsvp_template_block( string $block_content, array $block, WP_Block $instance ): string {
		// No ancestor may provide postId (e.g. an archive, search or 404 template), so fall back to the current post.
		$post_id = (int) ( $instance->context['postId'] ?? get_the_ID() );

		if ( ! $post_id ) {
			return $block_content;
		}

		// Only process if the post type supports RSVP and the viewer may read
		// its roster: the same rule as the REST roster, so an organizer sees it
		// on a draft or private event and a password still guards it.
		if ( ! Event::can_read_rsvps( $post_id ) ) {
			return $block_content;
		}

		$rsvp = new Rsvp( $post_id );

		if ( ! $rsvp->is_enabled() ) {
			return '';
		}

		// Someone's RSVP can add a tooltip to the list after the page has loaded (see `add_anonymous_tooltip()`).
		if ( is_user_logged_in() ) {
			Assets::get_instance()->enqueue_tooltip_assets();
		}

		$responses     = $rsvp->responses()['attending']['records'];
		$block_content = '';
		$args          = array(
			'limit_enabled' => isset( $instance->context['gatherpress/rsvpLimitEnabled'] )
				? (bool) $instance->context['gatherpress/rsvpLimitEnabled']
				: false,
			'limit'         => isset( $instance->context['gatherpress/rsvpLimit'] )
				? (int) $instance->context['gatherpress/rsvpLimit']
				: 0,
		);

		// The list can come from the RSVP cache, with none of its comments loaded.
		Rsvp_Query::get_instance()->prime( array_column( $responses, 'commentId' ) );

		foreach ( $responses as $key => $record ) {
			$args['index']  = $key;
			$response_id    = intval( $record['commentId'] );
			$block_content .= $this->get_block_content( $block, $response_id, $args );
		}

		// Used for generating a parsed block for calls to API on the front end.
		$blocks = wp_json_encode(
			$block,
			JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
		);

		// Without a template there is nothing to hand the front end, so send the responses alone.
		if ( false === $blocks ) {
			return $block_content;
		}

		$rsvp_response_template = sprintf(
			'<div hidden data-wp-interactive="gatherpress"'
				. ' data-wp-watch="callbacks.renderBlocks"'
				. ' data-block-template="%1$s"'
				. ' data-block-signature="%2$s"></div>',
			esc_attr( $blocks ),
			esc_attr( self::sign_template( $blocks, $post_id ) )
		);

		return $block_content . $rsvp_response_template;
	}

	/**
	 * Signature for a template this class emitted.
	 *
	 * The front end hands the template back to the REST endpoint verbatim, so
	 * the endpoint only renders what this class wrote in the first place. The
	 * key is the site's nonce salt: stable for the site, the same for every
	 * viewer, and not derived from anything a request can influence.
	 *
	 * The signed message names this use, the site and the event along with the
	 * template, so a signature is only good for the event it was emitted on.
	 *
	 * @since 0.35.3
	 * @since 0.35.4 Added the `$post_id` parameter.
	 *
	 * @param string $template The JSON-encoded parsed block.
	 * @param int    $post_id  The event the template was emitted for.
	 *
	 * @return string The signature.
	 */
	public static function sign_template( string $template, int $post_id ): string {
		$message = implode( '|', array( self::BLOCK_NAME, get_current_blog_id(), $post_id, $template ) );

		return hash_hmac( 'sha256', $message, wp_salt( 'nonce' ) );
	}

	/**
	 * Whether a template and signature pair came from this class.
	 *
	 * @since 0.35.3
	 * @since 0.35.4 Added the `$post_id` parameter.
	 *
	 * @param string $template  The JSON-encoded parsed block.
	 * @param int    $post_id   The event the template is being rendered for.
	 * @param string $signature The signature that accompanied it.
	 *
	 * @return bool True when the signature matches the template and event.
	 */
	public static function verify_template( string $template, int $post_id, string $signature ): bool {
		return hash_equals( self::sign_template( $template, $post_id ), $signature );
	}

	/**
	 * Generates the content for an RSVP block based on the parsed block data, response ID, and additional arguments.
	 *
	 * This method renders a block with the specified parsed block data and attaches
	 * the given response ID as a context. Additional arguments can be used to control
	 * rendering behavior. The block content is wrapped in a `div` with a `data-id` attribute
	 * for identification, from `get_row_id()`.
	 *
	 * @since 0.33.0
	 * @since TBD    The `data-id` no longer carries the comment ID.
	 *
	 * @param array<string, mixed>                                  $parsed_block The parsed block data, typically from
	 *                                                                            a block's JSON structure.
	 * @param int                                                   $response_id  The ID of the response used to
	 *                                                                            populate the block's context.
	 * @param array{limit_enabled?: bool, limit?: int, index?: int} $args         Optional. Additional arguments for
	 *                                                                            rendering. Default empty array.
	 *
	 * @return string The rendered block content wrapped in a `div` with a `data-id` attribute.
	 */
	public function get_block_content( array $parsed_block, int $response_id, array $args = array() ): string {
		$render_block_hook = sprintf( 'render_block_%s', self::BLOCK_NAME );

		// Remove the filter to prevent an infinite loop caused by the filter being called within WP_Block.
		remove_filter( $render_block_hook, array( $this, 'generate_rsvp_template_block' ) );

		// Ensure proper user authentication for anonymity checks.
		Utility::ensure_user_authentication();

		// Render the block content with the provided parsed block and response ID.
		$block_content = (
			new WP_Block(
				$parsed_block,
				array( 'commentId' => $response_id )
			)
		)->render( array( 'dynamic' => true ) );

		// Re-add the filter after rendering to ensure it continues to apply to other blocks.
		add_filter( $render_block_hook, array( $this, 'generate_rsvp_template_block' ), 10, 3 );
		$class_name = '';

		// Check if the RSVP limit has been reached.
		if (
			! empty( $args ) &&
			! empty( $args['limit_enabled'] ) &&
			isset( $args['limit'], $args['index'] ) &&
			$args['index'] >= $args['limit']
		) {
			$class_name = 'gatherpress--is-hidden';
		}

		// Wrap the rendered block content in a container div with a unique data ID for the RSVP response.
		return sprintf(
			'<div class="%1$s" data-id="%2$s">%3$s</div>',
			$class_name,
			esc_attr( self::get_row_id( $response_id ) ),
			$block_content
		);
	}

	/**
	 * Tells someone who is anonymous, in a tooltip on their own name, that others don't see it.
	 *
	 * They see their name themselves, so without it the anonymous option would seem not to have worked.
	 * The tooltip replaces the link to their own profile: a link would open it when tapped, before the
	 * tooltip can be read.
	 *
	 * @since TBD
	 *
	 * @param string               $block_content The rendered `core/comment-author-name` block.
	 * @param array<string, mixed> $block         The parsed block data.
	 * @param WP_Block             $instance      The block instance.
	 *
	 * @return string The block content, with the tooltip on the viewer's own anonymous RSVP.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) -- $block is part of core's `render_block_{$name}` signature.
	 */
	public function add_anonymous_tooltip( string $block_content, array $block, WP_Block $instance ): string {
		$comment = Comment_Access::get_stored_comment( (int) ( $instance->context['commentId'] ?? 0 ) );

		if ( null === $comment || ! Comment_Access::is_own_anonymous( $comment ) ) {
			return $block_content;
		}

		// The block is one element around the name, which is text or a link.
		return (string) preg_replace_callback(
			'#^(\s*<div[^>]*>)(.*)(</div>\s*)$#s',
			static fn( array $matches ): string => sprintf(
				'%1$s<span class="gatherpress-tooltip" data-gatherpress-tooltip="%2$s" tabindex="0">%3$s</span>%4$s',
				$matches[1],
				esc_attr__( 'Others see “Anonymous”', 'gatherpress' ),
				wp_kses( $matches[2], array() ),
				$matches[3]
			),
			$block_content
		);
	}

	/**
	 * Gets the `data-id` of an attendee row, which does not reveal the RSVP's comment ID.
	 *
	 * The front end only needs each row to carry a `data-id`, so the value is a
	 * salted hash: unique and stable for each RSVP, but it cannot be turned back
	 * into the comment ID.
	 *
	 * @since 0.37.2
	 *
	 * @param int $comment_id The RSVP's comment ID.
	 *
	 * @return string The row ID, such as `rsvp-3f9a0c1d2b4e`.
	 */
	public static function get_row_id( int $comment_id ): string {
		return 'rsvp-' . substr( wp_hash( 'gatherpress_rsvp_row_' . $comment_id ), 0, 12 );
	}
}
