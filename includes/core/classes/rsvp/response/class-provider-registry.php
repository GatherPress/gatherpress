<?php
/**
 * RSVP Provider Registry - Singleton registry for managing RSVP providers.
 *
 * This class provides a centralized registry for RSVP types, allowing plugins
 * to register new types without modifying core code. It uses the Singleton
 * pattern to ensure only one registry instance exists.
 *
 * @package GatherPress\Core\Rsvp\Response
 * @since 0.35.0
 */

namespace GatherPress\Core\Rsvp\Response;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Rsvp\Comment_Access;
use GatherPress\Core\Rsvp\Response\Provider\Base as Provider;
use GatherPress\Core\Rsvp\Response\Provider\Email;
use GatherPress\Core\Rsvp\Response\Provider\User;
use GatherPress\Core\Traits\Singleton;
use InvalidArgumentException;
use WP_Comment;
use WP_Term;

/**
 * Class RSVP Provider Registry - Singleton registry for managing RSVP providers.
 *
 * Manages registration and retrieval of RSVP type handlers (instances of Rsvp_Type).
 * Uses Singleton pattern for global access.
 *
 * @since 0.35.0
 */
final class Provider_Registry {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Array of registered RSVP type instances.
	 *
	 * @since 0.35.0
	 *
	 * @var array<string, Provider> Registered provider instances, keyed by slug.
	 */
	private array $providers = array();

	/**
	 * Class constructor.
	 *
	 * Initializes the registry and sets up hooks for registration.
	 *
	 * @since 0.35.0
	 */
	protected function __construct() {
		$this->setup_hooks();
		$this->register_core_types();
	}

	/**
	 * Set up hooks for RSVP type registration.
	 *
	 * @since 0.35.0
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		// PHP_INT_MIN so providers register before any other gatherpress_loaded listener consumes them.
		add_action( 'gatherpress_loaded', array( $this, 'register_rsvp_providers' ), PHP_INT_MIN );
	}

	/**
	 * Get a registered RSVP type by slug.
	 *
	 * @since 0.35.0
	 *
	 * @param string $slug The RSVP type slug.
	 *
	 * @return Provider|null The provider instance, or null if not registered.
	 */
	public static function from_slug( string $slug ): ?Provider {
		return self::get_instance()->get( $slug );
	}

	/**
	 * Register an RSVP type instance.
	 *
	 * Registers a type handler instance with the registry. If a type with the
	 * same slug already exists, it will be overwritten (allowing for type extension).
	 *
	 * @since 0.35.0
	 * @throws InvalidArgumentException If type instance is invalid.
	 *
	 * @param Provider $provider The RSVP provider instance to register.
	 *
	 * @return bool True if the provider was registered, false if the slug was already registered.
	 */
	public function register( Provider $provider ): bool {
		$slug = $provider->get_slug();

		if ( strlen( $slug ) < 4 ) {
			throw new InvalidArgumentException( 'The Provider\'s slug must string with more than four characters.' );
		}

		if ( $this->is_registered( $slug ) ) {
			return false;
		}

		$this->providers[ $slug ] = $provider;

		return true;
	}

	/**
	 * Check if an RSVP type is registered.
	 *
	 * @since 0.35.0
	 *
	 * @param string $slug The RSVP type slug.
	 *
	 * @return bool True if the type is registered, false otherwise.
	 */
	public function is_registered( string $slug ): bool {
		return isset( $this->providers[ $slug ] );
	}

	/**
	 * Get a registered RSVP type by slug.
	 *
	 * @since 0.35.0
	 *
	 * @param string $slug The RSVP type slug.
	 *
	 * @return Provider|null The type instance, or null if not registered.
	 */
	public function get( string $slug ): ?Provider {
		return $this->providers[ $slug ] ?? null;
	}

	/**
	 * Get all registered RSVP types.
	 *
	 * @since 0.35.0
	 *
	 * @return Provider[] Associative array of registered types, keyed by slug.
	 */
	public function get_all(): array {
		return $this->providers;
	}

	/**
	 * Get all registered RSVP type slugs.
	 *
	 * Useful for iteration or checking which types are available.
	 *
	 * @since 0.35.0
	 *
	 * @return string[] List of registered type slugs.
	 */
	public function get_slugs(): array {
		return array_keys( $this->providers );
	}

	/**
	 * Get the provider that issued an RSVP response.
	 *
	 * Reads the provider term on the RSVP comment. Falls back to the user
	 * provider for a comment with a user ID, then the email provider for one
	 * with a valid author email as stored, since an anonymous RSVP's address
	 * is withheld from most readers, so RSVPs saved before provider terms existed,
	 * or by a path that doesn't add the term, still resolve. Reads the term
	 * cache first, and primes it on a miss, so a list whose terms were primed
	 * together, or repeated lookups of one RSVP, don't query per RSVP.
	 *
	 * @since TBD
	 *
	 * @param WP_Comment $comment The comment that stores the RSVP response.
	 *
	 * @return Provider|null The provider, or null when none can be resolved.
	 */
	public function for_comment( WP_Comment $comment ): ?Provider {
		$comment_id = (int) $comment->comment_ID;
		$terms      = get_object_term_cache( $comment_id, Provider::TAXONOMY );

		if ( false === $terms ) {
			$terms = wp_get_object_terms( $comment_id, Provider::TAXONOMY, array( 'update_term_meta_cache' => false ) );

			if ( is_array( $terms ) ) {
				wp_cache_set( $comment_id, wp_list_pluck( $terms, 'term_id' ), Provider::TAXONOMY . '_relationships' );
			}
		}

		$term     = is_array( $terms ) ? ( $terms[0] ?? null ) : null;
		$provider = $term instanceof WP_Term ? $this->get( $term->slug ) : null;

		if ( null === $provider && (int) $comment->user_id > 0 ) {
			$provider = $this->get( User::get_slug() );
		} elseif (
			null === $provider
			&& is_email( ( Comment_Access::get_stored_comment( $comment_id ) ?? $comment )->comment_author_email )
		) {
			$provider = $this->get( Email::get_slug() );
		}

		return $provider;
	}

	/**
	 * Register core RSVP types (user and email).
	 *
	 * Called early during initialization to register the built-in RSVP types.
	 * Companion plugins should not hook into this; use the 'gatherpress_register_rsvp_types'
	 * action instead.
	 *
	 * @since 0.35.0
	 *
	 * @return void
	 */
	public function register_core_types(): void {
		$this->register( new User() );
		$this->register( new Email() );
	}

	/**
	 * Fire the action that lets plugins register custom RSVP providers.
	 *
	 * Runs on `gatherpress_loaded`, after the core `user` and `email`
	 * providers are registered, so companion plugins can add their own
	 * identity providers via the `gatherpress_register_rsvp_types` action.
	 *
	 * @since 0.35.0
	 *
	 * @return void
	 */
	public function register_rsvp_providers(): void {
		/**
		 * Fires so plugins can register custom RSVP providers.
		 *
		 * A provider defines a new RSVP identity source — a membership
		 * system, an external ticketing platform, and so on. Register one
		 * by passing an instance of a
		 * `GatherPress\Core\Rsvp\Response\Provider\Base` subclass to the
		 * registry. Core registers the `user` and `email` providers before
		 * this fires.
		 *
		 * ```php
		 * add_action( 'gatherpress_register_rsvp_types', function ( $registry ) {
		 *     $registry->register( new My_Plugin\Membership_Provider() );
		 * } );
		 * ```
		 *
		 * The full provider contract and a worked example live in the
		 * RSVP developer guide (`docs/developer/rsvp/README.md`).
		 *
		 * @since 0.35.0
		 *
		 * @param Provider_Registry $registry The RSVP provider registry.
		 */
		do_action( 'gatherpress_register_rsvp_types', $this );
	}
}
