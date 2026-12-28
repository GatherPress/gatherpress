<?php
/**
 * Shared venues and events for the venue Setup and Visibility tests.
 *
 * @package GatherPress\Core
 * @since 0.37.3
 */

namespace GatherPress\Tests\Core\Venue;

use GatherPress\Core\Event;
use GatherPress\Core\Venue;
use GatherPress\Core\Venue\Setup;

/**
 * Trait Venue_Status_Fixture.
 *
 * Makes events at venues and changes a venue's status, for the tests of
 * how a venue the viewer can't see is hidden.
 *
 * @since 0.37.3
 */
trait Venue_Status_Fixture {

	/**
	 * Creates a published venue and an event at it.
	 *
	 * @param string $password       The event's post password.
	 * @param string $venue_password Optional. The venue's post password.
	 *
	 * @return int[] The event ID and the venue term ID.
	 */
	protected function create_event_at_venue( string $password, string $venue_password = '' ): array {
		// Another venue test unregisters the venue taxonomy.
		register_taxonomy_for_object_type( Venue::TAXONOMY, Event::POST_TYPE );

		$venue_id = $this->factory()->post->create(
			array(
				'post_type'     => Venue::POST_TYPE,
				'post_status'   => 'publish',
				'post_title'    => 'Hidden Hall',
				'post_password' => $venue_password,
			)
		);
		$event_id = $this->factory()->post->create(
			array(
				'post_type'     => Event::POST_TYPE,
				'post_status'   => 'publish',
				'post_password' => $password,
			)
		);

		wp_set_post_terms( $event_id, ( new Venue( $venue_id ) )->get_term_slug(), Venue::TAXONOMY );

		$term_ids = wp_get_object_terms( $event_id, Venue::TAXONOMY, array( 'fields' => 'ids' ) );

		return array( $event_id, (int) $term_ids[0] );
	}

	/**
	 * Moves the venue of an event out of public view, or back.
	 *
	 * The venue keeps its shadow term, so the event stays attached to it, as
	 * when a site unpublishes a venue its events still use.
	 *
	 * @since 0.37.3
	 *
	 * @param int    $event_id The event post ID.
	 * @param string $status   The venue's new status: draft, pending, private, future, trash or publish.
	 *
	 * @return int The venue post ID.
	 */
	protected function set_venue_status( int $event_id, string $status ): int {
		$venue_id = Setup::get_instance()->get_venue_post_from_event_post_id( $event_id )->ID;
		$user_id  = get_current_user_id();

		if ( 'trash' === $status ) {
			wp_trash_post( $venue_id );

			return $venue_id;
		}

		// Core empties the slug of a post moved to pending by someone who can't publish it.
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$args = array(
			'ID'          => $venue_id,
			'post_status' => $status,
		);

		// A future date keeps a scheduled venue scheduled; core publishes one dated in the past.
		if ( 'future' === $status ) {
			$args['post_date']     = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
			$args['post_date_gmt'] = $args['post_date'];
		}

		wp_update_post( $args );
		wp_set_current_user( $user_id );

		return $venue_id;
	}

	/**
	 * The statuses that take a venue out of public view.
	 *
	 * @since 0.37.3
	 *
	 * @return array<string, array{0: string}>
	 */
	public function data_unpublished_venue_statuses(): array {
		return array(
			'draft'   => array( 'draft' ),
			'pending' => array( 'pending' ),
			'private' => array( 'private' ),
			'future'  => array( 'future' ),
			'trash'   => array( 'trash' ),
		);
	}

	/**
	 * Creates a published event at a venue with its own name, then gives the venue a status.
	 *
	 * @since 0.37.3
	 *
	 * @param string $title    The venue's title, which names its term.
	 * @param string $status   The venue's status.
	 * @param string $password The venue's password.
	 *
	 * @return array{0: int, 1: int, 2: int} The event ID, the venue ID and the venue's term ID.
	 */
	protected function create_event_at_named_venue(
		string $title,
		string $status = 'publish',
		string $password = ''
	): array {
		register_taxonomy_for_object_type( Venue::TAXONOMY, Event::POST_TYPE );

		$venue_id  = $this->factory()->post->create(
			array(
				'post_type'     => Venue::POST_TYPE,
				'post_status'   => 'publish',
				'post_title'    => $title,
				'post_password' => $password,
			)
		);
		$event_id  = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$term_slug = ( new Venue( $venue_id ) )->get_term_slug();

		wp_set_post_terms( $event_id, $term_slug, Venue::TAXONOMY );

		$term_id = get_term_by( 'slug', $term_slug, Venue::TAXONOMY )->term_id;

		if ( 'publish' !== $status ) {
			$this->set_venue_status( $event_id, $status );
		}

		return array( $event_id, $venue_id, $term_id );
	}
}
