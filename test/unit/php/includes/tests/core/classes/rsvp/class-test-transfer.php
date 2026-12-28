<?php
/**
 * Class handles unit tests for GatherPress\Core\Rsvp\Transfer.
 *
 * @package GatherPress\Core\Rsvp
 * @since TBD
 */

namespace GatherPress\Tests\Core\Rsvp;

use GatherPress\Core\Event;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Comment_Access;
use GatherPress\Core\Rsvp\External_Id;
use GatherPress\Core\Rsvp\Flag\Base as Flag;
use GatherPress\Core\Rsvp\Flag\Check_In;
use GatherPress\Core\Rsvp\Flag\No_Show;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Rsvp\Response\Identity;
use GatherPress\Core\Rsvp\Response\Identity_Type;
use GatherPress\Core\Rsvp\Response\Provider\Base as Provider;
use GatherPress\Core\Rsvp\Response\Provider_Registry;
use GatherPress\Core\Rsvp\Response\Status;
use GatherPress\Core\Rsvp\Schedule_Change;
use GatherPress\Core\Rsvp\Storage;
use GatherPress\Core\Rsvp\Transfer;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Transfer.
 *
 * @since TBD
 *
 * @coversDefaultClass \GatherPress\Core\Rsvp\Transfer
 */
class Test_Transfer extends Base {

	/**
	 * Create the tables RSVPs are linked in.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Occurrence_Link::get_instance()->maybe_install();
		External_Id::get_instance()->maybe_install();
	}

	/**
	 * Create an event.
	 *
	 * @return int The post ID.
	 */
	private function create_event(): int {
		return $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
	}

	/**
	 * Create an RSVP as the importer adds it: without its terms or its account.
	 *
	 * @param int                  $post_id The event.
	 * @param array<string, mixed> $args    Comment fields.
	 *
	 * @return int The comment ID.
	 */
	private function create_rsvp( int $post_id, array $args = array() ): int {
		return (int) $this->factory()->comment->create(
			$args + array(
				'comment_post_ID'      => $post_id,
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'comment_author'       => 'Ann',
				'comment_author_email' => '',
			)
		);
	}

	/**
	 * The terms of an RSVP.
	 *
	 * @param int    $comment_id The comment ID.
	 * @param string $taxonomy   The taxonomy.
	 *
	 * @return string[] The slugs.
	 */
	private function terms( int $comment_id, string $taxonomy ): array {
		return wp_get_object_terms( $comment_id, $taxonomy, array( 'fields' => 'slugs' ) );
	}

	/**
	 * What WordPress leaves out of an event's comments is saved, or given as rows.
	 *
	 * @since TBD
	 *
	 * @covers ::stage
	 * @covers ::rows
	 * @covers ::selects
	 *
	 * @return void
	 */
	public function test_stage(): void {
		global $wpdb;

		$event = $this->create_event();
		$other = $this->create_event();
		$user  = $this->factory()->user->create( array( 'user_email' => 'ann@example.test' ) );
		$rsvp  = $this->create_rsvp( $event, array( 'user_id' => $user ) );
		$spam  = $this->create_rsvp( $event, array( 'comment_approved' => 'spam' ) );
		$plain = $this->create_rsvp(
			$event,
			array(
				'comment_type' => 'comment',
				'user_id'      => $user,
			)
		);
		$later = $this->create_rsvp( $other );
		$rows  = static function ( string $prefix ) use ( $wpdb ): array {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$found = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE meta_key LIKE %s ORDER BY comment_id, meta_id',
					$wpdb->commentmeta,
					$wpdb->esc_like( $prefix ) . '%'
				)
			);

			return array_map(
				static fn( object $row ): array => array(
					(int) $row->comment_id,
					substr( $row->meta_key, strlen( $prefix ) ),
					$row->meta_value,
				),
				$found
			);
		};

		foreach ( array( $rsvp, $spam, $later ) as $comment_id ) {
			wp_set_object_terms( $comment_id, 'attending', Status::TAXONOMY );
		}

		wp_set_object_terms( $rsvp, 'user', Provider::TAXONOMY );
		wp_set_object_terms( $rsvp, Check_In::SLUG, Flag::TAXONOMY );
		Occurrence_Link::get_instance()->link( $rsvp, $event, '20270111T190000' );
		Occurrence_Link::get_instance()->link( $plain, $event, '20270118T190000' );

		Transfer::stage( 'one:', $event );

		$one = $rows( 'one:' );

		// The order among an RSVP's terms doesn't matter, but they come after the account.
		$this->assertSame( array( $rsvp, Transfer::OCCURRENCE_META_KEY, '20270111T190000' ), $one[0] );
		$this->assertSame( array( $rsvp, Transfer::ACCOUNT_META_KEY, 'ann@example.test' ), $one[1] );
		$this->assertEqualsCanonicalizing(
			array(
				array( $rsvp, Status::TAXONOMY, 'attending' ),
				array( $rsvp, Provider::TAXONOMY, 'user' ),
				array( $rsvp, Flag::TAXONOMY, Check_In::SLUG ),
			),
			array_slice( $one, 2, 3 )
		);
		$this->assertSame(
			array( array( $plain, Transfer::OCCURRENCE_META_KEY, '20270118T190000' ) ),
			array_slice( $one, 5 )
		);

		$given = Transfer::rows( $event );

		$this->assertSame( array( $rsvp, $plain ), array_keys( $given ) );
		$this->assertSame(
			array_slice( $one, 0, 5 ),
			array_map(
				static fn( object $row ): array => array( $rsvp, $row->meta_key, $row->meta_value ),
				$given[ $rsvp ]
			)
		);
		$this->assertSame(
			array( $later ),
			array_keys( Transfer::rows( $other ) ),
			'Each event has its own.'
		);

		delete_option( Occurrence_Link::SCHEMA_OPTION );
		Transfer::stage( 'no-table:', $event );
		$this->assertCount( 4, $rows( 'no-table:' ), 'The rest is still exported without the links\' table.' );
	}

	/**
	 * A write the database refuses, such as for a deadlock with another export, is tried again.
	 *
	 * @since TBD
	 *
	 * @covers ::stage
	 *
	 * @return void
	 */
	public function test_stage_again(): void {
		global $wpdb;

		$event  = $this->create_event();
		$rsvp   = $this->create_rsvp( $event );
		$tries  = 0;
		$refuse = 1;
		$filter = static function ( string $query ) use ( &$tries, &$refuse ): string {
			if ( str_starts_with( $query, 'INSERT INTO' ) && str_contains( $query, Transfer::OCCURRENCE_META_KEY ) ) {
				return ++$tries <= $refuse ? 'INSERT INTO gatherpress_no_such_table VALUES (1)' : $query;
			}

			return $query;
		};

		Occurrence_Link::get_instance()->link( $rsvp, $event, '20270111T190000' );
		add_filter( 'query', $filter );

		$suppressed = $wpdb->suppress_errors();

		Transfer::stage( 'again:', $event );
		wp_cache_delete( $rsvp, 'comment_meta' );
		$this->assertSame( 2, $tries );
		$this->assertSame(
			'20270111T190000',
			get_comment_meta( $rsvp, 'again:' . Transfer::OCCURRENCE_META_KEY, true )
		);

		$tries  = 0;
		$refuse = PHP_INT_MAX;

		Transfer::stage( 'never:', $event );
		$this->assertSame( Transfer::ATTEMPTS, $tries );

		$wpdb->suppress_errors( $suppressed );
		remove_filter( 'query', $filter );
	}

	/**
	 * Only the keys an export writes are restored from.
	 *
	 * @since TBD
	 *
	 * @covers ::is_key
	 *
	 * @return void
	 */
	public function test_is_key(): void {
		$this->assertTrue( Transfer::is_key( Transfer::OCCURRENCE_META_KEY ) );
		$this->assertTrue( Transfer::is_key( Transfer::ACCOUNT_META_KEY ) );
		$this->assertTrue( Transfer::is_key( Status::TAXONOMY ) );
		$this->assertFalse( Transfer::is_key( 'gatherpress_rsvp_guests' ) );
	}

	/**
	 * An imported RSVP is its attendee's again when they have an account here.
	 *
	 * @since TBD
	 *
	 * @covers ::restore
	 * @covers ::restore_account
	 * @covers ::restore_term
	 *
	 * @return void
	 */
	public function test_restore_with_account(): void {
		$event = $this->create_event();
		$user  = $this->factory()->user->create( array( 'user_email' => 'ann@example.test' ) );
		$rsvp  = $this->create_rsvp( $event );

		// An anonymous RSVP keeps the name it was saved with.
		add_comment_meta( $rsvp, Rsvp::ANONYMOUS_META_KEY, 1 );

		$this->assertTrue( Transfer::restore( $rsvp, Transfer::ACCOUNT_META_KEY, 'ann@example.test' ) );
		$this->assertTrue( Transfer::restore( $rsvp, Status::TAXONOMY, 'waiting_list' ) );
		$this->assertTrue( Transfer::restore( $rsvp, Provider::TAXONOMY, 'user' ) );
		$this->assertTrue( Transfer::restore( $rsvp, Flag::TAXONOMY, Check_In::SLUG ) );
		$this->assertTrue( Transfer::restore( $rsvp, Flag::TAXONOMY, No_Show::SLUG ) );

		$stored = Comment_Access::get_stored_comment( $rsvp );
		$states = ( new Storage( $event ) )->all();

		$this->assertSame( $user, (int) $stored->user_id );
		$this->assertSame( 'Ann', $stored->comment_author );
		$this->assertSame( '', $stored->comment_author_email );
		$this->assertCount( 1, $states );
		$this->assertSame( Status::WAITING_LIST, $states[0]->data->status );
		$this->assertSame( array( 'user' ), $this->terms( $rsvp, Provider::TAXONOMY ) );
		$this->assertEqualsCanonicalizing(
			array( Check_In::SLUG, No_Show::SLUG ),
			$this->terms( $rsvp, Flag::TAXONOMY )
		);
		$this->assertSame( '', get_comment_meta( $rsvp, 'gatherpress_event_updates_opt_in', true ) );
	}

	/**
	 * An RSVP is its attendee's, not the person's who gets their posts, which is all the importer knows.
	 *
	 * @since TBD
	 *
	 * @covers ::restore_account
	 *
	 * @return void
	 */
	public function test_restore_account_over_author_mapping(): void {
		$event    = $this->create_event();
		$importer = $this->factory()->user->create( array( 'user_email' => 'admin@example.test' ) );
		$user     = $this->factory()->user->create( array( 'user_email' => 'ann@example.test' ) );
		$ann      = $this->create_rsvp( $event, array( 'user_id' => $importer ) );
		$unknown  = $this->create_rsvp( $event, array( 'user_id' => $importer ) );

		Transfer::restore( $ann, Transfer::ACCOUNT_META_KEY, 'ann@example.test' );
		Transfer::restore( $unknown, Transfer::ACCOUNT_META_KEY, 'bob@example.test' );

		$this->assertSame( $user, (int) Comment_Access::get_stored_comment( $ann )->user_id );
		$this->assertSame( 0, (int) Comment_Access::get_stored_comment( $unknown )->user_id );
		$this->assertSame( 'bob@example.test', Comment_Access::get_stored_comment( $unknown )->comment_author_email );
	}

	/**
	 * An attendee without an account here still attends, and isn't emailed about events.
	 *
	 * @since TBD
	 *
	 * @covers ::restore_account
	 * @covers ::restore_term
	 *
	 * @return void
	 */
	public function test_restore_without_account(): void {
		$event = $this->create_event();
		$rsvp  = $this->create_rsvp( $event );
		$asked = $this->create_rsvp( $event );

		add_comment_meta( $asked, 'gatherpress_event_updates_opt_in', 1 );

		foreach ( array( $rsvp, $asked ) as $comment_id ) {
			Transfer::restore( $comment_id, Transfer::ACCOUNT_META_KEY, "person-{$comment_id}@example.test" );
			Transfer::restore( $comment_id, Status::TAXONOMY, 'attending' );
			Transfer::restore( $comment_id, Provider::TAXONOMY, 'user' );
		}

		$this->assertSame(
			"person-{$rsvp}@example.test",
			Comment_Access::get_stored_comment( $rsvp )->comment_author_email
		);
		$this->assertSame( array( 'email' ), $this->terms( $rsvp, Provider::TAXONOMY ) );
		$this->assertCount( 2, ( new Storage( $event ) )->all() );
		$this->assertSame( '0', get_comment_meta( $rsvp, 'gatherpress_event_updates_opt_in', true ) );
		$this->assertSame( '1', get_comment_meta( $asked, 'gatherpress_event_updates_opt_in', true ) );
	}

	/**
	 * An RSVP someone already has here stays the only one for its occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::restore_account
	 * @covers ::trash_duplicate
	 * @covers ::has_other_rsvp
	 *
	 * @return void
	 */
	public function test_restore_account_with_rsvp(): void {
		$link  = Occurrence_Link::get_instance();
		$event = $this->create_event();
		$user  = $this->factory()->user->create( array( 'user_email' => 'ann@example.test' ) );
		$own   = $this->create_rsvp( $event, array( 'user_id' => $user ) );
		$same  = $this->create_rsvp( $event );
		$later = $this->create_rsvp( $event );

		$link->link( $own, $event, '20270111T190000' );
		$link->link( $same, $event, '20270111T190000' );
		$link->link( $later, $event, '20270118T190000' );

		$this->expectOutputRegex( '/the attendee already has one on this site/' );

		foreach ( array( $same, $later ) as $comment_id ) {
			$this->assertTrue( Transfer::restore( $comment_id, Transfer::ACCOUNT_META_KEY, 'ann@example.test' ) );
		}

		$this->assertSame( 'trash', wp_get_comment_status( $same ) );
		$this->assertSame( 'approved', wp_get_comment_status( $own ) );
		$this->assertSame(
			$user,
			(int) Comment_Access::get_stored_comment( $same )->user_id,
			'One restored from the trash should still be theirs.'
		);
		$this->assertSame( $user, (int) Comment_Access::get_stored_comment( $later )->user_id );

		$once   = $this->create_event();
		$first  = $this->create_rsvp( $once );
		$second = $this->create_rsvp( $once );

		Transfer::restore( $first, Transfer::ACCOUNT_META_KEY, 'bob@example.test' );
		Transfer::restore( $second, Transfer::ACCOUNT_META_KEY, 'bob@example.test' );

		$this->assertSame( 'approved', wp_get_comment_status( $first ) );
		$this->assertSame( 'trash', wp_get_comment_status( $second ), 'Also for someone without an account.' );
	}

	/**
	 * Someone without an account who already has an RSVP here keeps that one too.
	 *
	 * @since TBD
	 *
	 * @covers ::restore_identity
	 * @covers ::trash_duplicate
	 * @covers ::has_other_rsvp
	 *
	 * @return void
	 */
	public function test_restore_with_rsvp_by_email(): void {
		$event  = $this->create_event();
		$fields = array( 'comment_author_email' => 'bob@example.test' );
		$own    = $this->create_rsvp( $event, $fields );
		$again  = $this->create_rsvp( $event, $fields );
		$other  = $this->create_rsvp( $event, array( 'comment_author_email' => 'eva@example.test' ) );
		$record = $this->create_rsvp( $event, $fields + array( 'comment_approved' => Schedule_Change::MOVED ) );

		$this->expectOutputRegex( '/the attendee already has one on this site/' );

		foreach ( array( $again, $other, $record ) as $comment_id ) {
			$this->assertTrue( Transfer::restore( $comment_id, Provider::TAXONOMY, 'email' ) );
		}

		$this->assertSame( 'approved', wp_get_comment_status( $own ) );
		$this->assertSame( 'trash', wp_get_comment_status( $again ) );
		$this->assertSame( 'approved', wp_get_comment_status( $other ) );
		$this->assertSame(
			Schedule_Change::MOVED,
			Comment_Access::get_stored_comment( $record )->comment_approved,
			'The record of a moved RSVP is not a second one.'
		);
	}

	/**
	 * Whose RSVP another is, is told by what its provider identifies people with.
	 *
	 * @since TBD
	 *
	 * @covers ::has_other_rsvp
	 *
	 * @return void
	 */
	public function test_has_other_rsvp(): void {
		$event = $this->create_event();
		$user  = $this->factory()->user->create();
		$own   = $this->create_rsvp(
			$event,
			array(
				'user_id'              => $user,
				'comment_author_email' => 'ann@example.test',
				'comment_author_url'   => 'https://example.test/ann',
			)
		);
		$rsvp  = Comment_Access::get_stored_comment( $this->create_rsvp( $event ) );
		$has   = static fn( Identity_Type $type, int|string $value, string $provider = '' ): bool =>
			Utility::invoke_hidden_method(
				new Transfer(),
				'has_other_rsvp',
				array( $rsvp, new Identity( $type, $value ), $provider )
			);

		External_Id::get_instance()->link( $own, 'tickets', 42 );

		$this->assertTrue( $has( Identity_Type::WP_USER_ID, $user ) );
		$this->assertTrue( $has( Identity_Type::EMAIL, 'ann@example.test' ) );
		$this->assertFalse( $has( Identity_Type::EMAIL, 'bob@example.test' ) );
		$this->assertTrue( $has( Identity_Type::URL, 'https://example.test/ann' ) );
		$this->assertTrue( $has( Identity_Type::EXTERNAL_ID, 42, 'tickets' ) );
		$this->assertFalse( $has( Identity_Type::EXTERNAL_ID, 42, 'other' ), 'Another provider has other people.' );
	}

	/**
	 * The account behind an anonymous RSVP is only exported for whoever may see it.
	 *
	 * @since TBD
	 *
	 * @covers ::stage
	 * @covers ::selects
	 *
	 * @return void
	 */
	public function test_stage_anonymous(): void {
		$event = $this->create_event();
		$ann   = $this->factory()->user->create( array( 'user_email' => 'ann@example.test' ) );
		$bob   = $this->factory()->user->create( array( 'user_email' => 'bob@example.test' ) );
		$admin = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		$first = $this->create_rsvp( $event, array( 'user_id' => $ann ) );
		$named = $this->create_rsvp( $event, array( 'user_id' => $bob ) );

		add_comment_meta( $first, Rsvp::ANONYMOUS_META_KEY, 1 );
		add_comment_meta( $named, Rsvp::ANONYMOUS_META_KEY, 0 );

		$account = static function ( int $viewer, int $comment_id, string $prefix ) use ( $event ): string {
			wp_set_current_user( $viewer );
			Transfer::stage( $prefix, $event );
			wp_cache_delete( $comment_id, 'comment_meta' );

			return (string) get_comment_meta( $comment_id, $prefix . Transfer::ACCOUNT_META_KEY, true );
		};

		$this->assertSame( '', $account( $bob, $first, 'a:' ) );
		$this->assertSame( 'bob@example.test', $account( $ann, $named, 'b:' ) );
		$this->assertSame( 'ann@example.test', $account( $ann, $first, 'c:' ), 'It is their own.' );
		$this->assertSame( 'ann@example.test', $account( $admin, $first, 'd:' ) );
	}

	/**
	 * Tokens are told from other meta.
	 *
	 * @since TBD
	 *
	 * @covers ::is_secret
	 *
	 * @return void
	 */
	public function test_is_secret(): void {
		$this->assertTrue( Transfer::is_secret( '_gatherpress_rsvp_token' ) );
		$this->assertTrue( Transfer::is_secret( '_gatherpress_rsvp_token_issued' ) );
		$this->assertFalse( Transfer::is_secret( Transfer::ACCOUNT_META_KEY ) );
	}

	/**
	 * An RSVP from another system can be found by its ID there.
	 *
	 * @since TBD
	 *
	 * @covers ::restore_term
	 * @covers ::restore_identity
	 *
	 * @return void
	 */
	public function test_restore_external_id(): void {
		$registry  = Provider_Registry::get_instance();
		$providers = Utility::get_hidden_property( $registry, 'providers' );
		$provider  = new class() extends Provider {

			/**
			 * The slug.
			 *
			 * @return string
			 */
			public static function get_slug(): string {
				return 'tickets';
			}

			/**
			 * The identity type.
			 *
			 * @return Identity_Type
			 */
			public static function get_identity_type(): Identity_Type {
				return Identity_Type::EXTERNAL_ID;
			}

			/**
			 * The label.
			 *
			 * @return string
			 */
			public static function get_label(): string {
				return 'Tickets';
			}
		};

		$registry->register( $provider );

		try {
			$event   = $this->create_event();
			$rsvp    = $this->create_rsvp( $event );
			$without = $this->create_rsvp( $event );

			add_comment_meta( $rsvp, 'gatherpress_rsvp_external_id', 42 );

			$this->assertTrue( Transfer::restore( $rsvp, Provider::TAXONOMY, 'tickets' ) );
			$this->assertTrue( Transfer::restore( $without, Provider::TAXONOMY, 'tickets' ) );

			$found = ( new Storage( $event ) )->get( new Identity( Identity_Type::EXTERNAL_ID, 42 ), $provider );

			$this->assertSame( $rsvp, (int) $found?->comment->comment_ID );

			// One whose plugin isn't here is found once it is.
			$later = $this->create_rsvp( $event );

			add_comment_meta( $later, 'gatherpress_rsvp_external_id', 7 );
			Transfer::restore( $later, Provider::TAXONOMY, 'not_here_yet' );
			$this->assertSame(
				array( (string) $later ),
				array_map(
					'strval',
					$GLOBALS['wpdb']->get_col(
						$GLOBALS['wpdb']->prepare(
							'SELECT comment_id FROM %i WHERE provider = %s AND external_id = 7',
							External_Id::table(),
							'not_here_yet'
						)
					)
				)
			);
		} finally {
			Utility::set_and_get_hidden_property( $registry, 'providers', $providers );
		}
	}

	/**
	 * A value that isn't valid, or a comment that can't have it, is ignored.
	 *
	 * @since TBD
	 *
	 * @covers ::restore
	 * @covers ::restore_account
	 * @covers ::restore_term
	 *
	 * @return void
	 */
	public function test_restore_ignored(): void {
		$event = $this->create_event();
		$rsvp  = $this->create_rsvp( $event );
		$plain = $this->create_rsvp( $event, array( 'comment_type' => 'comment' ) );
		$user  = $this->factory()->user->create( array( 'user_email' => 'ann@example.test' ) );

		$this->assertTrue( Transfer::restore( $rsvp, Transfer::ACCOUNT_META_KEY, 'nobody' ) );
		$this->assertTrue( Transfer::restore( $rsvp, Status::TAXONOMY, 'no_status' ) );
		$this->assertTrue( Transfer::restore( $rsvp, Status::TAXONOMY, 'unknown' ) );
		$this->assertTrue( Transfer::restore( $rsvp, Provider::TAXONOMY, '' ) );
		$this->assertTrue( Transfer::restore( $rsvp, Flag::TAXONOMY, 'Not A Slug' ) );
		$this->assertTrue( Transfer::restore( $plain, Status::TAXONOMY, 'attending' ) );
		$this->assertTrue( Transfer::restore( $plain, Transfer::ACCOUNT_META_KEY, 'ann@example.test' ) );

		foreach ( array( $rsvp, $plain ) as $comment_id ) {
			foreach ( Transfer::TAXONOMIES as $taxonomy ) {
				$this->assertSame( array(), $this->terms( $comment_id, $taxonomy ) );
			}

			$this->assertNotSame( $user, (int) Comment_Access::get_stored_comment( $comment_id )->user_id );
		}
	}
}
