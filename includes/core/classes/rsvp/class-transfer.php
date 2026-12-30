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
use GatherPress\Core\Rsvp\Response\Identity;
use GatherPress\Core\Rsvp\Response\Identity_Type;
use GatherPress\Core\Rsvp\Response\Provider\Base as Provider;
use GatherPress\Core\Rsvp\Response\Provider\Email as Email_Provider;
use GatherPress\Core\Rsvp\Response\Provider\User;
use GatherPress\Core\Rsvp\Response\Provider_Registry;
use GatherPress\Core\Rsvp\Response\Status;
use GatherPress\Core\Utility;
use GatherPress\Core\Validate;
use stdClass;
use WP_Comment;
use WP_User;

/**
 * Class Transfer.
 *
 * @since TBD
 */
final class Transfer {

	/**
	 * Meta key a comment's occurrence travels under, holding its recurrence ID.
	 *
	 * @since TBD
	 * @var string
	 */
	const OCCURRENCE_META_KEY = '_gatherpress_recurrence_id';

	/**
	 * Meta key the email address of an RSVP's account travels under, which finds the account on the other site.
	 *
	 * @since TBD
	 * @var string
	 */
	const ACCOUNT_META_KEY = '_gatherpress_rsvp_account_email';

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
	 * Leaves out the account of an anonymous RSVP if the viewer must not see whose it is.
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

		foreach ( self::selects( $prefix, $post_id, ! current_user_can( Rsvp::CAPABILITY ) ) as $select ) {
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
	 * @return array<int, stdClass[]> The meta rows by comment ID, each with a `meta_key` and `meta_value`.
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
	 * Spam is left out, as WordPress doesn't export it. An import reads them in
	 * this order: the occurrence and whose RSVP it is come first, so a duplicate
	 * is found before it has a response.
	 *
	 * @since TBD
	 *
	 * @param string $prefix         Start of the meta keys.
	 * @param int    $post_id        The event post ID.
	 * @param bool   $hide_anonymous Whether to leave out the accounts of others' anonymous RSVPs.
	 *
	 * @return string[] The prepared queries.
	 */
	private static function selects( string $prefix, int $post_id, bool $hide_anonymous = false ): array {
		global $wpdb;

		$selects = array();
		$where   = $wpdb->prepare( " WHERE c.comment_approved <> 'spam' AND c.comment_post_ID = %d", $post_id );
		$rsvps   = $where . $wpdb->prepare( ' AND c.comment_type = %s', Rsvp::COMMENT_TYPE );

		if ( Occurrence_Link::get_instance()->is_ready() ) {
			$selects[] = $wpdb->prepare(
				'SELECT c.comment_ID AS comment_id, %s AS meta_key, l.recurrence_id AS meta_value FROM %i AS c
				INNER JOIN %i AS l ON l.comment_id = c.comment_ID AND l.series_post_id = c.comment_post_ID',
				$prefix . self::OCCURRENCE_META_KEY,
				$wpdb->comments,
				Occurrence_Link::table()
			) . $where;
		}

		$selects[] = $wpdb->prepare(
			'SELECT c.comment_ID AS comment_id, %s AS meta_key, u.user_email AS meta_value FROM %i AS c
			INNER JOIN %i AS u ON u.ID = c.user_id',
			$prefix . self::ACCOUNT_META_KEY,
			$wpdb->comments,
			$wpdb->users
		) . $rsvps . ( $hide_anonymous
			? $wpdb->prepare(
				" AND ( c.user_id = %d OR NOT EXISTS (
					SELECT 1 FROM %i AS m
					WHERE m.comment_id = c.comment_ID AND m.meta_key = %s AND m.meta_value NOT IN ( '', '0' )
				) )",
				get_current_user_id(),
				$wpdb->commentmeta,
				Rsvp::ANONYMOUS_META_KEY
			)
			: '' );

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
		) . $rsvps . $wpdb->prepare(
			' ORDER BY tt.taxonomy <> %s, c.comment_ID, tt.term_taxonomy_id',
			Provider::TAXONOMY
		);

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
		$ours = array( self::OCCURRENCE_META_KEY, self::ACCOUNT_META_KEY, ...self::TAXONOMIES );

		return in_array( $meta_key, $ours, true );
	}

	/**
	 * Whether a comment meta key is one that must not leave the site.
	 *
	 * Whoever has an RSVP's token can confirm and change it, so a file must
	 * neither have this site's nor bring its own.
	 *
	 * @since TBD
	 *
	 * @param string $meta_key The meta key.
	 *
	 * @return bool True for a token, or for when it was issued.
	 */
	public static function is_secret( string $meta_key ): bool {
		return str_starts_with( $meta_key, Token::META_KEY_PREFIX . Utility::prefix_key( Token::NAME ) );
	}

	/**
	 * Turn one imported value back into what it was on the other site.
	 *
	 * Ignores a value that isn't valid, and one for a comment that can't have it.
	 *
	 * @since TBD
	 *
	 * @param int    $comment_id The imported comment's ID.
	 * @param string $meta_key   The key it traveled under.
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

		if ( self::OCCURRENCE_META_KEY === $meta_key ) {
			return self::restore_occurrence( $comment_id, $post_id, $value );
		}

		// Only an RSVP has the others.
		$restored = ! Rsvp::is_comment_type( $comment )
			|| ( self::ACCOUNT_META_KEY === $meta_key
				? self::restore_account( $comment, $value )
				: self::restore_term( $comment, $meta_key, $value ) );

		( new Cache( $post_id ) )->delete();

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
	 * The address also decides when the importer already gave the RSVP to an
	 * account. It does so for someone who wrote one of the exported posts, but
	 * to whoever gets those posts here, which can be the person importing.
	 *
	 * Without an account on this site, the RSVP keeps the address, as one made
	 * without an account does. That person hasn't agreed to this site's emails,
	 * so they don't get any about events.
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

		if ( ! is_email( $email ) ) {
			return true;
		}

		$comment_id = (int) $rsvp->comment_ID;
		$user       = get_user_by( 'email', $email );
		$user_id    = $user instanceof WP_User ? $user->ID : 0;

		// Not wp_update_comment(), which would write back the name an anonymous RSVP is shown with.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The cache is cleaned below.
		$saved = $wpdb->update(
			$wpdb->comments,
			array( 'user_id' => $user_id ) + ( $user_id ? array() : array( 'comment_author_email' => $email ) ),
			array( 'comment_ID' => $comment_id )
		);

		clean_comment_cache( $comment_id );

		if ( ! $user_id ) {
			add_comment_meta( $comment_id, 'gatherpress_event_updates_opt_in', 0, true );
		}

		self::trash_duplicate( $comment_id, $user_id ? Identity_Type::WP_USER_ID : Identity_Type::EMAIL );

		return false !== $saved;
	}

	/**
	 * Trash an imported RSVP of someone who already has one here, for the same event or occurrence of it.
	 *
	 * Records of an RSVP that was moved or canceled stay, as someone can have those besides their RSVP.
	 *
	 * @since TBD
	 *
	 * @param int           $comment_id    The imported RSVP's comment ID.
	 * @param Identity_Type $identity_type What tells whose it is.
	 * @param string        $provider      The provider's slug, which an external ID belongs to.
	 *
	 * @return void
	 */
	private static function trash_duplicate(
		int $comment_id,
		Identity_Type $identity_type,
		string $provider = ''
	): void {
		$rsvp     = Comment_Access::get_stored_comment( $comment_id );
		$identity = null !== $rsvp && in_array( $rsvp->comment_approved, array( '0', '1' ), true )
			? Storage::get_identity_from_comment( $rsvp, $identity_type )
			: null;

		if ( null === $rsvp || null === $identity || ! self::has_other_rsvp( $rsvp, $identity, $provider ) ) {
			return;
		}

		wp_trash_comment( $comment_id );

		// Shown by the importer, among its own messages.
		printf(
			/* translators: %s: The event's title. */
			esc_html__(
				'Moved an RSVP to &#8220;%s&#8221; to the trash: the attendee already has one on this site.',
				'gatherpress'
			),
			esc_html( get_the_title( (int) $rsvp->comment_post_ID ) )
		);
		echo '<br />';
	}

	/**
	 * Whether someone already has another RSVP to the same event, or to the same occurrence of it.
	 *
	 * @since TBD
	 *
	 * @param WP_Comment $rsvp     The imported RSVP.
	 * @param Identity   $identity Whose it is.
	 * @param string     $provider The provider's slug, which an external ID belongs to.
	 *
	 * @return bool True if they do.
	 */
	private static function has_other_rsvp( WP_Comment $rsvp, Identity $identity, string $provider ): bool {
		global $wpdb;

		$link       = Occurrence_Link::get_instance();
		$comment_id = (int) $rsvp->comment_ID;
		$person     = match ( $identity->type ) {
			Identity_Type::WP_USER_ID  => $wpdb->prepare( 'user_id = %d', $identity->value ),
			Identity_Type::EMAIL       => $wpdb->prepare( 'comment_author_email = %s', $identity->value ),
			Identity_Type::URL         => $wpdb->prepare( 'comment_author_url = %s', $identity->value ),
			Identity_Type::EXTERNAL_ID => $wpdb->prepare(
				'comment_ID IN ( SELECT comment_id FROM %i WHERE external_id = %d AND provider = %s )',
				External_Id::table(),
				$identity->value,
				$provider
			),
		};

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
			$slug = Email_Provider::get_slug();
		}

		// A provider or flag of a plugin this site doesn't have yet is kept for when it does.
		$is_valid = Status::TAXONOMY === $taxonomy
			? Status::NO_STATUS !== Status::try_from( $slug )
			: '' !== $slug && sanitize_key( $slug ) === $slug;

		if ( ! $is_valid ) {
			return true;
		}

		$terms = wp_set_object_terms( $comment_id, $slug, $taxonomy, Flag::TAXONOMY === $taxonomy );

		return ! is_wp_error( $terms )
			&& ( Provider::TAXONOMY !== $taxonomy || self::restore_identity( $rsvp, $slug ) );
	}

	/**
	 * Make an imported RSVP one its provider can find, unless the person already has another.
	 *
	 * Does nothing for an account's RSVP, which `restore_account()` already did this for.
	 *
	 * @since TBD
	 *
	 * @param WP_Comment $rsvp     The RSVP comment, as stored.
	 * @param string     $provider The provider's slug.
	 *
	 * @return bool False when it couldn't be saved.
	 */
	private static function restore_identity( WP_Comment $rsvp, string $provider ): bool {
		$comment_id = (int) $rsvp->comment_ID;
		$type       = Provider_Registry::from_slug( $provider )?->get_identity_type();

		// The ID itself is comment meta, which WordPress exports. The link is what finds the RSVP by it, also
		// once the plugin of a provider this site doesn't have yet is there.
		$external_id = null === $type || Identity_Type::EXTERNAL_ID === $type
			? Storage::get_identity_from_comment( $rsvp, Identity_Type::EXTERNAL_ID )
			: null;
		$saved       = null === $external_id
			|| External_Id::get_instance()->link( $comment_id, $provider, (int) $external_id->value );

		if ( null !== $external_id ) {
			$type = Identity_Type::EXTERNAL_ID;
		}

		if ( null !== $type && Identity_Type::WP_USER_ID !== $type && $saved ) {
			self::trash_duplicate( $comment_id, $type, $provider );
		}

		return $saved;
	}
}
