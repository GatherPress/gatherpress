<?php
/**
 * Carries what WordPress leaves out of an exported RSVP or comment.
 *
 * WordPress's export has a comment and its meta, but neither its terms nor
 * whose account it belongs to, and nothing of GatherPress's own tables. This
 * gives those to an export as comment meta, and turns them back into what they
 * were when an import adds them.
 *
 * @package GatherPress\Core\Rsvp
 * @since TBD
 */

namespace GatherPress\Core\Rsvp;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event\Occurrence\Pages as Occurrence_Pages;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Flag\Base as Flag;
use GatherPress\Core\Rsvp\Response\Identity_Type;
use GatherPress\Core\Rsvp\Response\Provider\Base as Provider;
use GatherPress\Core\Rsvp\Response\Provider\Email;
use GatherPress\Core\Rsvp\Response\Provider\User;
use GatherPress\Core\Rsvp\Response\Provider_Registry;
use GatherPress\Core\Rsvp\Response\Status;
use GatherPress\Core\Validate;
use WP_Comment;
use WP_User;

/**
 * Class Transfer.
 *
 * @since TBD
 */
final class Transfer {

	/**
	 * Key a comment's occurrence travels under.
	 *
	 * @since TBD
	 * @var string
	 */
	const OCCURRENCE_KEY = '_gatherpress_recurrence_id';

	/**
	 * Key the email address of an RSVP's account travels under, which finds the account on the other site.
	 *
	 * @since TBD
	 * @var string
	 */
	const ACCOUNT_KEY = '_gatherpress_rsvp_account_email';

	/**
	 * Taxonomies whose terms travel under the taxonomy's own name.
	 *
	 * @since TBD
	 * @var string[]
	 */
	const TAXONOMIES = array( Status::TAXONOMY, Provider::TAXONOMY, Flag::TAXONOMY );

	/**
	 * How often to try saving what an export needs, since another export's writes can make the database refuse one.
	 *
	 * @since TBD
	 * @var int
	 */
	const ATTEMPTS = 5;

	/**
	 * Save what an export needs of an event's comments as comment meta.
	 *
	 * @since TBD
	 *
	 * @param string $prefix  Start of the meta keys, which only this export uses.
	 * @param int    $post_id The event post ID.
	 *
	 * @return void
	 */
	public static function stage( string $prefix, int $post_id ): void {
		global $wpdb;

		$insert = $wpdb->prepare( 'INSERT INTO %i (comment_id, meta_key, meta_value) ', $wpdb->commentmeta );

		foreach ( self::selects( $prefix, $post_id ) as $select ) {
			$attempt = 0;

			do {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- One write per kind for all of an event's comments, from pieces that are prepared.
				$saved = $wpdb->query( $insert . $select );
			} while ( false === $saved && ++$attempt < self::ATTEMPTS );
		}
	}

	/**
	 * What an export needs of an event's comments, for one that takes it without the database.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return array<int, object[]> The meta rows by comment ID, each with a `meta_key` and `meta_value`.
	 */
	public static function rows( int $post_id ): array {
		global $wpdb;

		$rows = array();

		foreach ( self::selects( '', $post_id ) as $select ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared in pieces.
			foreach ( $wpdb->get_results( $select ) as $row ) {
				$rows[ (int) $row->comment_id ][] = $row;
			}
		}

		return $rows;
	}

	/**
	 * The queries for what an export needs, each giving a `comment_id`, `meta_key` and `meta_value`.
	 *
	 * Spam is left out, as WordPress doesn't export it. The account comes
	 * before the terms, since an import reads them in this order.
	 *
	 * @since TBD
	 *
	 * @param string $prefix  Start of the meta keys.
	 * @param int    $post_id The event post ID.
	 *
	 * @return string[] The prepared queries.
	 */
	private static function selects( string $prefix, int $post_id ): array {
		global $wpdb;

		$selects = array();
		$where   = $wpdb->prepare( " WHERE c.comment_approved <> 'spam' AND c.comment_post_ID = %d", $post_id );
		$rsvps   = $where . $wpdb->prepare( ' AND c.comment_type = %s', Rsvp::COMMENT_TYPE );

		if ( Occurrence_Link::get_instance()->is_ready() ) {
			$selects[] = $wpdb->prepare(
				'SELECT c.comment_ID AS comment_id, %s AS meta_key, l.recurrence_id AS meta_value FROM %i AS c
				INNER JOIN %i AS l ON l.comment_id = c.comment_ID AND l.series_post_id = c.comment_post_ID',
				$prefix . self::OCCURRENCE_KEY,
				$wpdb->comments,
				Occurrence_Link::table()
			) . $where;
		}

		$selects[] = $wpdb->prepare(
			'SELECT c.comment_ID AS comment_id, %s AS meta_key, u.user_email AS meta_value FROM %i AS c
			INNER JOIN %i AS u ON u.ID = c.user_id',
			$prefix . self::ACCOUNT_KEY,
			$wpdb->comments,
			$wpdb->users
		) . $rsvps;

		$selects[] = $wpdb->prepare(
			'SELECT c.comment_ID AS comment_id, CONCAT( %s, tt.taxonomy ) AS meta_key, t.slug AS meta_value FROM %i AS c
			INNER JOIN %i AS tr ON tr.object_id = c.comment_ID
			INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy IN ( %s, %s, %s )
			INNER JOIN %i AS t ON t.term_id = tt.term_id',
			$prefix,
			$wpdb->comments,
			$wpdb->term_relationships,
			$wpdb->term_taxonomy,
			Status::TAXONOMY,
			Provider::TAXONOMY,
			Flag::TAXONOMY,
			$wpdb->terms
		) . $rsvps;

		return $selects;
	}

	/**
	 * Whether a comment meta key is one of those an export writes.
	 *
	 * @since TBD
	 *
	 * @param string $meta_key The meta key.
	 *
	 * @return bool True for a key to restore from.
	 */
	public static function is_key( string $meta_key ): bool {
		return in_array( $meta_key, array( self::OCCURRENCE_KEY, self::ACCOUNT_KEY, ...self::TAXONOMIES ), true );
	}

	/**
	 * Turn one imported value back into what it was on the other site.
	 *
	 * Ignores a value that isn't valid, and one for a comment that can't have it.
	 *
	 * @since TBD
	 *
	 * @param int    $comment_id The imported comment's ID.
	 * @param string $meta_key   The key it travelled under.
	 * @param mixed  $value      The value in the file.
	 *
	 * @return bool False when it's valid but couldn't be saved.
	 */
	public static function restore( int $comment_id, string $meta_key, mixed $value ): bool {
		$comment = Comment_Access::get_stored_comment( $comment_id );
		$post_id = (int) ( $comment->comment_post_ID ?? 0 );

		if ( null === $comment || ! is_string( $value ) || ! Validate::event_post_id( $post_id ) ) {
			return true;
		}

		if ( self::OCCURRENCE_KEY === $meta_key ) {
			return self::restore_occurrence( $comment_id, $post_id, $value );
		}

		if ( ! Rsvp::is_comment_type( $comment ) ) {
			return true;
		}

		$restored = self::ACCOUNT_KEY === $meta_key
			? self::restore_account( $comment, $value )
			: self::restore_term( $comment, $meta_key, $value );

		Cache::delete( $post_id );

		return $restored;
	}

	/**
	 * Link an imported comment to its occurrence.
	 *
	 * The importer adds an event's comments before its repeat rules, so whether the
	 * event has the occurrence can't be checked here. The site keeps the links of
	 * occurrences an event no longer has, so an import does too.
	 *
	 * @since TBD
	 *
	 * @param int    $comment_id    The comment ID.
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return bool False when the link couldn't be saved.
	 */
	private static function restore_occurrence( int $comment_id, int $post_id, string $recurrence_id ): bool {
		$link = Occurrence_Link::get_instance();

		return 1 !== preg_match( '/^' . Occurrence_Pages::KEY_PATTERN . '$/D', $recurrence_id )
			|| ( $link->is_ready() && $link->link( $comment_id, $post_id, $recurrence_id ) );
	}

	/**
	 * Give an imported RSVP to the account with the same email address.
	 *
	 * Without one on this site, the RSVP keeps the address, as one made without
	 * an account does. That person hasn't agreed to this site's emails, so they
	 * don't get any about events. An RSVP the person already has here wins, and
	 * the imported one goes to the trash.
	 *
	 * @since TBD
	 *
	 * @param WP_Comment $rsvp  The RSVP comment, as stored.
	 * @param string     $email The account's email address on the other site.
	 *
	 * @return bool False when it couldn't be saved.
	 */
	private static function restore_account( WP_Comment $rsvp, string $email ): bool {
		global $wpdb;

		// The importer already found the account of someone who also wrote one of the exported posts.
		if ( ! is_email( $email ) || 0 < (int) $rsvp->user_id ) {
			return true;
		}

		$comment_id = (int) $rsvp->comment_ID;
		$user       = get_user_by( 'email', $email );
		$user_id    = $user instanceof WP_User ? $user->ID : 0;

		if ( self::has_other_rsvp( $rsvp, $user_id, $email ) ) {
			wp_trash_comment( $comment_id );

			return true;
		}

		// Not wp_update_comment(), which would write back the name an anonymous RSVP is shown with.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The cache is cleaned below.
		$saved = $wpdb->update(
			$wpdb->comments,
			$user_id ? array( 'user_id' => $user_id ) : array( 'comment_author_email' => $email ),
			array( 'comment_ID' => $comment_id )
		);

		clean_comment_cache( $comment_id );

		if ( ! $user_id ) {
			add_comment_meta( $comment_id, 'gatherpress_event_updates_opt_in', 0, true );
		}

		return false !== $saved;
	}

	/**
	 * Whether someone already has another RSVP to the same event, or to the same occurrence of it.
	 *
	 * @since TBD
	 *
	 * @param WP_Comment $rsvp    The imported RSVP.
	 * @param int        $user_id The person's user ID on this site, or 0 for none.
	 * @param string     $email   The person's email address.
	 *
	 * @return bool True if they do.
	 */
	private static function has_other_rsvp( WP_Comment $rsvp, int $user_id, string $email ): bool {
		global $wpdb;

		$link       = Occurrence_Link::get_instance();
		$comment_id = (int) $rsvp->comment_ID;
		$person     = $user_id
			? $wpdb->prepare( 'user_id = %d', $user_id )
			: $wpdb->prepare( 'comment_author_email = %s', $email );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared in pieces.
		$others = array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT comment_ID FROM %i
					WHERE comment_post_ID = %d AND comment_type = %s AND comment_ID <> %d
					AND comment_approved IN ( '0', '1' ) AND ",
					$wpdb->comments,
					$rsvp->comment_post_ID,
					Rsvp::COMMENT_TYPE,
					$comment_id
				) . $person
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

		if ( ! $others ) {
			return false;
		}

		// An RSVP without a link is for the first occurrence, as is one linked to it.
		$first = (string) $link->first_occurrence( (int) $rsvp->comment_post_ID );
		$links = $link->linked_occurrences( array( $comment_id, ...$others ) );
		$own   = $links[ $comment_id ] ?? $first;

		foreach ( $others as $other ) {
			if ( ( $links[ $other ] ?? $first ) === $own ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Give an imported RSVP its response, its provider or one of its flags.
	 *
	 * @since TBD
	 *
	 * @param WP_Comment $rsvp     The RSVP comment, as stored.
	 * @param string     $taxonomy The taxonomy.
	 * @param string     $slug     The term's slug.
	 *
	 * @return bool False when it couldn't be saved.
	 */
	private static function restore_term( WP_Comment $rsvp, string $taxonomy, string $slug ): bool {
		$comment_id = (int) $rsvp->comment_ID;

		// The account isn't on this site, so the RSVP is one made by email here.
		if ( Provider::TAXONOMY === $taxonomy && User::get_slug() === $slug && ! (int) $rsvp->user_id ) {
			$slug = Email::get_slug();
		}

		// A provider or flag of a plugin this site doesn't have yet is kept for when it does.
		$is_valid = Status::TAXONOMY === $taxonomy
			? Status::NO_STATUS !== Status::try_from( $slug )
			: '' !== $slug && sanitize_key( $slug ) === $slug;

		if ( ! $is_valid ) {
			return true;
		}

		$terms = wp_set_object_terms( $comment_id, $slug, $taxonomy, Flag::TAXONOMY === $taxonomy );

		// The ID itself is comment meta, which WordPress exports. This is what finds the RSVP by it.
		$external_id = Identity_Type::EXTERNAL_ID === Provider_Registry::from_slug( $slug )?->get_identity_type()
			&& Provider::TAXONOMY === $taxonomy
				? Storage::get_identity_from_comment( $rsvp, Identity_Type::EXTERNAL_ID )
				: null;

		return ! is_wp_error( $terms )
			&& ( null === $external_id
				|| External_Id::get_instance()->link( $comment_id, $slug, (int) $external_id->value ) );
	}
}
