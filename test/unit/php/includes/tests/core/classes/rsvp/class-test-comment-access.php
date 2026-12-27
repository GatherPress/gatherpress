<?php
/**
 * Class handles unit tests for GatherPress\Core\Rsvp\Comment_Access.
 *
 * @package GatherPress\Core\Rsvp
 * @since 0.37.3
 */

namespace GatherPress\Tests\Core\Rsvp;

use GatherPress\Core\Event;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Comment_Access;
use GatherPress\Tests\Base;
use WP_Comment;
use WP_Error;
use WP_REST_Comments_Controller;
use WP_REST_Posts_Controller;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Class Test_Comment_Access.
 *
 * @coversDefaultClass \GatherPress\Core\Rsvp\Comment_Access
 */
class Test_Comment_Access extends Base {

	/**
	 * Coverage for __construct and setup_hooks.
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Comment_Access::get_instance();
		$hooks    = array(
			array(
				'type'     => 'filter',
				'name'     => 'get_comment',
				'priority' => 10,
				'callback' => array( $instance, 'prepare_rsvp_comment' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'rest_prepare_comment',
				'priority' => 10,
				'callback' => array( $instance, 'mask_anonymous_rsvp_rest_author' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'rest_request_before_callbacks',
				'priority' => 10,
				'callback' => array( $instance, 'hide_rsvp_from_comment_route' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'map_meta_cap',
				'priority' => 10,
				'callback' => array( $instance, 'require_rsvp_capability_to_edit' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'comment_notification_recipients',
				'priority' => 10,
				'callback' => array( $instance, 'remove_rsvp_notification_emails' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'comment_text',
				'priority' => 10,
				'callback' => array( $instance, 'maybe_hide_rsvp_comment_content' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * Coverage for remove_rsvp_notification_emails method.
	 *
	 * @covers ::remove_rsvp_notification_emails
	 *
	 * @return void
	 */
	public function test_remove_rsvp_notification_emails(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Create an RSVP comment.
		$rsvp_comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		// Create a regular comment.
		$regular_comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
			)
		);

		$instance = Comment_Access::get_instance();
		$emails   = array( 'test@example.com', 'admin@example.com' );

		// For RSVP comments, should return empty array.
		$result = $instance->remove_rsvp_notification_emails( $emails, (string) $rsvp_comment_id );
		$this->assertSame( array(), $result );

		// For regular comments, should return original emails.
		$result = $instance->remove_rsvp_notification_emails( $emails, (string) $regular_comment_id );
		$this->assertSame( $emails, $result );
	}

	/**
	 * Coverage for maybe_hide_rsvp_comment_content method.
	 *
	 * @covers ::maybe_hide_rsvp_comment_content
	 *
	 * @return void
	 */
	public function test_maybe_hide_rsvp_comment_content(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$rsvp_comment = $this->factory->comment->create_and_get(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
				'comment_content' => 'Private RSVP note',
			)
		);

		$regular_comment = $this->factory->comment->create_and_get(
			array(
				'comment_post_ID' => $post_id,
				'comment_content' => 'Regular comment',
			)
		);

		$instance = Comment_Access::get_instance();

		// For RSVP comments, content should be hidden for non-moderators.
		$result = $instance->maybe_hide_rsvp_comment_content( 'Private RSVP note', $rsvp_comment );
		$this->assertSame( '', $result );

		// For regular comments, content should be preserved.
		$result = $instance->maybe_hide_rsvp_comment_content( 'Regular comment', $regular_comment );
		$this->assertSame( 'Regular comment', $result );
	}

	/**
	 * Coverage for maybe_hide_rsvp_comment_content with null comment.
	 *
	 * @covers ::maybe_hide_rsvp_comment_content
	 *
	 * @return void
	 */
	public function test_maybe_hide_rsvp_comment_content_null_comment(): void {
		$instance = Comment_Access::get_instance();

		$result = $instance->maybe_hide_rsvp_comment_content( 'Test content', null );
		$this->assertSame( 'Test content', $result );
	}

	/**
	 * Coverage for maybe_hide_rsvp_comment_content with moderator capability.
	 *
	 * @covers ::maybe_hide_rsvp_comment_content
	 *
	 * @return void
	 */
	public function test_maybe_hide_rsvp_comment_content_moderator(): void {
		$user_id = $this->factory->user->create(
			array(
				'role' => 'administrator',
			)
		);
		wp_set_current_user( $user_id );

		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$rsvp_comment = $this->factory->comment->create_and_get(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
				'comment_content' => 'Private RSVP note',
			)
		);

		$instance = Comment_Access::get_instance();

		// For RSVP comments, content should be visible for moderators.
		$result = $instance->maybe_hide_rsvp_comment_content( 'Private RSVP note', $rsvp_comment );
		$this->assertSame( 'Private RSVP note', $result );

		wp_set_current_user( 0 );
	}

	/**
	 * Builds an RSVP comment, optionally flagged anonymous.
	 *
	 * @param bool $anonymous Whether the responder asked to stay anonymous.
	 *
	 * @return WP_Comment The RSVP comment.
	 */
	protected function make_rsvp_comment( bool $anonymous ): WP_Comment {
		$comment_id = $this->factory->comment->create(
			array(
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'comment_author'       => 'Real Name',
				'comment_author_email' => 'real@example.test',
				'comment_author_url'   => 'https://example.test/real',
			)
		);

		if ( $anonymous ) {
			update_comment_meta( $comment_id, Rsvp::ANONYMOUS_META_KEY, 1 );
		}

		// WP_Comment::get_instance() skips the `get_comment` filter, so this
		// returns the stored comment rather than one the mask already touched.
		return WP_Comment::get_instance( $comment_id );
	}

	/**
	 * Code that acts on an RSVP gets it as stored, where a reader gets it masked.
	 *
	 * @since TBD
	 *
	 * @covers ::get_stored_comment
	 *
	 * @return void
	 */
	public function test_get_stored_comment(): void {
		wp_set_current_user( 0 );

		$comment_id = (int) $this->make_rsvp_comment( true )->comment_ID;
		$stored     = Comment_Access::get_stored_comment( $comment_id );

		$this->assertSame( 'Real Name', $stored->comment_author );
		$this->assertSame( 'real@example.test', $stored->comment_author_email );
		$this->assertSame( '', get_comment( $comment_id )->comment_author_email, 'Everyone else gets the mask.' );
		$this->assertNull( Comment_Access::get_stored_comment( 0 ), 'There is no comment 0.' );
		$this->assertNull( Comment_Access::get_stored_comment( PHP_INT_MAX ), 'Nor one that was never made.' );
	}

	/**
	 * An anonymous responder's identity is withheld from a viewer who cannot
	 * edit posts, and the stored comment keeps its real values.
	 *
	 * @covers ::prepare_rsvp_comment
	 *
	 * @return void
	 */
	public function test_prepare_rsvp_comment_withholds_for_public(): void {
		$instance = Comment_Access::get_instance();

		wp_set_current_user( 0 );

		$comment = $this->make_rsvp_comment( true );
		$masked  = $instance->prepare_rsvp_comment( $comment );

		$this->assertSame( __( 'Anonymous', 'gatherpress' ), $masked->comment_author );
		$this->assertSame( '', $masked->comment_author_email );
		$this->assertSame( '', $masked->comment_author_url );
		$this->assertSame(
			'Real Name',
			$comment->comment_author,
			'The mask is applied to a clone, so the original keeps its values.'
		);
	}

	/**
	 * The identity is left alone for anything that is not an anonymous RSVP
	 * being read by an unprivileged viewer.
	 *
	 * @covers ::prepare_rsvp_comment
	 *
	 * @return void
	 */
	public function test_prepare_rsvp_comment_leaves_others_alone(): void {
		$instance = Comment_Access::get_instance();

		wp_set_current_user( 0 );

		$this->assertNull(
			$instance->prepare_rsvp_comment( null ),
			'A value that is not a comment passes through untouched.'
		);

		$regular = get_comment( $this->factory->comment->create( array( 'comment_author' => 'Real Name' ) ) );
		$this->assertSame(
			'Real Name',
			$instance->prepare_rsvp_comment( $regular )->comment_author,
			'A comment that is not an RSVP is never masked.'
		);

		$named = $this->make_rsvp_comment( false );
		$this->assertSame(
			'Real Name',
			$instance->prepare_rsvp_comment( $named )->comment_author,
			'An RSVP that is not anonymous keeps its identity.'
		);

		$anonymous = $this->make_rsvp_comment( true );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame(
			'Real Name',
			$instance->prepare_rsvp_comment( $anonymous )->comment_author,
			'A viewer who can edit posts still sees the responder.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * The REST response withholds the author ID for a masked responder, and
	 * leaves every other response untouched.
	 *
	 * @covers ::mask_anonymous_rsvp_rest_author
	 *
	 * @return void
	 */
	public function test_mask_anonymous_rsvp_rest_author(): void {
		$instance = Comment_Access::get_instance();

		wp_set_current_user( 0 );

		$masked = $instance->prepare_rsvp_comment( $this->make_rsvp_comment( true ) );
		$this->assertSame(
			0,
			$instance->mask_anonymous_rsvp_rest_author(
				new WP_REST_Response( array( 'author' => 7 ) ),
				$masked
			)->get_data()['author'],
			'A masked responder has no author ID in the response.'
		);

		$this->assertArrayNotHasKey(
			'author',
			$instance->mask_anonymous_rsvp_rest_author(
				new WP_REST_Response( array( 'id' => 1 ) ),
				$masked
			)->get_data(),
			'A response without an author field is left as it is.'
		);

		$this->assertSame(
			7,
			$instance->mask_anonymous_rsvp_rest_author(
				new WP_REST_Response( array( 'author' => 7 ) ),
				$this->make_rsvp_comment( false )
			)->get_data()['author'],
			'An RSVP that is not masked keeps its author ID.'
		);

		$regular = get_comment(
			$this->factory->comment->create(
				array( 'comment_author' => __( 'Anonymous', 'gatherpress' ) )
			)
		);
		$this->assertSame(
			7,
			$instance->mask_anonymous_rsvp_rest_author(
				new WP_REST_Response( array( 'author' => 7 ) ),
				$regular
			)->get_data()['author'],
			'A non-RSVP comment named Anonymous is not treated as masked.'
		);
	}

	/**
	 * Anonymity yields only to the capability that manages RSVPs, so roles that
	 * can write posts without moderating them still see a masked responder.
	 *
	 * @covers ::prepare_rsvp_comment
	 *
	 * @return void
	 */
	public function test_prepare_rsvp_comment_pivots_on_rsvp_capability(): void {
		$instance = Comment_Access::get_instance();
		$comment  = $this->make_rsvp_comment( true );
		$expected = array(
			'subscriber'    => __( 'Anonymous', 'gatherpress' ),
			'contributor'   => __( 'Anonymous', 'gatherpress' ),
			'author'        => __( 'Anonymous', 'gatherpress' ),
			'editor'        => 'Real Name',
			'administrator' => 'Real Name',
		);

		foreach ( $expected as $role => $author ) {
			wp_set_current_user( $this->factory->user->create( array( 'role' => $role ) ) );

			$this->assertSame(
				$author,
				$instance->prepare_rsvp_comment( $comment )->comment_author,
				sprintf( 'A %s sees the wrong responder.', $role )
			);
		}

		wp_set_current_user( 0 );
	}

	/**
	 * A response saved through the store carries no author URL, so the
	 * responder's profile is resolved from their account -- unless a URL was
	 * already saved with it, or the responder is withheld.
	 *
	 * @covers ::prepare_rsvp_comment
	 *
	 * @return void
	 */
	public function test_prepare_rsvp_comment_resolves_author_url(): void {
		$instance = Comment_Access::get_instance();
		$user_id  = $this->factory->user->create();

		wp_set_current_user( 0 );

		$comment_id = $this->factory->comment->create(
			array(
				'comment_type'       => Rsvp::COMMENT_TYPE,
				'user_id'            => $user_id,
				'comment_author_url' => '',
			)
		);
		$comment    = WP_Comment::get_instance( $comment_id );

		$this->assertSame(
			get_author_posts_url( $user_id ),
			$instance->prepare_rsvp_comment( $comment )->comment_author_url,
			'An empty author URL resolves to the responder profile.'
		);

		$saved_id = $this->factory->comment->create(
			array(
				'comment_type'       => Rsvp::COMMENT_TYPE,
				'user_id'            => $user_id,
				'comment_author_url' => 'https://example.test/saved',
			)
		);

		$this->assertSame(
			'https://example.test/saved',
			$instance->prepare_rsvp_comment( WP_Comment::get_instance( $saved_id ) )->comment_author_url,
			'A URL saved with the response is kept, so a URL identity is never rewritten.'
		);

		$guest_id = $this->factory->comment->create(
			array(
				'comment_type'       => Rsvp::COMMENT_TYPE,
				'user_id'            => 0,
				'comment_author_url' => '',
			)
		);

		$this->assertSame(
			'',
			$instance->prepare_rsvp_comment( WP_Comment::get_instance( $guest_id ) )->comment_author_url,
			'A response with no account behind it resolves to nothing.'
		);

		$anonymous_id = $this->factory->comment->create(
			array(
				'comment_type'       => Rsvp::COMMENT_TYPE,
				'user_id'            => $user_id,
				'comment_author_url' => '',
			)
		);
		update_comment_meta( $anonymous_id, Rsvp::ANONYMOUS_META_KEY, 1 );

		$this->assertSame(
			'',
			$instance->prepare_rsvp_comment( WP_Comment::get_instance( $anonymous_id ) )->comment_author_url,
			'A withheld responder is never linked.'
		);

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame(
			get_author_posts_url( $user_id ),
			$instance->prepare_rsvp_comment( WP_Comment::get_instance( $anonymous_id ) )->comment_author_url,
			'A viewer who already sees the responder gets the link too.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * A response saved before the store stopped writing an address into the
	 * display-name column still carries one, so it is withheld on read.
	 *
	 * @covers ::prepare_rsvp_comment
	 *
	 * @return void
	 */
	public function test_prepare_rsvp_comment_withholds_a_stored_address(): void {
		$instance = Comment_Access::get_instance();
		$email    = 'legacy-row@example.test';
		$comment  = WP_Comment::get_instance(
			$this->factory->comment->create(
				array(
					'comment_type'         => Rsvp::COMMENT_TYPE,
					'comment_author'       => $email,
					'comment_author_email' => $email,
					'user_id'              => 0,
				)
			)
		);

		wp_set_current_user( 0 );
		$this->assertSame(
			__( 'Attendee', 'gatherpress' ),
			$instance->prepare_rsvp_comment( $comment )->comment_author,
			'An address standing in for a name is withheld.'
		);

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame(
			$email,
			$instance->prepare_rsvp_comment( $comment )->comment_author,
			'Whoever manages RSVPs still sees what was saved.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * An account whose display name is an address keeps it, because that is
	 * what core publishes for anyone who registered with one.
	 *
	 * @covers ::prepare_rsvp_comment
	 *
	 * @return void
	 */
	public function test_prepare_rsvp_comment_keeps_a_display_name_that_is_an_address(): void {
		$instance = Comment_Access::get_instance();
		$user_id  = $this->factory->user->create(
			array(
				'display_name' => 'login@example.test',
				'user_email'   => 'account@example.test',
			)
		);
		$comment  = WP_Comment::get_instance(
			$this->factory->comment->create(
				array(
					'comment_type'         => Rsvp::COMMENT_TYPE,
					'comment_author'       => 'login@example.test',
					'comment_author_email' => 'account@example.test',
					'user_id'              => $user_id,
				)
			)
		);

		wp_set_current_user( 0 );

		$this->assertSame(
			'login@example.test',
			$instance->prepare_rsvp_comment( $comment )->comment_author,
			'A name that merely looks like an address is not the legacy write, so it stands.'
		);
	}

	/**
	 * A response that both carries a stored address and lacks a URL gets both
	 * treatments, because the two conditions are independent.
	 *
	 * @covers ::prepare_rsvp_comment
	 *
	 * @return void
	 */
	public function test_prepare_rsvp_comment_withholds_an_address_and_still_resolves_the_url(): void {
		$instance = Comment_Access::get_instance();
		$email    = 'both@example.test';
		$user_id  = $this->factory->user->create( array( 'user_email' => $email ) );
		$comment  = WP_Comment::get_instance(
			$this->factory->comment->create(
				array(
					'comment_type'         => Rsvp::COMMENT_TYPE,
					'comment_author'       => $email,
					'comment_author_email' => $email,
					'comment_author_url'   => '',
					'user_id'              => $user_id,
				)
			)
		);

		wp_set_current_user( 0 );

		$prepared = $instance->prepare_rsvp_comment( $comment );

		$this->assertSame(
			__( 'Attendee', 'gatherpress' ),
			$prepared->comment_author,
			'The stored address is still withheld.'
		);
		$this->assertSame(
			get_author_posts_url( $user_id ),
			$prepared->comment_author_url,
			'And the link the store never wrote is still resolved.'
		);
	}

	/**
	 * Two columns that match on something other than an address are left
	 * alone, since there is no address to keep back.
	 *
	 * @covers ::prepare_rsvp_comment
	 *
	 * @return void
	 */
	public function test_prepare_rsvp_comment_keeps_matching_columns_that_are_not_an_address(): void {
		global $wpdb;

		$instance   = Comment_Access::get_instance();
		$comment_id = $this->factory->comment->create(
			array(
				'comment_type'   => Rsvp::COMMENT_TYPE,
				'comment_author' => 'Bob Smith',
				'user_id'        => 0,
			)
		);

		// Written directly because the comment API sanitizes the address
		// column; only an import or a migration reaches this shape.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->comments,
			array( 'comment_author_email' => 'Bob Smith' ),
			array( 'comment_ID' => $comment_id )
		);
		clean_comment_cache( $comment_id );

		wp_set_current_user( 0 );

		$this->assertSame(
			'Bob Smith',
			$instance->prepare_rsvp_comment( WP_Comment::get_instance( $comment_id ) )->comment_author,
			'Matching columns holding a name rather than an address are not renamed.'
		);
	}

	/**
	 * Make a published event with one approved RSVP from a member.
	 *
	 * @since 0.37.2
	 *
	 * @return array{event: int, member: int, rsvp: int} The event, the member and the RSVP comment IDs.
	 */
	protected function make_approved_member_rsvp(): array {
		$event_id = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$member   = $this->factory->user->create( array( 'role' => 'subscriber' ) );
		$rsvp_id  = $this->factory->comment->create(
			array(
				'comment_post_ID'  => $event_id,
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_approved' => 1,
				'comment_author'   => 'Member Name',
				'user_id'          => $member,
			)
		);

		return array(
			'event'  => $event_id,
			'member' => $member,
			'rsvp'   => $rsvp_id,
		);
	}

	/**
	 * Send a request through the REST server.
	 *
	 * @since 0.37.2
	 *
	 * @param string               $method The HTTP method.
	 * @param string               $route  The route.
	 * @param array<string, mixed> $query  Query parameters.
	 *
	 * @return WP_REST_Response The response.
	 */
	protected function rest( string $method, string $route, array $query = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		$request->set_query_params( $query );

		return rest_do_request( $request );
	}

	/**
	 * The comment route answers for an RSVP as it does for a comment ID that
	 * does not exist, unless the caller manages RSVPs or wrote the RSVP.
	 *
	 * @since 0.37.2
	 * @covers ::hide_rsvp_from_comment_route
	 *
	 * @return void
	 */
	public function test_comment_route_answers_for_an_rsvp_as_for_a_missing_comment(): void {
		$ids     = $this->make_approved_member_rsvp();
		$route   = '/wp/v2/comments/' . $ids['rsvp'];
		$missing = $this->rest( 'GET', '/wp/v2/comments/' . ( $ids['rsvp'] + 1000 ) );

		$this->assertSame( 404, $missing->get_status(), 'A comment ID that does not exist gets a 404.' );

		wp_set_current_user( 0 );
		$this->assertSame( 404, $this->rest( 'GET', $route )->get_status(), 'Logged out.' );
		$this->assertSame(
			$missing->get_data(),
			$this->rest( 'GET', $route )->get_data(),
			'Logged out: the same body as a comment ID that does not exist.'
		);
		$this->assertSame(
			$missing->get_data(),
			$this->rest( 'GET', $route, array( 'context' => 'embed' ) )->get_data(),
			'Logged out, embed context: the same body as a comment ID that does not exist.'
		);
		$this->assertSame(
			array( $missing->get_status(), $missing->get_data() ),
			array( $this->rest( 'DELETE', $route )->get_status(), $this->rest( 'DELETE', $route )->get_data() ),
			'Logged out, delete: the same answer as a comment ID that does not exist.'
		);
		$this->assertSame(
			$missing->get_data(),
			$this->rest( 'POST', $route )->get_data(),
			'Logged out, update: the same body as a comment ID that does not exist.'
		);

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame(
			array( 404, $missing->get_data() ),
			array( $this->rest( 'GET', $route )->get_status(), $this->rest( 'GET', $route )->get_data() ),
			'A member who did not write the RSVP: the same answer as a comment ID that does not exist.'
		);

		wp_set_current_user( $ids['member'] );
		$own = $this->rest( 'GET', $route );
		$this->assertSame( 200, $own->get_status(), 'The member who wrote the RSVP reads it.' );
		$this->assertSame( $ids['rsvp'], $own->get_data()['id'] );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 200, $this->rest( 'GET', $route )->get_status(), 'An editor reads the RSVP.' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 200, $this->rest( 'GET', $route )->get_status(), 'An administrator reads the RSVP.' );

		// The author of the event can edit the event without managing RSVPs.
		wp_set_current_user( $this->make_author_of( $ids['event'] ) );
		$this->assertFalse( current_user_can( Rsvp::CAPABILITY ), 'An author does not manage RSVPs.' );
		$this->assertSame(
			array( 404, $missing->get_data() ),
			array( $this->rest( 'GET', $route )->get_status(), $this->rest( 'GET', $route )->get_data() ),
			'The author of the event: the same answer as a comment ID that does not exist.'
		);
	}

	/**
	 * Make an Author and give them an event.
	 *
	 * @since 0.37.3
	 *
	 * @param int $event_id The event post ID.
	 *
	 * @return int The Author's user ID.
	 */
	protected function make_author_of( int $event_id ): int {
		$author = $this->factory->user->create( array( 'role' => 'author' ) );

		wp_update_post(
			array(
				'ID'          => $event_id,
				'post_author' => $author,
			)
		);

		return $author;
	}

	/**
	 * Coverage for require_rsvp_capability_to_edit.
	 *
	 * @since 0.37.3
	 * @covers ::require_rsvp_capability_to_edit
	 *
	 * @return void
	 */
	public function test_require_rsvp_capability_to_edit(): void {
		$ids      = $this->make_approved_member_rsvp();
		$comment  = $this->factory->comment->create( array( 'comment_post_ID' => $ids['event'] ) );
		$instance = Comment_Access::get_instance();
		$caps     = array( 'edit_posts' );

		$this->assertSame(
			array( Rsvp::CAPABILITY ),
			$instance->require_rsvp_capability_to_edit( $caps, 'edit_comment', 1, array( $ids['rsvp'] ) ),
			'Failed to assert editing an RSVP takes the capability that manages RSVPs.'
		);
		$this->assertSame(
			$caps,
			$instance->require_rsvp_capability_to_edit( $caps, 'edit_comment', 1, array( $comment ) ),
			'Failed to assert an ordinary comment is left alone.'
		);
		$this->assertSame(
			$caps,
			$instance->require_rsvp_capability_to_edit( $caps, 'edit_post', 1, array( $ids['rsvp'] ) ),
			'Failed to assert another capability is left alone.'
		);
		$this->assertSame(
			$caps,
			$instance->require_rsvp_capability_to_edit( $caps, 'edit_comment', 1, array() ),
			'Failed to assert a check without a comment ID is left alone.'
		);
		$this->assertSame(
			$caps,
			$instance->require_rsvp_capability_to_edit( $caps, 'edit_comment', 1, array( $ids['rsvp'] + 1000 ) ),
			'Failed to assert an ID that names no comment is left alone.'
		);
	}

	/**
	 * The author of an event cannot change an RSVP on it through the comment
	 * route, and someone who manages RSVPs can.
	 *
	 * @since 0.37.3
	 * @covers ::require_rsvp_capability_to_edit
	 * @covers ::hide_rsvp_from_comment_route
	 *
	 * @return void
	 */
	public function test_comment_route_takes_rsvp_capability_to_change_an_rsvp(): void {
		global $wpdb;

		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$rsvp_id  = $this->factory->comment->create(
			array(
				'comment_post_ID'      => $event_id,
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'comment_approved'     => 1,
				'comment_author_email' => 'confirmed@example.com',
			)
		);
		$update   = function () use ( $rsvp_id ): WP_REST_Response {
			$request = new WP_REST_Request( 'POST', '/wp/v2/comments/' . $rsvp_id );
			$request->set_body_params( array( 'author_email' => 'someone-else@example.com' ) );

			return rest_do_request( $request );
		};
		// The stored address, since reading the comment can withhold it.
		$stored = static function () use ( $wpdb, $rsvp_id ): string {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return (string) $wpdb->get_var(
				$wpdb->prepare( "SELECT comment_author_email FROM {$wpdb->comments} WHERE comment_ID = %d", $rsvp_id )
			);
		};

		wp_set_current_user( $this->make_author_of( $event_id ) );

		$this->assertTrue( current_user_can( 'edit_post', $event_id ), 'The author can edit the event.' );
		$this->assertFalse(
			current_user_can( 'edit_comment', $rsvp_id ),
			'Failed to assert the author of the event cannot edit its RSVP.'
		);
		$this->assertSame( 404, $update()->get_status(), 'Failed to assert the author is refused.' );
		$this->assertSame( 'confirmed@example.com', $stored(), 'Failed to assert the address is unchanged.' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 200, $update()->get_status(), 'Failed to assert an editor can change the RSVP.' );
		$this->assertSame( 'someone-else@example.com', $stored(), 'Failed to assert the editor changed the address.' );

		wp_set_current_user( 0 );
	}

	/**
	 * An RSVP sent without a site account has no owner on the comment route,
	 * so a visitor, whose user ID is also 0, does not read it as theirs.
	 *
	 * @since 0.37.2
	 * @covers ::hide_rsvp_from_comment_route
	 *
	 * @return void
	 */
	public function test_comment_route_hides_an_rsvp_without_an_account(): void {
		$ids     = $this->make_approved_member_rsvp();
		$rsvp_id = $this->factory->comment->create(
			array(
				'comment_post_ID'      => $ids['event'],
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'comment_approved'     => 1,
				'comment_author'       => 'Email Name',
				'comment_author_email' => 'email@example.test',
				'user_id'              => 0,
			)
		);

		wp_set_current_user( 0 );

		$this->assertSame( 404, $this->rest( 'GET', '/wp/v2/comments/' . $rsvp_id )->get_status() );
	}

	/**
	 * The member who sent an anonymous RSVP still reads it on the comment
	 * route, with the author withheld as for anyone else.
	 *
	 * @since 0.37.2
	 * @covers ::hide_rsvp_from_comment_route
	 *
	 * @return void
	 */
	public function test_comment_route_answers_the_owner_of_an_anonymous_rsvp(): void {
		$ids = $this->make_approved_member_rsvp();

		add_comment_meta( $ids['rsvp'], Rsvp::ANONYMOUS_META_KEY, 1 );
		wp_set_current_user( $ids['member'] );

		$response = $this->rest( 'GET', '/wp/v2/comments/' . $ids['rsvp'] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $ids['rsvp'], $response->get_data()['id'] );
		$this->assertSame( $ids['member'], $response->get_data()['author'], 'They get their own user ID.' );
	}

	/**
	 * An anonymous RSVP hides its sender from everyone but themselves and those who manage RSVPs.
	 *
	 * @since TBD
	 *
	 * @covers ::is_anonymous
	 * @covers ::is_own_anonymous
	 * @covers ::is_hidden_from_viewer
	 * @covers ::prepare_rsvp_comment
	 *
	 * @return void
	 */
	public function test_an_anonymous_rsvp_shows_its_sender_their_own_name(): void {
		$sender  = $this->factory->user->create( array( 'role' => 'subscriber' ) );
		$viewers = array(
			'sender'  => array( $sender, 'Real Name', true ),
			'member'  => array( $this->factory->user->create( array( 'role' => 'subscriber' ) ), 'Anonymous', false ),
			'manager' => array( $this->factory->user->create( array( 'role' => 'editor' ) ), 'Real Name', false ),
			// An RSVP without an account has the user ID 0 too, so being logged out must not match it.
			'visitor' => array( 0, 'Anonymous', false ),
		);

		foreach ( array( $sender, 0 ) as $user_id ) {
			$comment          = $this->make_rsvp_comment( true );
			$comment->user_id = (string) $user_id;

			foreach ( $viewers as $viewer => list( $viewer_id, $name, $is_own ) ) {
				wp_set_current_user( $viewer_id );

				$is_own = $is_own && $user_id;
				$name   = 'sender' === $viewer && ! $is_own ? 'Anonymous' : $name;

				$this->assertSame( $is_own, Comment_Access::is_own_anonymous( $comment ), $viewer );
				$this->assertSame( 'Anonymous' === $name, Comment_Access::is_hidden_from_viewer( $comment ), $viewer );
				$this->assertSame(
					$name,
					Comment_Access::get_instance()->prepare_rsvp_comment( $comment )->comment_author,
					$viewer
				);
			}
		}

		wp_set_current_user( $sender );

		$public          = $this->make_rsvp_comment( false );
		$public->user_id = (string) $sender;

		$this->assertFalse( Comment_Access::is_own_anonymous( $public ), 'A public RSVP hides nothing.' );
		$this->assertFalse( Comment_Access::is_hidden_from_viewer( $public ) );
	}

	/**
	 * A comment that is not an RSVP reads as it always has.
	 *
	 * @since 0.37.2
	 * @covers ::hide_rsvp_from_comment_route
	 *
	 * @return void
	 */
	public function test_comment_route_leaves_other_comments_alone(): void {
		$post_id    = $this->factory->post->create( array( 'post_status' => 'publish' ) );
		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_approved' => 1,
			)
		);

		wp_set_current_user( 0 );

		$this->assertSame(
			200,
			$this->rest( 'GET', '/wp/v2/comments/' . $comment_id )->get_status(),
			'An approved comment still reads for a visitor.'
		);
	}

	/**
	 * The check leaves alone a request it does not apply to, and an error an
	 * earlier step already returned.
	 *
	 * @since 0.37.2
	 * @covers ::hide_rsvp_from_comment_route
	 *
	 * @return void
	 */
	public function test_hide_rsvp_from_comment_route_passes_other_requests_through(): void {
		$instance = Comment_Access::get_instance();
		$ids      = $this->make_approved_member_rsvp();
		$request  = new WP_REST_Request( 'GET', '/wp/v2/comments/' . $ids['rsvp'] );
		$request->set_url_params( array( 'id' => $ids['rsvp'] ) );
		$comments = new WP_REST_Comments_Controller();
		$error    = new WP_Error( 'earlier', 'Earlier error.' );

		wp_set_current_user( 0 );

		$this->assertNull(
			$instance->hide_rsvp_from_comment_route( null, array( 'callback' => 'strlen' ), $request ),
			'A handler that is not a callback array is left alone.'
		);
		$this->assertNull(
			$instance->hide_rsvp_from_comment_route( null, array(), $request ),
			'A handler with no callback is left alone.'
		);
		$this->assertNull(
			$instance->hide_rsvp_from_comment_route( null, array( 'callback' => array() ), $request ),
			'A callback array with no object is left alone.'
		);
		$this->assertNull(
			$instance->hide_rsvp_from_comment_route( null, array( 'callback' => array( $comments ) ), $request ),
			'A callback array with no method is left alone.'
		);
		$this->assertNull(
			$instance->hide_rsvp_from_comment_route(
				null,
				array( 'callback' => array( new WP_REST_Posts_Controller( 'post' ), 'get_item' ) ),
				$request
			),
			'A handler from another controller is left alone.'
		);
		$this->assertNull(
			$instance->hide_rsvp_from_comment_route(
				null,
				array( 'callback' => array( $comments, 'get_items' ) ),
				$request
			),
			'The comment list is left to the query, which already leaves RSVPs out.'
		);
		$this->assertSame(
			$error,
			$instance->hide_rsvp_from_comment_route(
				$error,
				array( 'callback' => array( $comments, 'get_item' ) ),
				$request
			),
			'An error from an earlier step is kept.'
		);

		$hidden = $instance->hide_rsvp_from_comment_route(
			null,
			array( 'callback' => array( $comments, 'get_item' ) ),
			$request
		);

		$this->assertInstanceOf( WP_Error::class, $hidden );
		$this->assertSame( 'rest_comment_invalid_id', $hidden->get_error_code() );
		$this->assertSame( array( 'status' => 404 ), $hidden->get_error_data() );

		$request->set_url_params( array( 'id' => $ids['rsvp'] + 1000 ) );
		$this->assertNull(
			$instance->hide_rsvp_from_comment_route(
				null,
				array( 'callback' => array( $comments, 'get_item' ) ),
				$request
			),
			'A comment ID that does not exist is left for core to answer.'
		);
	}

	/**
	 * The comment list does not return RSVPs to a visitor, whichever way the
	 * request names them.
	 *
	 * @since 0.37.2
	 * @covers \GatherPress\Core\Rsvp\Query::exclude_rsvp_from_comment_query
	 *
	 * @return void
	 */
	public function test_comment_list_does_not_return_rsvps(): void {
		$ids = $this->make_approved_member_rsvp();

		wp_set_current_user( 0 );

		$this->assertSame(
			array(),
			$this->rest( 'GET', '/wp/v2/comments', array( 'post' => $ids['event'] ) )->get_data(),
			'Listed by event.'
		);
		$this->assertSame(
			array(),
			$this->rest( 'GET', '/wp/v2/comments', array( 'include' => array( $ids['rsvp'] ) ) )->get_data(),
			'Listed by ID.'
		);
		$this->assertSame(
			401,
			$this->rest( 'GET', '/wp/v2/comments', array( 'type' => Rsvp::COMMENT_TYPE ) )->get_status(),
			'Core does not let a visitor list comments by type.'
		);

		// Roles that can write posts may list by type; the list is still empty.
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame(
			array(),
			$this->rest(
				'GET',
				'/wp/v2/comments',
				array(
					'type' => Rsvp::COMMENT_TYPE,
					'post' => $ids['event'],
				)
			)->get_data(),
			'Listed by type.'
		);
	}
}
