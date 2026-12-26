<?php
/**
 * Finds RSVPs by the ID a person has in another system.
 *
 * @package GatherPress\Core\Rsvp
 * @since TBD
 */

namespace GatherPress\Core\Rsvp;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Rsvp;
use GatherPress\Core\Traits\Singleton;
use WP_Comment;
use WP_Comment_Query;

/**
 * Class External_Id.
 *
 * A provider with `EXTERNAL_ID` identities, such as a ticketing system, knows
 * a person by its own ID. A row in `{prefix}gatherpress_rsvp_external_ids` says
 * which provider and ID an RSVP is for, so the person's RSVP to an event can be
 * found again.
 *
 * - Two providers can use the same ID for different people, so a lookup needs both.
 * - The event isn't in the table, as the RSVP's comment has it.
 * - The ID is also in the RSVP's comment meta, which it is read from. A lookup by
 *   meta is slow on an event with many RSVPs.
 *
 * @since TBD
 */
final class External_Id {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Table name format, filled with the site's table prefix.
	 *
	 * @since TBD
	 * @var string
	 */
	const TABLE_FORMAT = '%sgatherpress_rsvp_external_ids';

	/**
	 * Option holding the schema version the current site's table was created with.
	 *
	 * @since TBD
	 * @var string
	 */
	const SCHEMA_OPTION = 'gatherpress_rsvp_external_ids_schema';

	/**
	 * The table's schema version.
	 *
	 * @since TBD
	 * @var string
	 */
	const SCHEMA_VERSION = '1';

	/**
	 * Transient set when creating the table fails, so it isn't tried again on every request.
	 *
	 * @since TBD
	 * @var string
	 */
	const INSTALL_FAILED_TRANSIENT = 'gatherpress_rsvp_external_ids_install_failed';

	/**
	 * Comment query var narrowing RSVPs to one person: an array of the `provider` slug and the external `id`.
	 *
	 * @since TBD
	 * @var string
	 */
	const QUERY_VAR = 'gatherpress_external_id';

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register the install, query and cleanup hooks.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'init', array( $this, 'maybe_install' ) );
		add_filter( 'comments_clauses', array( $this, 'scope_clauses' ), 10, 2 );
		add_action( 'pre_get_comments', array( $this, 'vary_cache_key' ) );
		add_action( 'deleted_comment', array( $this, 'unlink' ), 10, 2 );
	}

	/**
	 * The current site's table.
	 *
	 * @since TBD
	 *
	 * @return string The table name.
	 */
	public static function table(): string {
		global $wpdb;

		return sprintf( self::TABLE_FORMAT, $wpdb->prefix );
	}

	/**
	 * Whether the current site's table exists with the current schema.
	 *
	 * @since TBD
	 *
	 * @return bool True once created.
	 */
	public function is_ready(): bool {
		return self::SCHEMA_VERSION === get_option( self::SCHEMA_OPTION );
	}

	/**
	 * Create the current site's table if it hasn't been created yet.
	 *
	 * Runs on every request, so a site has the table before its first RSVP
	 * with an external ID, without waiting for activation or an admin visit.
	 * A failed attempt waits an hour, so a database that refuses doesn't
	 * load the upgrade code on every request.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function maybe_install(): void {
		if ( $this->is_ready() || get_transient( self::INSTALL_FAILED_TRANSIENT ) ) {
			return;
		}

		$this->create_table();

		if ( ! $this->is_ready() ) {
			set_transient( self::INSTALL_FAILED_TRANSIENT, 1, HOUR_IN_SECONDS );
		}
	}

	/**
	 * Create or update the current site's table.
	 *
	 * The `person` key serves lookups, and the primary key the cleanup of a
	 * deleted RSVP. The provider is as long as a term slug, which it also is,
	 * and indexed as far as core indexes slugs.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function create_table(): void {
		global $wpdb;

		$table           = self::table();
		$charset_collate = $wpdb->get_charset_collate();
		$sql             = "CREATE TABLE {$table} (
					comment_id bigint(20) unsigned NOT NULL,
					provider varchar(200) NOT NULL,
					external_id bigint(20) NOT NULL,
					PRIMARY KEY  (comment_id),
					KEY person (external_id,provider(191))
				) {$charset_collate};";

		// Loading WordPress core file for dbDelta function, not importing a class.
		require_once ABSPATH . 'wp-admin/includes/upgrade.php'; // NOSONAR.

		dbDelta( $sql );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Checking the table now exists.
		if ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION );
		}
	}

	/**
	 * Store which person of a provider an RSVP is for.
	 *
	 * @since TBD
	 *
	 * @param int    $comment_id  The RSVP's comment ID.
	 * @param string $provider    The provider's slug.
	 * @param int    $external_id The person's ID in the provider's system.
	 *
	 * @return bool True when stored.
	 */
	public function link( int $comment_id, string $provider, int $external_id ): bool {
		global $wpdb;

		if ( ! $this->is_ready() ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writing a plugin-owned table.
		$linked = $wpdb->query(
			$wpdb->prepare(
				'REPLACE INTO %i (comment_id, provider, external_id) VALUES (%d, %s, %d)',
				self::table(),
				$comment_id,
				$provider,
				$external_id
			)
		);

		if ( false === $linked ) {
			// The table can be gone while the option says it's there, such as after a partial restore of the
			// database. The next request then checks, and creates it if it is.
			delete_option( self::SCHEMA_OPTION );

			return false;
		}

		// So a cached lookup that found nothing isn't used again.
		clean_comment_cache( $comment_id );

		return true;
	}

	/**
	 * Remove a deleted RSVP's row. A trashed RSVP keeps its row, since it can be restored.
	 *
	 * @since TBD
	 *
	 * @param int|string $comment_id The deleted comment ID.
	 * @param WP_Comment $comment    The deleted comment.
	 *
	 * @return void
	 */
	public function unlink( int|string $comment_id, WP_Comment $comment ): void {
		global $wpdb;

		if ( ! Rsvp::is_comment_type( $comment ) || ! $this->is_ready() ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writing a plugin-owned table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE comment_id = %d', self::table(), (int) $comment_id ) );
	}

	/**
	 * Narrow a comment query to one person's RSVPs.
	 *
	 * Without the table no RSVP can be found, so the query finds none rather
	 * than someone else's.
	 *
	 * @since TBD
	 *
	 * @param array<string, string> $clauses The query's clauses.
	 * @param WP_Comment_Query      $query   The query.
	 *
	 * @return array<string, string> The clauses, narrowed to the person.
	 */
	public function scope_clauses( array $clauses, WP_Comment_Query $query ): array {
		global $wpdb;

		$person = $query->query_vars[ self::QUERY_VAR ] ?? null;

		if ( ! is_array( $person ) ) {
			return $clauses;
		}

		if ( ! $this->is_ready() ) {
			$clauses['where'] .= ' AND 1 = 0';

			return $clauses;
		}

		$clauses['join']  .= $wpdb->prepare(
			' INNER JOIN %i AS %i ON %i.comment_id = %i.comment_ID',
			self::table(),
			'gatherpress_ei',
			'gatherpress_ei',
			$wpdb->comments
		);
		$clauses['where'] .= $wpdb->prepare(
			' AND %i.external_id = %d AND %i.provider = %s',
			'gatherpress_ei',
			$person['id'],
			'gatherpress_ei',
			$person['provider']
		);

		return $clauses;
	}

	/**
	 * Give each person's lookup its own query cache key.
	 *
	 * Core builds the key from its own query vars only, so without this the
	 * lookups of two people on one event share a cached result.
	 *
	 * @since TBD
	 *
	 * @param WP_Comment_Query $query The query.
	 *
	 * @return void
	 */
	public function vary_cache_key( WP_Comment_Query $query ): void {
		$person = $query->query_vars[ self::QUERY_VAR ] ?? null;

		if ( is_array( $person ) ) {
			$query->query_vars['cache_domain'] = ( $query->query_vars['cache_domain'] ?? 'core' )
				. ':gatherpress_external_' . $person['provider'] . '/' . $person['id'];
		}
	}
}
