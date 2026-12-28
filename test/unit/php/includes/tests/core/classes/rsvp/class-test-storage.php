<?php
/**
 * Unit tests for GatherPress\Core\Rsvp\Storage.
 *
 * @package GatherPress\Core\Rsvp
 * @since 0.35.0
 */

namespace GatherPress\Tests\Core\Rsvp;

use GatherPress\Core\Event;
use GatherPress\Core\Rsvp\Comment_Access;
use GatherPress\Core\Rsvp\Lock;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Rsvp\Response\Data;
use GatherPress\Core\Rsvp\Response\Identity;
use GatherPress\Core\Rsvp\Response\Identity_Type;
use GatherPress\Core\Rsvp\Response\Intent;
use GatherPress\Core\Rsvp\Response\Provider\Base as Provider;
use GatherPress\Core\Rsvp\Response\Provider\Email;
use GatherPress\Core\Rsvp\Response\Provider\User;
use GatherPress\Core\Rsvp\Response\State;
use GatherPress\Core\Rsvp\Response\Status;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\External_Id;
use GatherPress\Core\Rsvp\Query;
use GatherPress\Core\Rsvp\Storage;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_Comment;
use WP_Error;

/**
 * Class Test_Storage.
 *
 * @coversDefaultClass \GatherPress\Core\Rsvp\Storage
 */
class Test_Storage extends Base {

	/**
	 * Create an event post and its Storage.
	 *
	 * @return array{0: int, 1: Storage} Event ID and storage.
	 */
	protected function make_storage(): array {
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		return array( $event_id, new Storage( $event_id ) );
	}

	/**
	 * Build a user-identity attending intent.
	 *
	 * @param int    $user_id   The user.
	 * @param Status $status    Status to request.
	 * @param int    $guests    Guest count.
	 * @param bool   $anonymous Anonymous flag.
	 *
	 * @return Intent
	 */
	protected function user_intent( int $user_id, Status $status, int $guests = 0, bool $anonymous = false ): Intent {
		return new Intent(
			new Data( new Identity( Identity_Type::WP_USER_ID, $user_id ), $status, $guests, $anonymous ),
			new User()
		);
	}

	/**
	 * Get the comments of every RSVP in a storage.
	 *
	 * @since TBD
	 *
	 * @param Storage $storage The storage to read.
	 *
	 * @return WP_Comment[] The RSVP comments.
	 */
	protected function get_rsvp_comments( Storage $storage ): array {
		return array_map(
			static fn ( State $state ): WP_Comment => $state->comment,
			$storage->all()
		);
	}

	/**
	 * Count the queries a hydrate_many() call runs with only the comments cached.
	 *
	 * That is how a comment query leaves them, apart from the meta it also loads.
	 *
	 * @since TBD
	 *
	 * @param WP_Comment[] $comments The comments to hydrate.
	 *
	 * @return int The number of queries.
	 */
	protected function count_hydrate_many_queries( array $comments ): int {
		global $wpdb;

		wp_cache_flush();
		_prime_comment_caches( array_map( 'intval', wp_list_pluck( $comments, 'comment_ID' ) ), false );

		$before = $wpdb->num_queries;

		Storage::hydrate_many( $comments );

		return $wpdb->num_queries - $before;
	}

	/**
	 * A fresh read finds what another request saved after this one cached the RSVP, or that there was none.
	 *
	 * @since TBD
	 *
	 * @covers ::get_fresh
	 * @covers ::forget_rsvps
	 *
	 * @return void
	 */
	public function test_get_fresh_reads_past_the_cache(): void {
		list( $event_id, $storage ) = $this->make_storage();

		$user_id  = $this->factory->user->create();
		$identity = new Identity( Identity_Type::WP_USER_ID, $user_id );
		$provider = new User();
		$lock     = new Lock( $event_id );

		$this->assertNull( $storage->get_fresh( $identity, $provider ) );
		$this->assertNull( $storage->get( $identity, $provider ) );

		$this->choose_anonymity_before_lock( $event_id, $user_id, false );
		$lock->run( '__return_true' );

		$this->assertNull( $storage->get( $identity, $provider ), 'Cached as having no RSVP.' );
		$this->assertFalse( $storage->get_fresh( $identity, $provider )->data->anonymous );

		$this->choose_anonymity_before_lock( $event_id, $user_id, true );
		$lock->run( '__return_true' );

		$this->assertFalse( $storage->get( $identity, $provider )->data->anonymous, 'Cached as listed by name.' );
		$this->assertTrue( $storage->get_fresh( $identity, $provider )->data->anonymous );
	}

	/**
	 * A fresh read has the status another request saved after this one cached it.
	 *
	 * @since TBD
	 *
	 * @covers ::get_fresh
	 * @covers ::forget_rsvps
	 *
	 * @return void
	 */
	public function test_get_fresh_reads_the_status_past_the_cache(): void {
		global $wpdb;

		list( , $storage ) = $this->make_storage();

		$user_id    = $this->factory->user->create();
		$identity   = new Identity( Identity_Type::WP_USER_ID, $user_id );
		$provider   = new User();
		$state      = $storage->save( $this->user_intent( $user_id, Status::ATTENDING ), null );
		$comment_id = (int) $state->comment->comment_ID;
		$other      = $storage->save(
			$this->user_intent( $this->factory->user->create(), Status::NOT_ATTENDING ),
			null
		);
		$attending  = wp_get_object_terms( $comment_id, Status::TAXONOMY );
		$declined   = wp_get_object_terms( (int) $other->comment->comment_ID, Status::TAXONOMY );

		update_object_term_cache( array( $comment_id ), 'comment' );

		// As another request writes it, without clearing what this one cached.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			$wpdb->term_relationships,
			array( 'term_taxonomy_id' => $declined[0]->term_taxonomy_id ),
			array(
				'object_id'        => $comment_id,
				'term_taxonomy_id' => $attending[0]->term_taxonomy_id,
			)
		);

		$this->assertSame( Status::ATTENDING, $storage->get( $identity, $provider )->data->status, 'Cached.' );
		$this->assertSame( Status::NOT_ATTENDING, $storage->get_fresh( $identity, $provider )->data->status );

		// The comment too, since a save writes it back.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $wpdb->comments, array( 'comment_author' => 'Renamed' ), array( 'comment_ID' => $comment_id ) );

		$this->assertNotSame( 'Renamed', $storage->get( $identity, $provider )->comment->comment_author, 'Cached.' );
		$this->assertSame( 'Renamed', $storage->get_fresh( $identity, $provider )->comment->comment_author );
	}

	/**
	 * Saving a new user RSVP inserts an approved comment, stamps the
	 * status term and meta, and returns a hydrated State.
	 *
	 * @covers ::__construct
	 * @covers ::save
	 * @covers ::hydrate
	 * @covers ::hydrate_data
	 * @covers ::get_status
	 * @covers ::add_identity_comment_data
	 *
	 * @return void
	 */
	public function test_save_inserts_user_rsvp(): void {
		list( $event_id, $storage ) = $this->make_storage();

		$user_id = $this->factory->user->create( array( 'display_name' => 'Storage Tester' ) );
		$state   = $storage->save( $this->user_intent( $user_id, Status::ATTENDING, 2, true ), null );

		$this->assertInstanceOf( State::class, $state );
		$this->assertSame( Status::ATTENDING, $state->data->status );
		$this->assertSame( 2, $state->data->guests );
		$this->assertTrue( $state->data->anonymous );
		$this->assertSame( $event_id, (int) $state->comment->comment_post_ID );
		$this->assertSame( Rsvp::COMMENT_TYPE, $state->comment->comment_type );

		// The responder asked to stay anonymous, so reading the comment back
		// masks the author for the public. Storage still recorded the real
		// name, which a viewer allowed to see it reads unchanged.
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame(
			'Storage Tester',
			get_comment( (int) $state->comment->comment_ID )->comment_author
		);
		wp_set_current_user( 0 );

		$terms = wp_get_object_terms( (int) $state->comment->comment_ID, Status::TAXONOMY );
		$this->assertSame( 'attending', $terms[0]->slug );

		$provider_terms = wp_get_object_terms( (int) $state->comment->comment_ID, Provider::TAXONOMY );
		$this->assertSame( 'user', $provider_terms[0]->slug, 'The issuing provider is stamped as a term.' );
	}

	/**
	 * Updating an existing RSVP reuses the comment, and clearing guests
	 * and anonymity removes their meta rows.
	 *
	 * @covers ::save
	 *
	 * @return void
	 */
	public function test_save_updates_existing_rsvp(): void {
		list( , $storage ) = $this->make_storage();

		$user_id = $this->factory->user->create();
		$first   = $storage->save( $this->user_intent( $user_id, Status::ATTENDING, 2, true ), null );

		$comment_id = (int) $first->comment->comment_ID;
		$updated    = $storage->save(
			$this->user_intent( $user_id, Status::NOT_ATTENDING ),
			$comment_id
		);

		$this->assertSame( $comment_id, (int) $updated->comment->comment_ID, 'The comment is reused.' );
		$this->assertSame( Status::NOT_ATTENDING, $updated->data->status );
		$this->assertSame( '', get_comment_meta( $comment_id, 'gatherpress_rsvp_guests', true ) );
		$this->assertSame( '', get_comment_meta( $comment_id, 'gatherpress_rsvp_anonymous', true ) );
	}

	/**
	 * A no_status intent against an existing comment deletes the record;
	 * without a comment it inserts one (no_status only means removal for
	 * saved responses).
	 *
	 * @covers ::save
	 *
	 * @return void
	 */
	public function test_save_no_status_deletes_existing(): void {
		list( , $storage ) = $this->make_storage();

		$user_id    = $this->factory->user->create();
		$state      = $storage->save( $this->user_intent( $user_id, Status::ATTENDING ), null );
		$comment_id = (int) $state->comment->comment_ID;

		$result = $storage->save( $this->user_intent( $user_id, Status::NO_STATUS ), $comment_id );

		$this->assertNotFalse( $result, 'Deletion reports success.' );
		$this->assertNotInstanceOf( State::class, $result );

		// wp_delete_comment() without force trashes the comment; the
		// contract that matters is that the response stops resolving.
		$this->assertNull(
			$storage->get( new Identity( Identity_Type::WP_USER_ID, $user_id ) ),
			'The response no longer resolves after removal.'
		);
	}

	/**
	 * Get retrieves a saved response by identity, optionally passing the
	 * provider through to hydration, and returns null when nothing matches.
	 *
	 * @covers ::get
	 * @covers ::get_identity_query_args
	 *
	 * @return void
	 */
	public function test_get_by_identity(): void {
		list( , $storage ) = $this->make_storage();

		$user_id  = $this->factory->user->create();
		$identity = new Identity( Identity_Type::WP_USER_ID, $user_id );

		$this->assertNull( $storage->get( $identity ), 'No response yet.' );

		$storage->save( $this->user_intent( $user_id, Status::ATTENDING, 1 ), null );

		$found = $storage->get( $identity );
		$this->assertInstanceOf( State::class, $found );
		$this->assertSame( 1, $found->data->guests );

		$with_provider = $storage->get( $identity, new User() );
		$this->assertInstanceOf( State::class, $with_provider );
	}

	/**
	 * Email-identity responses save and load through the email provider,
	 * exercising the author-email mapping in both directions.
	 *
	 * @covers ::save
	 * @covers ::get
	 * @covers ::get_identity_query_args
	 * @covers ::add_identity_comment_data
	 *
	 * @return void
	 */
	public function test_email_identity_round_trip(): void {
		list( , $storage ) = $this->make_storage();

		$identity = new Identity( Identity_Type::EMAIL, 'storage-guest@example.test' );
		$intent   = new Intent( new Data( $identity, Status::ATTENDING ), new Email() );

		$state = $storage->save( $intent, null );

		$this->assertSame( 'storage-guest@example.test', $state->comment->comment_author_email );

		$found = $storage->get( new Identity( Identity_Type::EMAIL, 'storage-guest@example.test' ) );
		$this->assertInstanceOf( State::class, $found );
		$this->assertSame( Status::ATTENDING, $found->data->status );
	}

	/**
	 * All() hydrates every RSVP comment on the event.
	 *
	 * @covers ::all
	 * @covers ::get_many
	 *
	 * @return void
	 */
	public function test_all_returns_every_state(): void {
		list( , $storage ) = $this->make_storage();

		$storage->save( $this->user_intent( $this->factory->user->create(), Status::ATTENDING ), null );
		$storage->save( $this->user_intent( $this->factory->user->create(), Status::WAITING_LIST ), null );

		$states = $storage->all();

		$this->assertCount( 2, $states );
		$this->assertContainsOnlyInstancesOf( State::class, $states );
	}

	/**
	 * Get_many passes comment query args through, so callers can narrow the result.
	 *
	 * @since TBD
	 * @covers ::get_many
	 *
	 * @return void
	 */
	public function test_get_many_applies_query_args(): void {
		list( , $storage ) = $this->make_storage();

		$user_id = $this->factory->user->create();

		$storage->save( $this->user_intent( $user_id, Status::ATTENDING ), null );
		$storage->save( $this->user_intent( $this->factory->user->create(), Status::ATTENDING ), null );
		$storage->save( $this->user_intent( $this->factory->user->create(), Status::WAITING_LIST ), null );

		$this->assertCount( 2, $storage->get_many( array( 'number' => 2 ) ), 'Args like number narrow the result.' );

		$by_user = $storage->get_many( array( 'user_id' => $user_id ) );

		$this->assertCount( 1, $by_user );
		$this->assertSame( $user_id, (int) $by_user[0]->comment->user_id );
	}

	/**
	 * The event and the approved status always apply, so caller args can't
	 * read RSVPs outside this storage's scope.
	 *
	 * @since TBD
	 * @covers ::get_many
	 *
	 * @return void
	 */
	public function test_get_many_scope_cannot_be_overridden(): void {
		list( $event_id, $storage ) = $this->make_storage();
		list( $other_id, $other )   = $this->make_storage();

		$other->save( $this->user_intent( $this->factory->user->create(), Status::ATTENDING ), null );

		$held_user = $this->factory->user->create();
		$pending   = $storage->save( $this->user_intent( $held_user, Status::ATTENDING ), null );
		wp_set_comment_status( (int) $pending->comment->comment_ID, 'hold' );

		$storage->save( $this->user_intent( $this->factory->user->create(), Status::ATTENDING ), null );

		$states = $storage->get_many(
			array(
				'post_id'            => $other_id,
				'status'             => 'all',
				'include_unapproved' => array( $held_user ),
			)
		);

		$this->assertCount( 1, $states, 'Only the approved RSVP of this event is returned.' );
		$this->assertSame( $event_id, (int) $states[0]->comment->comment_post_ID );
	}

	/**
	 * Get_many returns nothing for an occurrence the event doesn't have.
	 *
	 * @since TBD
	 * @covers ::get_many
	 * @covers ::has_occurrence
	 *
	 * @return void
	 */
	public function test_get_many_without_an_occurrence(): void {
		list( $event_id, $storage ) = $this->make_storage();

		$storage->save( $this->user_intent( $this->factory->user->create(), Status::ATTENDING ), null );

		$dateless = new Storage( $event_id, '20990112T190000' );

		$this->assertFalse( $dateless->has_occurrence() );
		$this->assertSame( array(), $dateless->get_many() );
	}

	/**
	 * Get_many returns states even when asked for a count or ids.
	 *
	 * @since TBD
	 * @covers ::get_many
	 *
	 * @return void
	 */
	public function test_get_many_ignores_count_and_fields(): void {
		list( , $storage ) = $this->make_storage();

		$storage->save( $this->user_intent( $this->factory->user->create(), Status::ATTENDING ), null );

		foreach ( array( array( 'count' => true ), array( 'fields' => 'ids' ) ) as $args ) {
			$states = $storage->get_many( $args );

			$this->assertCount( 1, $states );
			$this->assertContainsOnlyInstancesOf( State::class, $states );
		}
	}

	/**
	 * An occurrence's storage reads only its occurrence, whatever occurrence the args ask for.
	 *
	 * @since TBD
	 * @covers ::get_many
	 *
	 * @return void
	 */
	public function test_get_many_occurrence_cannot_be_overridden(): void {
		$event_id = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);

		( new Event( $event_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => '2099-01-05',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
					'times'     => array( '19:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);
		wp_update_post(
			array(
				'ID'          => $event_id,
				'post_status' => 'publish',
			)
		);

		$first  = new Storage( $event_id, '20990105T190000' );
		$second = new Storage( $event_id, '20990112T190000' );
		$user   = $this->factory->user->create();

		$first->save( $this->user_intent( $this->factory->user->create(), Status::ATTENDING ), null );
		$second->save( $this->user_intent( $user, Status::ATTENDING ), null );

		$states = $second->get_many( array( Occurrence_Link::QUERY_VAR => '20990105T190000' ) );

		$this->assertCount( 1, $states, 'Only the second occurrence is read.' );
		$this->assertSame( $user, (int) $states[0]->comment->user_id );
	}

	/**
	 * Hydration bails on non-RSVP comments and on comments whose identity
	 * cannot be resolved.
	 *
	 * @covers ::hydrate
	 * @covers ::get_identity_from_comment
	 *
	 * @return void
	 */
	public function test_hydrate_guards(): void {
		list( $event_id, $storage ) = $this->make_storage();

		$plain_comment_id = $this->factory->comment->create( array( 'comment_post_ID' => $event_id ) );

		$this->assertNull(
			Utility::invoke_hidden_method( $storage, 'hydrate', array( get_comment( $plain_comment_id ) ) ),
			'A non-RSVP comment never hydrates.'
		);

		// An RSVP-type comment with no user, no email, and no provider
		// term cannot resolve a provider.
		$orphan_id = $this->factory->comment->create(
			array(
				'comment_post_ID'      => $event_id,
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'user_id'              => 0,
				'comment_author_email' => '',
			)
		);

		$this->assertNull(
			Utility::invoke_hidden_method( $storage, 'hydrate', array( get_comment( $orphan_id ) ) ),
			'An RSVP comment without any resolvable provider never hydrates.'
		);

		// A comment resolving to the email provider but carrying a
		// malformed address fails identity construction.
		$bad_email_id = $this->factory->comment->create(
			array(
				'comment_post_ID'      => $event_id,
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'user_id'              => 0,
				'comment_author_email' => 'not-an-email@',
			)
		);
		wp_set_object_terms( $bad_email_id, Email::get_slug(), Email::TAXONOMY );

		$this->assertNull(
			Utility::invoke_hidden_method( $storage, 'hydrate', array( get_comment( $bad_email_id ) ) ),
			'A resolvable provider with an invalid identity value never hydrates.'
		);
	}

	/**
	 * Identity extraction covers the URL and external-ID arms directly.
	 *
	 * @covers ::get_identity_from_comment
	 *
	 * @return void
	 */
	public function test_get_identity_from_comment_other_types(): void {
		list( $event_id, $storage ) = $this->make_storage();

		$url_comment = get_comment(
			$this->factory->comment->create(
				array(
					'comment_post_ID'    => $event_id,
					'comment_author_url' => 'https://example.test/responder',
				)
			)
		);

		$url_identity = Utility::invoke_hidden_method(
			$storage,
			'get_identity_from_comment',
			array( $url_comment, Identity_Type::URL )
		);
		$this->assertSame( 'https://example.test/responder', $url_identity->value );

		// Comment meta always returns strings, and the identity takes an integer.
		$external_comment_id = $this->factory->comment->create( array( 'comment_post_ID' => $event_id ) );
		update_comment_meta( $external_comment_id, 'gatherpress_rsvp_external_id', 42 );

		$external_comment = get_comment( $external_comment_id );

		$this->assertSame(
			42,
			Storage::get_identity_from_comment( $external_comment, Identity_Type::EXTERNAL_ID )->value
		);

		update_comment_meta( $external_comment_id, 'gatherpress_rsvp_external_id', 'abc-123' );
		$this->assertNull(
			Storage::get_identity_from_comment( $external_comment, Identity_Type::EXTERNAL_ID ),
			'A malformed ID is refused.'
		);

		delete_comment_meta( $external_comment_id, 'gatherpress_rsvp_external_id' );
		$this->assertNull(
			Storage::get_identity_from_comment( $external_comment, Identity_Type::EXTERNAL_ID ),
			'So is a missing one.'
		);
	}

	/**
	 * An RSVP is looked up by its provider and external ID, not taken from someone else on the event.
	 *
	 * @since TBD
	 *
	 * @covers ::get
	 * @covers ::save
	 *
	 * @return void
	 */
	public function test_get_finds_an_rsvp_by_its_external_id(): void {
		list( , $storage ) = $this->make_storage();

		// The providers only tell the RSVPs apart here. The last two are different people with the same ID.
		$attendees = array(
			array( new Identity( Identity_Type::EXTERNAL_ID, 42 ), new Email() ),
			array( new Identity( Identity_Type::EXTERNAL_ID, 43 ), new Email() ),
			array( new Identity( Identity_Type::EXTERNAL_ID, 43 ), new User() ),
		);
		$ids       = array();

		foreach ( $attendees as list( $identity, $provider ) ) {
			$this->assertNull( $storage->get( $identity, $provider ), 'None before the RSVP, and that is cached.' );

			$state = $storage->save( new Intent( new Data( $identity, Status::ATTENDING ), $provider ), null );
			$ids[] = (int) $state->comment->comment_ID;
		}

		foreach ( $attendees as $index => list( $identity, $provider ) ) {
			$this->assertSame( $ids[ $index ], (int) $storage->get( $identity, $provider )?->comment->comment_ID );
		}

		// Changing an RSVP keeps it findable.
		list( $identity, $provider ) = $attendees[0];

		$storage->save( new Intent( new Data( $identity, Status::NOT_ATTENDING ), $provider ), $ids[0] );

		$state = $storage->get( $identity, $provider );

		$this->assertSame( $ids[0], (int) $state?->comment->comment_ID );
		$this->assertSame( Status::NOT_ATTENDING, $state->data->status );
		$this->assertNull( $storage->get( $identity ), 'An ID without its provider finds none.' );

		wp_trash_comment( $ids[0] );
		$this->assertNull( $storage->get( $identity, $provider ), 'Nor does an RSVP in the trash.' );

		wp_untrash_comment( $ids[0] );
		$this->assertSame( $ids[0], (int) $storage->get( $identity, $provider )?->comment->comment_ID, 'Restored.' );

		list( , $other_event ) = $this->make_storage();

		$this->assertNull( $other_event->get( $identity, $provider ), 'Nor does another event.' );
	}

	/**
	 * An RSVP whose external ID can't be stored fails, and a new one isn't kept.
	 *
	 * @since TBD
	 *
	 * @covers ::save
	 * @covers ::link_new
	 * @covers ::link_external_id
	 *
	 * @return void
	 */
	public function test_save_fails_without_its_external_id(): void {
		global $wpdb;

		list( $event_id, $storage ) = $this->make_storage();

		$email  = new Identity( Identity_Type::EMAIL, 'attendee@example.test' );
		$person = new Identity( Identity_Type::EXTERNAL_ID, 42 );
		$intent = new Intent( new Data( $person, Status::ATTENDING ), new Email() );
		$id     = (int) $storage->save( $intent, null )->comment->comment_ID;
		$link   = static fn( string $method, Identity $identity ): bool => Utility::invoke_hidden_method(
			$storage,
			$method,
			array( $id, $identity, new Email() )
		);

		$this->assertTrue( $link( 'link_new', $person ) );

		$schema = get_option( External_Id::SCHEMA_OPTION );
		delete_option( External_Id::SCHEMA_OPTION );

		$this->assertFalse( $storage->save( $intent, $id ), 'A change.' );
		$this->assertFalse( $storage->save( $intent, null ), 'A new RSVP.' );
		$this->assertFalse( $link( 'link_new', $person ) );
		$this->assertFalse( $link( 'link_external_id', $person ) );
		$this->assertTrue( $link( 'link_external_id', $email ), 'Other identities need nothing stored.' );

		// The same when the table is there but the write fails.
		$break      = static fn( string $query ): string => str_starts_with( $query, 'REPLACE' ) ? 'NOT SQL' : $query;
		$suppressed = $wpdb->suppress_errors( true );

		add_filter( 'query', $break );

		foreach ( array( $id, null ) as $comment_id ) {
			update_option( External_Id::SCHEMA_OPTION, $schema );
			$this->assertFalse( $storage->save( $intent, $comment_id ) );
		}

		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppressed );
		update_option( External_Id::SCHEMA_OPTION, $schema );

		$this->assertCount(
			1,
			Query::get_instance()->get_rsvps( array( 'post_id' => $event_id ) ),
			'No new RSVP is kept.'
		);
	}

	/**
	 * The identity-to-query and identity-to-comment-data mappers cover
	 * the URL and external-ID arms directly.
	 *
	 * @covers ::get_identity_query_args
	 * @covers ::add_identity_comment_data
	 *
	 * @return void
	 */
	public function test_identity_mappers_other_types(): void {
		list( , $storage ) = $this->make_storage();

		$url_identity      = new Identity( Identity_Type::URL, 'https://example.test/responder' );
		$external_identity = new Identity( Identity_Type::EXTERNAL_ID, 42 );

		$this->assertSame(
			array( 'author_url' => 'https://example.test/responder' ),
			Utility::invoke_hidden_method( $storage, 'get_identity_query_args', array( $url_identity, null ) )
		);
		$this->assertSame(
			array(
				'gatherpress_external_id' => array(
					'provider' => 'email',
					'id'       => 42,
				),
			),
			Utility::invoke_hidden_method(
				$storage,
				'get_identity_query_args',
				array( $external_identity, new Email() )
			)
		);
		$this->assertSame(
			array(
				'gatherpress_external_id' => array(
					'provider' => '',
					'id'       => 42,
				),
			),
			Utility::invoke_hidden_method( $storage, 'get_identity_query_args', array( $external_identity, null ) )
		);

		$this->assertSame(
			array( 'comment_author_url' => 'https://example.test/responder' ),
			Utility::invoke_hidden_method( $storage, 'add_identity_comment_data', array( array(), $url_identity ) )
		);
		$this->assertSame(
			array( 'comment_meta' => array( 'gatherpress_rsvp_external_id' => 42 ) ),
			Utility::invoke_hidden_method( $storage, 'add_identity_comment_data', array( array(), $external_identity ) )
		);
	}

	/**
	 * A comment with no status term hydrates as NO_STATUS.
	 *
	 * @covers ::get_status
	 *
	 * @return void
	 */
	public function test_get_status_defaults_to_no_status(): void {
		list( $event_id, $storage ) = $this->make_storage();

		$comment_id = $this->factory->comment->create( array( 'comment_post_ID' => $event_id ) );

		$this->assertSame(
			Status::NO_STATUS,
			Utility::invoke_hidden_method( $storage, 'get_status', array( $comment_id ) )
		);
	}

	/**
	 * A failing comment update surfaces as false instead of a State.
	 *
	 * @covers ::save
	 *
	 * @return void
	 */
	public function test_save_returns_false_when_update_fails(): void {
		list( , $storage ) = $this->make_storage();

		$user_id = $this->factory->user->create();
		$state   = $storage->save( $this->user_intent( $user_id, Status::ATTENDING ), null );

		$force_failure = static function () {
			return new WP_Error( 'simulated', 'Simulated update failure.' );
		};
		add_filter( 'wp_update_comment_data', $force_failure );

		$result = $storage->save(
			$this->user_intent( $user_id, Status::NOT_ATTENDING ),
			(int) $state->comment->comment_ID
		);

		remove_filter( 'wp_update_comment_data', $force_failure );

		$this->assertFalse( $result, 'An update failure reports false.' );
	}

	/**
	 * Passing a provider to get() does not prevent resolving an RSVP that
	 * carries no provider term — the identity pins the row, and the
	 * provider is only used for hydration. Guards term-less rows (the
	 * open/email form path, or content saved before stamping) against
	 * their next update becoming a duplicate insert.
	 *
	 * @covers ::get
	 *
	 * @return void
	 */
	public function test_get_resolves_rows_without_provider_term(): void {
		list( $event_id, $storage ) = $this->make_storage();

		$user_id = $this->factory->user->create();

		// A comment + status term, but no provider term.
		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID'  => $event_id,
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_approved' => 1,
				'user_id'          => $user_id,
			)
		);
		wp_set_object_terms( $comment_id, Status::ATTENDING->value, Status::TAXONOMY );

		$found = $storage->get( new Identity( Identity_Type::WP_USER_ID, $user_id ), new User() );

		$this->assertInstanceOf( State::class, $found, 'The term-less row resolves when a provider is passed.' );
		$this->assertSame( $comment_id, (int) $found->comment->comment_ID );
	}

	/**
	 * An email response has no name to save, and the provider answers with the
	 * address, so nothing is stored in the column read as a display name.
	 *
	 * @covers ::save
	 *
	 * @return void
	 */
	public function test_save_never_stores_an_address_as_the_author(): void {
		list( $event_id, $storage ) = $this->make_storage();

		$email  = 'no-name-given@example.test';
		$intent = new Intent(
			new Data( new Identity( Identity_Type::EMAIL, $email ), Status::ATTENDING ),
			new Email()
		);
		$state  = $storage->save( $intent, null );

		$this->assertInstanceOf( State::class, $state );
		$this->assertSame(
			'',
			$state->comment->comment_author,
			'The address is not stored as the display name.'
		);
		$this->assertSame(
			$email,
			$state->comment->comment_author_email,
			'It is still stored where an address belongs.'
		);
		$this->assertSame( $event_id, (int) $state->comment->comment_post_ID );
	}

	/**
	 * Someone who turns "anonymous" on and off again keeps the name their RSVP was saved with.
	 *
	 * @since TBD
	 *
	 * @covers ::save
	 *
	 * @return void
	 */
	public function test_save_keeps_the_name_of_an_anonymous_rsvp(): void {
		list( , $storage ) = $this->make_storage();

		$user_id = $this->factory->user->create( array( 'display_name' => 'Storage Tester' ) );

		// The responder saves it, and still reads their own name.
		wp_set_current_user( $user_id );

		$first = $storage->save( $this->user_intent( $user_id, Status::ATTENDING ), null );
		$id    = (int) $first->comment->comment_ID;

		$own = $storage->save( $this->user_intent( $user_id, Status::ATTENDING, 0, true ), $id );
		$this->assertSame( 'Storage Tester', $own->data->identity->display_name, 'It is their own name.' );
		$this->assertSame( 'Storage Tester', Comment_Access::get_stored_comment( $id )->comment_author );

		// WP-Cron saves it as nobody, who reads it without its name.
		wp_set_current_user( 0 );

		$hidden = $storage->save( $this->user_intent( $user_id, Status::ATTENDING, 0, true ), $id );
		$this->assertSame( 'Anonymous', $hidden->data->identity->display_name, 'The saved state hides the name.' );
		$this->assertSame( 'Storage Tester', Comment_Access::get_stored_comment( $id )->comment_author );

		$shown = $storage->save( $this->user_intent( $user_id, Status::ATTENDING ), $id );
		$this->assertSame( 'Storage Tester', $shown->data->identity->display_name );
		$this->assertSame( 'Storage Tester', Comment_Access::get_stored_comment( $id )->comment_author );
	}

	/**
	 * An anonymous RSVP made by email is still listed for a visitor, and a save keeps whose it is.
	 *
	 * @since TBD
	 *
	 * @covers ::get_many
	 * @covers ::get_identity_from_comment
	 * @covers ::save
	 *
	 * @return void
	 */
	public function test_anonymous_email_rsvp_keeps_its_identity_for_a_visitor(): void {
		list( , $storage ) = $this->make_storage();

		$id = $this->save_anonymous_email_rsvp( $storage, 'Ann Onymous' );

		$states = $storage->get_many();

		$this->assertCount( 1, $states, 'The RSVP is not dropped.' );
		$this->assertSame( 'ann@example.test', $states[0]->data->identity->value );
		$this->assertSame( 'Anonymous', $states[0]->data->identity->display_name, 'Its name stays hidden.' );

		// As when someone else's request saves it.
		$storage->save( new Intent( $states[0]->data, $states[0]->provider ), $id );

		$stored = Comment_Access::get_stored_comment( $id );
		$this->assertSame( 'Ann Onymous', $stored->comment_author );
		$this->assertSame( 'ann@example.test', $stored->comment_author_email );
	}

	/**
	 * An anonymous RSVP saved without a name doesn't get "Anonymous" stored as its name.
	 *
	 * @since TBD
	 *
	 * @covers ::get_identity_from_comment
	 * @covers ::save
	 *
	 * @return void
	 */
	public function test_anonymous_rsvp_without_a_name_stays_without_one(): void {
		list( , $storage ) = $this->make_storage();

		$id = $this->save_anonymous_email_rsvp( $storage, '' );

		$state = $storage->get_many()[0];

		$storage->save( new Intent( $state->data, $state->provider ), $id );

		$this->assertSame( '', Comment_Access::get_stored_comment( $id )->comment_author );
	}

	/**
	 * Saving the state a save returned doesn't store "Anonymous" as the name either.
	 *
	 * @since TBD
	 *
	 * @covers ::save
	 *
	 * @return void
	 */
	public function test_saving_a_returned_state_again_stores_no_name(): void {
		list( , $storage ) = $this->make_storage();

		$id    = $this->save_anonymous_email_rsvp( $storage, '' );
		$state = $storage->get_many()[0];
		$saved = $storage->save( new Intent( $state->data, $state->provider ), $id );

		$storage->save( new Intent( $saved->data, $saved->provider ), $id );

		$this->assertSame( '', Comment_Access::get_stored_comment( $id )->comment_author );
	}

	/**
	 * Moving an RSVP off the waiting list changes its status, and nothing else.
	 *
	 * @since TBD
	 *
	 * @covers ::promote
	 *
	 * @return void
	 */
	public function test_promote_changes_only_the_status(): void {
		list( , $storage ) = $this->make_storage();

		$id = $this->save_anonymous_email_rsvp( $storage, 'Ann Onymous' );

		wp_set_object_terms( $id, Status::WAITING_LIST->value, Status::TAXONOMY );
		update_comment_meta( $id, 'gatherpress_rsvp_guests', 2 );

		$waiting = $storage->get_many()[0];
		$before  = Comment_Access::get_stored_comment( $id )->to_array();
		$state   = $storage->promote( $waiting );

		$this->assertSame( Status::ATTENDING, $state->data->status );
		$this->assertSame( 2, $state->data->guests );
		$this->assertTrue( $state->data->anonymous );
		$this->assertSame( 'ann@example.test', $state->data->identity->value );
		$this->assertSame( $waiting->provider, $state->provider );

		clean_comment_cache( $id );

		$this->assertSame( $before, Comment_Access::get_stored_comment( $id )->to_array() );
		$this->assertNull( $storage->promote( $waiting ), 'One who already moved up stays where they are.' );
	}

	/**
	 * An RSVP whose status can't be saved isn't reported as promoted.
	 *
	 * @since TBD
	 *
	 * @covers ::promote
	 *
	 * @return void
	 */
	public function test_promote_reports_a_failed_save(): void {
		list( , $storage ) = $this->make_storage();

		$id = $this->save_anonymous_email_rsvp( $storage, 'Ann Onymous' );

		wp_set_object_terms( $id, Status::WAITING_LIST->value, Status::TAXONOMY );

		$waiting = $storage->get_many()[0];

		// So the status has to be created, and can't be.
		wp_delete_term( get_term_by( 'slug', Status::ATTENDING->value, Status::TAXONOMY )->term_id, Status::TAXONOMY );
		add_filter( 'pre_insert_term', static fn(): WP_Error => new WP_Error( 'failed' ) );

		$this->assertNull( $storage->promote( $waiting ) );
	}

	/**
	 * An RSVP whose new status the database refuses goes back to the waiting list.
	 *
	 * @since TBD
	 *
	 * @covers ::promote
	 * @covers ::undo_promotion
	 *
	 * @return void
	 */
	public function test_promote_puts_back_a_refused_status(): void {
		list( , $storage ) = $this->make_storage();

		$id      = $this->save_anonymous_email_rsvp( $storage, 'Ann Onymous' );
		$refused = false;

		wp_set_object_terms( $id, Status::WAITING_LIST->value, Status::TAXONOMY );

		$waiting = $storage->get_many()[0];

		// Only the first, as when the database is busy for a moment. WordPress doesn't report it.
		add_filter(
			'query',
			static function ( string $query ) use ( &$refused ): string {
				global $wpdb;

				if ( $refused || ! str_starts_with( $query, "INSERT INTO `{$wpdb->term_relationships}`" ) ) {
					return $query;
				}

				$refused = true;

				return '';
			}
		);

		$this->assertNull( $storage->promote( $waiting ) );
		$this->assertTrue( $refused );
		$this->assertSame( Status::WAITING_LIST, Storage::get_status( $id ) );
	}

	/**
	 * Someone who moves up as their address is removed still counts, so their spot isn't given twice.
	 *
	 * @since TBD
	 *
	 * @covers ::promote
	 *
	 * @return void
	 */
	public function test_promote_counts_someone_whose_address_was_just_removed(): void {
		list( , $storage ) = $this->make_storage();

		$id = $this->save_anonymous_email_rsvp( $storage, 'Ann Onymous' );

		wp_set_object_terms( $id, Status::WAITING_LIST->value, Status::TAXONOMY );

		$waiting = $storage->get_many()[0];

		add_action(
			'set_object_terms',
			static function () use ( $id ): void {
				global $wpdb;

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->update( $wpdb->comments, array( 'comment_author_email' => '' ), array( 'comment_ID' => $id ) );
			}
		);

		$state = $storage->promote( $waiting );

		$this->assertSame( Status::ATTENDING, $state?->data->status );
		$this->assertSame( $id, (int) $state->comment->comment_ID );
	}

	/**
	 * A save leaves the identity it was given alone, so the caller can use it again.
	 *
	 * @since TBD
	 *
	 * @covers ::save
	 *
	 * @return void
	 */
	public function test_save_leaves_the_callers_identity_alone(): void {
		list( , $storage ) = $this->make_storage();

		wp_set_current_user( 0 );

		$identity               = new Identity( Identity_Type::EMAIL, 'ann@example.test' );
		$identity->display_name = 'Ann Onymous';

		$intent = new Intent( new Data( $identity, Status::ATTENDING, 0, true ), new Email() );
		$state  = $storage->save( $intent, null );

		$this->assertSame( 'Anonymous', $state->data->identity->display_name, 'The saved state hides the name.' );
		$this->assertSame( 'Ann Onymous', $identity->display_name );
	}

	/**
	 * An old RSVP with the address as its name doesn't hand the address back as a name.
	 *
	 * @since TBD
	 *
	 * @covers ::save
	 *
	 * @return void
	 */
	public function test_save_hides_an_address_stored_as_the_name(): void {
		list( , $storage ) = $this->make_storage();

		wp_set_current_user( 0 );

		$identity               = new Identity( Identity_Type::EMAIL, 'ann@example.test' );
		$identity->display_name = 'ann@example.test';

		$state = $storage->save( new Intent( new Data( $identity, Status::ATTENDING ), new Email() ), null );

		$this->assertSame( 'Attendee', $state->data->identity->display_name );
	}

	/**
	 * An anonymous RSVP identified by a URL is still found by the stored one.
	 *
	 * @since TBD
	 *
	 * @covers ::get_identity_from_comment
	 *
	 * @return void
	 */
	public function test_anonymous_url_rsvp_keeps_its_identity_for_a_visitor(): void {
		list( , $storage ) = $this->make_storage();

		$id = $this->save_anonymous_email_rsvp( $storage, 'Ann Onymous' );
		wp_update_comment(
			array(
				'comment_ID'         => $id,
				'comment_author_url' => 'https://example.test/ann',
			)
		);

		$comment = get_comment( $id );
		$this->assertSame( '', $comment->comment_author_url, 'The comment hides the URL.' );

		$identity = Utility::invoke_hidden_method(
			$storage,
			'get_identity_from_comment',
			array( $comment, Identity_Type::URL )
		);

		$this->assertSame( 'https://example.test/ann', $identity->value );
	}

	/**
	 * An anonymous RSVP from before providers were stored still resolves by its address.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Response\Provider_Registry::for_comment
	 *
	 * @return void
	 */
	public function test_anonymous_email_rsvp_without_a_provider_term_resolves(): void {
		list( , $storage ) = $this->make_storage();

		$id = $this->save_anonymous_email_rsvp( $storage, 'Ann Onymous' );
		wp_delete_object_term_relationships( $id, Provider::TAXONOMY );

		$states = $storage->get_many();

		$this->assertCount( 1, $states );
		$this->assertInstanceOf( Email::class, $states[0]->provider );
	}

	/**
	 * Saves an anonymous RSVP to the waiting list by email, then leaves no one logged in.
	 *
	 * @since TBD
	 *
	 * @param Storage $storage The storage to save to.
	 * @param string  $name    The name to store, or empty for none.
	 *
	 * @return int The RSVP comment ID.
	 */
	private function save_anonymous_email_rsvp( Storage $storage, string $name ): int {
		$identity = new Identity( Identity_Type::EMAIL, 'ann@example.test' );

		if ( '' !== $name ) {
			$identity->display_name = $name;
		}

		wp_set_current_user( 0 );

		$data  = new Data( $identity, Status::WAITING_LIST, 0, true );
		$state = $storage->save( new Intent( $data, new Email() ), null );

		return (int) $state->comment->comment_ID;
	}

	/**
	 * A comment that was deleted between the lookup that produced its ID and
	 * the save reports false instead of updating a row that is no longer there.
	 *
	 * @since 0.36.0
	 * @covers ::save
	 *
	 * @return void
	 */
	public function test_save_returns_false_when_the_row_to_update_is_gone(): void {
		list( , $storage ) = $this->make_storage();

		$user_id = $this->factory->user->create();
		$result  = $storage->save( $this->user_intent( $user_id, Status::ATTENDING ), 999999 );

		$this->assertFalse( $result, 'Updating a comment that no longer exists reports false.' );
		$this->assertNull(
			$storage->get( new Identity( Identity_Type::WP_USER_ID, $user_id ) ),
			'The failed update does not fall through to an insert.'
		);
	}

	/**
	 * A comment that stops resolving after the write lands — deleted here from
	 * the term hook that fires between the update and the read-back — reports a
	 * failed save rather than a successful one.
	 *
	 * @since 0.36.0
	 * @covers ::save
	 *
	 * @return void
	 */
	public function test_save_returns_false_when_the_saved_comment_stops_resolving(): void {
		list( , $storage ) = $this->make_storage();

		$user_id    = $this->factory->user->create();
		$state      = $storage->save( $this->user_intent( $user_id, Status::ATTENDING ), null );
		$comment_id = (int) $state->comment->comment_ID;
		$vanish     = static function () use ( $comment_id ) {
			wp_delete_comment( $comment_id, true );
		};

		add_action( 'set_object_terms', $vanish );

		$result = $storage->save( $this->user_intent( $user_id, Status::NOT_ATTENDING ), $comment_id );

		remove_action( 'set_object_terms', $vanish );

		$this->assertFalse( $result, 'A comment that no longer resolves reports a failed save.' );
		$this->assertNull(
			get_comment( $comment_id ),
			'The comment really is gone by the time the save reads it back.'
		);
	}

	/**
	 * Hydrate_many returns a state per RSVP, keyed by comment ID, with the
	 * status, guests, anonymity and provider of each.
	 *
	 * @since TBD
	 * @covers ::hydrate_many
	 * @covers ::get_identity_from_comment
	 *
	 * @return void
	 */
	public function test_hydrate_many_returns_states_keyed_by_comment_id(): void {
		list( , $storage ) = $this->make_storage();

		$user_state = $storage->save(
			$this->user_intent( $this->factory->user->create(), Status::ATTENDING, 2, true ),
			null
		);

		$email_state = $storage->save(
			new Intent(
				new Data( new Identity( Identity_Type::EMAIL, 'many@example.test' ), Status::WAITING_LIST ),
				new Email()
			),
			null
		);

		$user_comment_id  = (int) $user_state->comment->comment_ID;
		$email_comment_id = (int) $email_state->comment->comment_ID;

		$states = Storage::hydrate_many( $this->get_rsvp_comments( $storage ) );

		$this->assertCount( 2, $states );
		$this->assertArrayHasKey( $user_comment_id, $states );
		$this->assertArrayHasKey( $email_comment_id, $states );

		$this->assertSame( Status::ATTENDING, $states[ $user_comment_id ]->data->status );
		$this->assertSame( 2, $states[ $user_comment_id ]->data->guests );
		$this->assertTrue( $states[ $user_comment_id ]->data->anonymous );
		$this->assertInstanceOf( User::class, $states[ $user_comment_id ]->provider );

		$this->assertSame( Status::WAITING_LIST, $states[ $email_comment_id ]->data->status );
		$this->assertSame( 0, $states[ $email_comment_id ]->data->guests );
		$this->assertFalse( $states[ $email_comment_id ]->data->anonymous );
		$this->assertInstanceOf( Email::class, $states[ $email_comment_id ]->provider );
	}

	/**
	 * Hydrate_many builds the same data as hydrating one comment at a time.
	 *
	 * @since TBD
	 * @covers ::hydrate_many
	 * @covers ::hydrate
	 *
	 * @return void
	 */
	public function test_hydrate_many_matches_single_hydration(): void {
		list( , $storage ) = $this->make_storage();

		$storage->save( $this->user_intent( $this->factory->user->create(), Status::ATTENDING, 3 ), null );
		$storage->save( $this->user_intent( $this->factory->user->create(), Status::NOT_ATTENDING, 0, true ), null );

		$comments = $this->get_rsvp_comments( $storage );
		$states   = Storage::hydrate_many( $comments );

		foreach ( $comments as $comment ) {
			$single = Utility::invoke_hidden_method( $storage, 'hydrate', array( $comment ) );

			$this->assertEquals( $single->data, $states[ (int) $comment->comment_ID ]->data );
		}
	}

	/**
	 * Hydrate_many returns nothing for no comments.
	 *
	 * @since TBD
	 * @covers ::hydrate_many
	 *
	 * @return void
	 */
	public function test_hydrate_many_with_no_comments(): void {
		$this->assertSame( array(), Storage::hydrate_many( array() ) );
	}

	/**
	 * Hydrate_many skips what isn't a resolvable RSVP and keeps the rest.
	 *
	 * @since TBD
	 * @covers ::hydrate_many
	 *
	 * @return void
	 */
	public function test_hydrate_many_skips_unresolvable_comments(): void {
		list( $event_id, $storage ) = $this->make_storage();

		$valid = $storage->save( $this->user_intent( $this->factory->user->create(), Status::ATTENDING ), null );

		$plain_id = $this->factory->comment->create( array( 'comment_post_ID' => $event_id ) );

		// An RSVP comment without a provider term, user or email.
		$orphan_id = $this->factory->comment->create(
			array(
				'comment_post_ID'      => $event_id,
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'user_id'              => 0,
				'comment_author_email' => '',
			)
		);

		// A resolvable provider with a malformed address.
		$bad_email_id = $this->factory->comment->create(
			array(
				'comment_post_ID'      => $event_id,
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'user_id'              => 0,
				'comment_author_email' => 'not-an-email@',
			)
		);
		wp_set_object_terms( $bad_email_id, Email::get_slug(), Email::TAXONOMY );

		$states = Storage::hydrate_many(
			array(
				$valid->comment,
				get_comment( $plain_id ),
				get_comment( $orphan_id ),
				get_comment( $bad_email_id ),
				'not a comment',
			)
		);

		$this->assertSame( array( (int) $valid->comment->comment_ID ), array_keys( $states ) );
	}

	/**
	 * An RSVP saved before provider terms existed still hydrates, through the
	 * user fallback.
	 *
	 * @since TBD
	 * @covers ::hydrate_many
	 *
	 * @return void
	 */
	public function test_hydrate_many_resolves_rows_without_provider_term(): void {
		list( $event_id ) = $this->make_storage();

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID'  => $event_id,
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_approved' => 1,
				'user_id'          => $this->factory->user->create(),
			)
		);
		wp_set_object_terms( $comment_id, Status::ATTENDING->value, Status::TAXONOMY );

		$states = Storage::hydrate_many( array( get_comment( $comment_id ) ) );

		$this->assertArrayHasKey( $comment_id, $states );
		$this->assertInstanceOf( User::class, $states[ $comment_id ]->provider );
		$this->assertSame( Status::ATTENDING, $states[ $comment_id ]->data->status );
	}

	/**
	 * An anonymous email RSVP without a provider term hydrates for a viewer who can't see its address.
	 *
	 * @since TBD
	 * @covers ::hydrate_many
	 *
	 * @return void
	 */
	public function test_hydrate_many_resolves_anonymous_email_without_provider_term(): void {
		list( , $storage ) = $this->make_storage();

		$id = $this->save_anonymous_email_rsvp( $storage, 'Ann Onymous' );
		wp_delete_object_term_relationships( $id, Provider::TAXONOMY );

		$comment = get_comment( $id );
		$this->assertSame( '', $comment->comment_author_email, 'The comment hides the address.' );

		$states = Storage::hydrate_many( array( $comment ) );

		$this->assertArrayHasKey( $id, $states );
		$this->assertInstanceOf( Email::class, $states[ $id ]->provider );
		$this->assertSame( 'ann@example.test', $states[ $id ]->data->identity->value );
	}

	/**
	 * The number of queries doesn't grow with the number of comments.
	 *
	 * Every RSVP has its own account, so this covers the accounts too.
	 *
	 * @since TBD
	 * @covers ::hydrate_many
	 *
	 * @return void
	 */
	public function test_hydrate_many_query_count_does_not_grow_with_comments(): void {
		list( , $storage ) = $this->make_storage();

		for ( $i = 0; $i < 8; $i++ ) {
			$storage->save(
				$this->user_intent( $this->factory->user->create(), Status::ATTENDING, $i, 0 === $i % 2 ),
				null
			);
		}

		$comments = $this->get_rsvp_comments( $storage );

		$few  = $this->count_hydrate_many_queries( array_slice( $comments, 0, 2 ) );
		$many = $this->count_hydrate_many_queries( array_slice( $comments, 0, 5 ) );

		$this->assertSame( $few, $many, 'More comments cost no more queries.' );

		// The caches are warm now, for the same RSVPs.
		global $wpdb;

		$before = $wpdb->num_queries;

		Storage::hydrate_many( array_slice( $comments, 0, 5 ) );

		$this->assertSame( $before, $wpdb->num_queries, 'With warm caches there are no queries.' );
	}

	/**
	 * The status reads the same with and without cached terms, and a failed lookup is no status.
	 *
	 * @since TBD
	 * @covers ::get_status
	 *
	 * @return void
	 */
	public function test_get_status_from_cache_query_and_error(): void {
		list( , $storage ) = $this->make_storage();

		$state = $storage->save( $this->user_intent( $this->factory->user->create(), Status::WAITING_LIST ), null );
		$id    = (int) $state->comment->comment_ID;

		clean_object_term_cache( $id, 'comment' );
		$this->assertSame( Status::WAITING_LIST, Storage::get_status( $id ), 'Read from the database.' );

		update_object_term_cache( array( $id ), 'comment' );
		$this->assertSame( Status::WAITING_LIST, Storage::get_status( $id ), 'Read from the cache.' );

		clean_object_term_cache( $id, 'comment' );

		$fail   = static fn () => new WP_Error( 'simulated', 'Simulated term failure.' );
		add_filter( 'get_object_terms', $fail );
		$status = Storage::get_status( $id );
		remove_filter( 'get_object_terms', $fail );

		$this->assertSame( Status::NO_STATUS, $status, 'A failed lookup is no status.' );
	}

	/**
	 * A removal for someone without an RSVP has nothing to remove, and stores nothing.
	 *
	 * @since 0.37.4
	 *
	 * @covers ::save
	 * @covers ::remove
	 *
	 * @return void
	 */
	public function test_save_removal_without_an_rsvp(): void {
		list( , $storage ) = $this->make_storage();
		$user_id           = $this->factory->user->create();

		$this->assertTrue( $storage->save( $this->user_intent( $user_id, Status::NO_STATUS ), null ) );
		$this->assertTrue( $storage->save( $this->user_intent( $user_id, Status::NO_STATUS ), null, true ) );
		$this->assertSame( array(), $storage->all(), 'Failed to assert nothing is stored.' );
	}
}
