<?php
/**
 * The occurrence of each comment on the Comments screen.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Event\Repeat\Rules;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;

/**
 * Class Comments_Admin.
 *
 * Adds an Event date column to the Comments screen, and an occurrence filter once
 * it's showing one repeating event's comments, as the RSVPs screen has.
 *
 * @since TBD
 */
final class Comments_Admin {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The column's name.
	 *
	 * @since TBD
	 * @var string
	 */
	const COLUMN = 'gatherpress_event_occurrence';

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register the Comments screen's hooks.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_filter( 'manage_edit-comments_columns', array( $this, 'add_column' ) );
		add_action( 'manage_comments_custom_column', array( $this, 'render_column' ), 10, 2 );
		add_action( 'restrict_manage_comments', array( $this, 'render_filter' ) );
		add_filter( 'comments_list_table_query_args', array( $this, 'filter_query' ) );
	}

	/**
	 * Add the Event date column, on a site that has a repeating event.
	 *
	 * @since TBD
	 *
	 * @param array<string, string> $columns The columns.
	 *
	 * @return array<string, string> The columns.
	 */
	public function add_column( array $columns ): array {
		$repeating = get_posts(
			array(
				'post_type'      => get_post_types_by_support( Event::SUPPORT ),
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One row, on one admin screen.
				'meta_key'       => Rules::META_KEY,
			)
		);

		if ( $repeating ) {
			$columns[ self::COLUMN ] = __( 'Occurrence', 'gatherpress' );
		}

		return $columns;
	}

	/**
	 * Print a comment's occurrence.
	 *
	 * @since TBD
	 *
	 * @param string     $column     The column.
	 * @param int|string $comment_id The comment ID.
	 *
	 * @return void
	 */
	public function render_column( string $column, int|string $comment_id ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}

		$recurrence_id = Comments::get_instance()->occurrence_of( (int) $comment_id );
		$post_id       = (int) ( get_comment( (int) $comment_id )->comment_post_ID ?? 0 );

		echo null === $recurrence_id ? '-' : esc_html(
			Occurrence_Link::get_instance()->occurrence_label( $post_id, $recurrence_id )
		);
	}

	/**
	 * Print the occurrence filter, when the screen shows one repeating event's comments.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function render_filter(): void {
		$post_id     = (int) Utility::get_http_input( INPUT_GET, 'p' );
		$occurrences = Comments::get_instance()->occurrences_with_comments( $post_id );
		$chosen      = $this->chosen_occurrence( $post_id );

		if ( ! $occurrences ) {
			return;
		}

		printf(
			'<label class="screen-reader-text" for="gatherpress-comment-occurrence">%s</label>'
				. '<select id="gatherpress-comment-occurrence" name="%s"><option value="">%s</option>',
			esc_html__( 'Filter by occurrence', 'gatherpress' ),
			esc_attr( Occurrence_Link::QUERY_VAR ),
			esc_html__( 'All occurrences', 'gatherpress' )
		);

		foreach ( $occurrences as $occurrence ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $occurrence ),
				selected( $chosen, $occurrence, false ),
				esc_html( Occurrence_Link::get_instance()->occurrence_label( $post_id, $occurrence ) )
			);
		}

		echo '</select>';
	}

	/**
	 * Narrow the Comments screen to the chosen occurrence.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $args The query args.
	 *
	 * @return array<string, mixed> The args.
	 */
	public function filter_query( array $args ): array {
		$recurrence_id = $this->chosen_occurrence( (int) ( $args['post_id'] ?? 0 ) );

		if ( '' !== $recurrence_id ) {
			$args[ Occurrence_Link::QUERY_VAR ] = $recurrence_id;
		}

		return $args;
	}

	/**
	 * The occurrence the screen is filtered to.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event the screen shows the comments of.
	 *
	 * @return string The recurrence ID, or an empty string for every occurrence.
	 */
	protected function chosen_occurrence( int $post_id ): string {
		$recurrence_id = Utility::get_http_input( INPUT_GET, Occurrence_Link::QUERY_VAR );

		if ( '' === $recurrence_id || ! $post_id ) {
			return '';
		}

		$recurrence_id = Occurrence_Link::get_instance()->current_id( $post_id, $recurrence_id );

		$occurrences = Comments::get_instance()->occurrences_with_comments( $post_id );

		return in_array( $recurrence_id, $occurrences, true ) ? $recurrence_id : '';
	}
}
