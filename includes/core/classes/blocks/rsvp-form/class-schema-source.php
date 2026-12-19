<?php
/**
 * Resolves whether an RSVP Form's schemas come from the shown date or its event.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Blocks\Rsvp_Form;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Blocks\Rsvp_Form;
use GatherPress\Core\Event\Current_Occurrence;
use GatherPress\Core\Event\Date_Overrides;

/**
 * Class Schema_Source.
 *
 * Resolves whether an RSVP Form's schemas come from the shown date or its event.
 *
 * On a date of a repeating event with content of its own, the RSVP Form
 * renders among the date's blocks, and its schema ID and its schemas must
 * both come from that content. Everywhere else they come from the event's.
 *
 * @since TBD
 */
final class Schema_Source {

	/**
	 * The post meta key RSVP Form schemas are stored under.
	 *
	 * @since TBD
	 * @var string
	 */
	const SCHEMAS_KEY = 'gatherpress_rsvp_form_schemas';

	/**
	 * The content an event shows: the shown date's own content, or the event's.
	 *
	 * The same choice `Date_Overrides::content()` makes for the page, so the
	 * form's schema ID comes from the blocks it renders among. The date's
	 * schemas are stored from that content when the date is saved.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return string The content, empty for a post that has none or doesn't exist.
	 */
	public static function content( int $post_id ): string {
		$override = Date_Overrides::get_instance()->current( $post_id );

		if ( $override && '' !== $override->post_content ) {
			return $override->post_content;
		}

		$post = get_post( $post_id );

		return $post ? $post->post_content : '';
	}

	/**
	 * The stored RSVP Form schemas for the content an event shows.
	 *
	 * A shown date whose own content has an RSVP Form reads only its own
	 * schemas, and none when its forms have no custom fields, since those
	 * store none. Any other date reads the event's: one whose content follows
	 * its event's again has its own schemas left from the content it had,
	 * keyed by that content's block positions, and one whose own content has
	 * no form may get a form sent from a page loaded before the date had
	 * content of its own.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return mixed The stored schemas, or an empty string when there are none. Not type-checked.
	 */
	public static function schemas( int $post_id ): mixed {
		$override = Date_Overrides::get_instance()->current( $post_id );

		if ( ! $override ) {
			return get_post_meta( $post_id, self::SCHEMAS_KEY, true );
		}

		if ( has_block( Rsvp_Form::BLOCK_NAME, $override->post_content ) ) {
			// The override's own meta, which an override doesn't read through to its event.
			return get_post_meta( $override->ID, self::SCHEMAS_KEY, true );
		}

		// The event's saved dates, so the date's meta doesn't fall through.
		$current  = Current_Occurrence::get_instance();
		$previous = $current->replace( $post_id, array() );

		try {
			return get_post_meta( $post_id, self::SCHEMAS_KEY, true );
		} finally {
			$current->replace( $post_id, $previous );
		}
	}
}
