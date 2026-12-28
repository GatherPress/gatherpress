<?php
/**
 * Unit tests for GatherPress\Core\Rsvp\Response\Provider_Registry.
 *
 * @package GatherPress\Core\Rsvp\Response
 * @since 0.35.0
 */

namespace GatherPress\Tests\Core\Rsvp\Response;

use GatherPress\Core\Rsvp\Response\Identity;
use GatherPress\Core\Rsvp\Response\Identity_Type;
use GatherPress\Core\Rsvp\Response\Provider\Base as Provider;
use GatherPress\Core\Rsvp\Response\Provider\Email;
use GatherPress\Core\Rsvp\Response\Provider\User;
use GatherPress\Core\Rsvp\Response\Provider_Registry;
use GatherPress\Tests\Base;
use ReflectionClass;
use InvalidArgumentException;
use WP_Comment;

/**
 * Class Test_Provider_Registry.
 *
 * @coversDefaultClass \GatherPress\Core\Rsvp\Response\Provider_Registry
 */
class Test_Provider_Registry extends Base {

	/**
	 * Build a throwaway provider with the given slug.
	 *
	 * @param string $slug Provider slug.
	 *
	 * @return Provider
	 */
	protected function make_provider( string $slug ): Provider {
		return new class( $slug ) extends Provider {

			/**
			 * Slug shared with the static accessor.
			 *
			 * @var string
			 */
			public static string $test_slug = '';

			/**
			 * Store the slug for the static accessor.
			 *
			 * @param string $slug Provider slug.
			 */
			public function __construct( string $slug ) {
				self::$test_slug = $slug;
			}

			/**
			 * Provider slug.
			 *
			 * @return string
			 */
			public static function get_slug(): string {
				return self::$test_slug;
			}

			/**
			 * Identity type handled by this provider.
			 *
			 * @return Identity_Type
			 */
			public static function get_identity_type(): Identity_Type {
				return Identity_Type::EXTERNAL_ID;
			}

			/**
			 * Human label.
			 *
			 * @return string
			 */
			public static function get_label(): string {
				return 'Unit Test Provider';
			}

			/**
			 * Display name for an identity.
			 *
			 * @param Identity $identity The identity.
			 *
			 * @return string
			 */
			public function get_display_name( Identity $identity ): string {
				return 'External #' . $identity->value;
			}
		};
	}

	/**
	 * The core providers registered on gatherpress_loaded are queryable
	 * through every read accessor.
	 *
	 * @covers ::register_rsvp_providers
	 * @covers ::register_core_types
	 * @covers ::is_registered
	 * @covers ::get
	 * @covers ::get_all
	 * @covers ::get_slugs
	 * @covers ::from_slug
	 *
	 * @return void
	 */
	public function test_core_providers_are_registered_and_readable(): void {
		$registry = Provider_Registry::get_instance();

		$registry->register_rsvp_providers();

		$this->assertTrue( $registry->is_registered( 'user' ) );
		$this->assertTrue( $registry->is_registered( 'email' ) );
		$this->assertInstanceOf( User::class, $registry->get( 'user' ) );
		$this->assertInstanceOf( Email::class, $registry->get( 'email' ) );
		$this->assertNull( $registry->get( 'nonexistent' ) );

		$slugs = $registry->get_slugs();
		$this->assertContains( 'user', $slugs );
		$this->assertContains( 'email', $slugs );

		$all = $registry->get_all();
		$this->assertArrayHasKey( 'user', $all );
		$this->assertArrayHasKey( 'email', $all );

		$this->assertInstanceOf( Email::class, Provider_Registry::from_slug( 'email' ) );
		$this->assertNull( Provider_Registry::from_slug( 'nonexistent' ) );
	}

	/**
	 * Registration accepts a new provider once, refuses the duplicate,
	 * and rejects slugs that are too short.
	 *
	 * @covers ::register
	 *
	 * @return void
	 */
	public function test_register_validates_and_deduplicates(): void {
		$registry = Provider_Registry::get_instance();
		$provider = $this->make_provider( 'unit-test-provider' );

		$this->assertTrue( $registry->register( $provider ), 'A new provider registers.' );
		$this->assertFalse( $registry->register( $provider ), 'A duplicate slug is refused.' );
		$this->assertTrue( $registry->is_registered( 'unit-test-provider' ) );

		$this->expectException( InvalidArgumentException::class );

		$registry->register( $this->make_provider( 'abc' ) );
	}

	/**
	 * Constructing the registry wires the gatherpress_loaded listener and
	 * registers the core providers. The bootstrap instance predates
	 * coverage collection, so force a fresh construction.
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 * @covers ::register_core_types
	 *
	 * @return void
	 */
	public function test_constructor_wires_hooks_and_core_types(): void {
		$reflection = new ReflectionClass( Provider_Registry::class );
		$property   = $reflection->getProperty( 'instance' );
		$property->setAccessible( true );

		$original = $property->getValue();
		$property->setValue( null, null );

		$registry = Provider_Registry::get_instance();

		$this->assertSame(
			PHP_INT_MIN,
			has_action( 'gatherpress_loaded', array( $registry, 'register_rsvp_providers' ) ),
			'Construction hooks provider registration onto gatherpress_loaded as early as possible.'
		);
		$this->assertTrue( $registry->is_registered( 'user' ), 'Core user provider registers at construction.' );
		$this->assertTrue( $registry->is_registered( 'email' ), 'Core email provider registers at construction.' );

		remove_action( 'gatherpress_loaded', array( $registry, 'register_rsvp_providers' ), PHP_INT_MIN );
		$property->setValue( null, $original );
	}

	/**
	 * A comment's provider is its stored term, or else inferred from its user ID, then its author email.
	 *
	 * @since TBD
	 *
	 * @covers ::for_comment
	 *
	 * @return void
	 */
	public function test_for_comment(): void {
		$registry = Provider_Registry::get_instance();
		$event_id = $this->factory->post->create();
		$comment  = fn( array $args ): WP_Comment => get_comment(
			$this->factory->comment->create( array_merge( array( 'comment_post_ID' => $event_id ), $args ) )
		);

		$stored = $comment(
			array(
				'user_id'              => 0,
				'comment_author_email' => 'stored@example.test',
			)
		);
		wp_set_object_terms( (int) $stored->comment_ID, User::get_slug(), Provider::TAXONOMY );
		$this->assertInstanceOf(
			User::class,
			$registry->for_comment( $stored ),
			'The stored term wins over the fallbacks.'
		);

		$this->assertInstanceOf(
			User::class,
			$registry->for_comment( $comment( array( 'user_id' => $this->factory->user->create() ) ) ),
			'A user ID falls back to the user provider.'
		);

		$this->assertInstanceOf(
			Email::class,
			$registry->for_comment(
				$comment(
					array(
						'user_id'              => 0,
						'comment_author_email' => 'fallback@example.test',
					)
				)
			),
			'An author email falls back to the email provider.'
		);

		$unregistered = $comment(
			array(
				'user_id'              => 0,
				'comment_author_email' => '',
			)
		);
		wp_set_object_terms( (int) $unregistered->comment_ID, 'gone-provider', Provider::TAXONOMY );
		$this->assertNull(
			$registry->for_comment( $unregistered ),
			'An unregistered term, with no user or email to fall back on, resolves no provider.'
		);
	}

	/**
	 * A comment's provider still resolves when the provider taxonomy isn't registered.
	 *
	 * @since TBD
	 *
	 * @covers ::for_comment
	 *
	 * @return void
	 */
	public function test_for_comment_without_the_taxonomy(): void {
		global $wp_taxonomies;

		$comment  = get_comment(
			$this->factory->comment->create(
				array(
					'comment_post_ID'      => $this->factory->post->create(),
					'user_id'              => 0,
					'comment_author_email' => 'fallback@example.test',
				)
			)
		);
		$taxonomy = $wp_taxonomies[ Provider::TAXONOMY ];

		unset( $wp_taxonomies[ Provider::TAXONOMY ] );
		$provider = Provider_Registry::get_instance()->for_comment( $comment );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Puts back the taxonomy the test removed.
		$wp_taxonomies[ Provider::TAXONOMY ] = $taxonomy;

		$this->assertInstanceOf( Email::class, $provider, 'A WP_Error from the term lookup falls back like no term.' );
	}

	/**
	 * A comment's provider is read from the term cache, which a miss primes, so a primed list queries once.
	 *
	 * @since TBD
	 *
	 * @covers ::for_comment
	 *
	 * @return void
	 */
	public function test_for_comment_reads_the_term_cache(): void {
		$registry = Provider_Registry::get_instance();
		$post_id  = $this->factory->post->create();
		$ids      = $this->factory->comment->create_many( 2, array( 'comment_post_ID' => $post_id ) );
		$lookups  = 0;
		$count    = static function ( $terms ) use ( &$lookups ) {
			++$lookups;

			return $terms;
		};

		foreach ( $ids as $id ) {
			wp_set_object_terms( $id, User::get_slug(), Provider::TAXONOMY );
		}

		add_filter( 'get_object_terms', $count );

		$this->assertInstanceOf( User::class, $registry->for_comment( get_comment( $ids[0] ) ) );
		$this->assertInstanceOf( User::class, $registry->for_comment( get_comment( $ids[0] ) ) );
		$this->assertSame( 1, $lookups, 'A miss queries once and primes the cache for the next lookup.' );

		clean_object_term_cache( $ids, 'comment' );
		update_object_term_cache( $ids, 'comment' );
		$lookups = 0;

		foreach ( $ids as $id ) {
			$this->assertInstanceOf( User::class, $registry->for_comment( get_comment( $id ) ) );
		}

		remove_filter( 'get_object_terms', $count );

		$this->assertSame( 0, $lookups, 'Primed terms are read without a query per RSVP.' );
	}

	/**
	 * A comment whose provider term changes after a lookup resolves to the new provider.
	 *
	 * @since TBD
	 *
	 * @covers ::for_comment
	 *
	 * @return void
	 */
	public function test_for_comment_follows_a_changed_provider_term(): void {
		$registry = Provider_Registry::get_instance();
		$id       = $this->factory->comment->create();

		wp_set_object_terms( $id, User::get_slug(), Provider::TAXONOMY );

		$this->assertInstanceOf( User::class, $registry->for_comment( get_comment( $id ) ) );

		wp_set_object_terms( $id, Email::get_slug(), Provider::TAXONOMY );

		$this->assertInstanceOf(
			Email::class,
			$registry->for_comment( get_comment( $id ) ),
			'Changing the term clears the cached lookup.'
		);
	}
}
