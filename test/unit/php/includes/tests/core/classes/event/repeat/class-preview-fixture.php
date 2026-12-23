<?php
/**
 * Shared setup for the repeat schedule preview tests.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Repeat;

use GatherPress\Core\Event\Event;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Occurrence_Link;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Trait Repeat_Preview_Fixture.
 *
 * The series, RSVPs and requests the tests of the preview's route and of
 * what it works out both need.
 *
 * @since TBD
 */
trait Repeat_Preview_Fixture {

	/**
	 * Ask the route.
	 *
	 * @since TBD
	 *
	 * @param int                  $post_id The event post ID.
	 * @param array<string, mixed> $value   The `gatherpress_repeat` value.
	 * @param array<string, mixed> $meta    The event's occurrences, if any.
	 *
	 * @return WP_REST_Response The response.
	 */
	protected function preview( int $post_id, array $value, array $meta = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/repeat-preview' );
		$body    = array(
			'post_id'            => $post_id,
			'gatherpress_repeat' => $value,
		);

		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $meta ? $body + array( 'meta' => $meta ) : $body ) );

		return rest_do_request( $request );
	}

	/**
	 * Ask the route, expecting the occurrences.
	 *
	 * @since TBD
	 *
	 * @param int                  $post_id The event post ID.
	 * @param array<string, mixed> $value   The `gatherpress_repeat` value.
	 * @param array<string, mixed> $meta    The event's occurrences, if any.
	 *
	 * @return array<string, mixed> The response's data.
	 */
	protected function preview_data( int $post_id, array $value, array $meta = array() ): array {
		$response = $this->preview( $post_id, $value, $meta );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $response->get_data();
	}

	/**
	 * The editor's occurrences for January 5, 2099 in UTC.
	 *
	 * @since TBD
	 *
	 * @param string $start The start time.
	 * @param string $end   The end time.
	 *
	 * @return array<string, mixed> The meta.
	 */
	protected function meta( string $start = '19:00:00', string $end = '20:00:00' ): array {
		return array(
			'gatherpress_datetime' => (string) wp_json_encode(
				array(
					'dateTimeStart' => "2099-01-05 {$start}",
					'dateTimeEnd'   => "2099-01-05 {$end}",
					'timezone'      => 'UTC',
				)
			),
		);
	}

	/**
	 * A weekly pattern on Mondays, as the editor sends it.
	 *
	 * @since TBD
	 *
	 * @return array<string, mixed> The pattern.
	 */
	protected function weekly(): array {
		return array(
			'frequency'       => 'WEEKLY',
			'interval'        => 1,
			'weekdays'        => array( 'MO' ),
			'month_day'       => null,
			'ordinal_weekday' => null,
			'ends_on'         => null,
		);
	}

	/**
	 * A published weekly series on Mondays at 19:00 UTC from January 5, 2099, saved as the editor saves it.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $changes Fields of its rule to change.
	 *
	 * @return int The post ID.
	 */
	protected function series( array $changes = array() ): int {
		$post_id = $this->one_off();

		( new Event( $post_id ) )->rules()->replace(
			array(
				array_merge(
					array(
						'starts_on' => '2099-01-05',
						'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
						'times'     => array( '19:00' ),
						'timezone'  => 'UTC',
						'duration'  => 60,
					),
					$changes
				),
			)
		);
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		return $post_id;
	}

	/**
	 * A draft one-off event on January 5, 2099 at 19:00 UTC.
	 *
	 * @since TBD
	 *
	 * @return int The post ID.
	 */
	protected function one_off(): int {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);

		update_post_meta( $post_id, 'gatherpress_datetime', $this->meta()['gatherpress_datetime'] );
		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-05 19:00:00',
				'datetime_end'   => '2099-01-05 20:00:00',
				'timezone'       => 'UTC',
			)
		);

		return $post_id;
	}

	/**
	 * An RSVP linked to an occurrence the series doesn't have.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $date    The occurrence's recurrence ID.
	 *
	 * @return void
	 */
	protected function orphan_rsvp( int $post_id, string $date ): void {
		$comment_id = $this->factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_approved' => 1,
			)
		);

		$this->assertTrue( Occurrence_Link::get_instance()->link( $comment_id, $post_id, $date ) );
	}

	/**
	 * An attending RSVP to one occurrence, from a new user.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $date    The occurrence's recurrence ID.
	 *
	 * @return void
	 */
	protected function rsvp( int $post_id, string $date ): void {
		$user_id = $this->factory()->user->create();
		// An occurrence past the occurrence index's horizon takes no RSVPs, so the index reaches it while this one is
		// saved.
		$reach = static fn(): int => 1200;

		add_filter( 'gatherpress_event_occurrence_index_horizon', $reach );
		$saved = ( new Rsvp( $post_id, $date ) )->save( $user_id, 'attending' );
		remove_filter( 'gatherpress_event_occurrence_index_horizon', $reach );

		$this->assertSame( 'attending', $saved['status'] );
	}
}
