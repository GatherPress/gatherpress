<?php
/**
 * Class for custom rewrite endpoints and their query handling in GatherPress.
 *
 * This file defines the `Endpoint` class, which is responsible for managing
 * custom rewrite rules, query variables and template redirects for endpoints
 * tied to specific post types or taxonomies in the GatherPress plugin.
 *
 * @package GatherPress\Core\Calendar\External
 * @since 0.34.0
 */

namespace GatherPress\Core\Calendar\External;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use WP_Post_Type;
use WP_Taxonomy;

/**
 * Manages Custom Endpoints for Post Types and Taxonomies in GatherPress.
 *
 * The `Endpoint` class provides functionality for registering custom endpoints
 * based on post types or taxonomies. It defines rewrite rules, adds custom query
 * variables, and handles both template redirects and custom templates. This class
 * is responsible for:
 *
 * The class supports registering endpoints for custom slugs, handling validation
 * callbacks, and dynamically redirecting or rendering templates based on the request.
 *
 * @since 0.34.0
 */
class Endpoint {

	/**
	 * Internal, non-public, name of the query variable used to identify the endpoint.
	 *
	 * This property holds the custom query variable name that will be appended to the
	 * endpoint's URL. It is used to differentiate the various types of endpoints.
	 *
	 * @since 0.34.0
	 *
	 * @var string
	 */
	public string $query_var;

	/**
	 * Holds the registered WP_Post_Type or WP_Taxonomy object.
	 *
	 * Depending on the `object_type` parameter, this property will either store
	 * a `WP_Post_Type` object for a post type or a `WP_Taxonomy` object for a taxonomy.
	 * This is used to generate the correct rewrite rules and handle URL matching.
	 *
	 * An unregistered object leaves the failed lookup in place — `null` from
	 * `get_post_type_object()`, `false` from `get_taxonomy()` — and registration
	 * bails, so the endpoint is never initialized.
	 *
	 * @since 0.34.0
	 *
	 * @var WP_Post_Type|WP_Taxonomy|false|null
	 */
	public $type_object;

	/**
	 * Callback function used to validate requests made to the endpoint.
	 *
	 * The validation callback is used during template redirects and query validation
	 * to ensure that the endpoint request meets certain conditions before proceeding.
	 *
	 * @since 0.34.0
	 *
	 * @var callable
	 */
	public $validation_callback;

	/**
	 * List of configured endpoint resolvers.
	 *
	 * This property holds an array of endpoint types such as `Redirect` and
	 * `Template`, which determine how the endpoint behaves (e.g., whether it
	 * redirects or serves a template).
	 *
	 * @since 0.34.0
	 *
	 * @var Endpoint_Type[]
	 */
	public array $types;

	/**
	 * Regular expression used to match the endpoint URL structure.
	 *
	 * This property holds the regular expression pattern that will be used to define the
	 * endpoint URL structure. It is combined with the post type or taxonomy rewrite base
	 * and the slug of the endpoint.
	 *
	 * @since 0.34.0
	 *
	 * @var string
	 */
	public string $reg_ex;

	/**
	 * Holds the object type.
	 *
	 * Depending on the `object_type` parameter, this property will either store
	 * `post_type` for a post type or `taxonomy` for a taxonomy. Used to generate
	 * the correct rewrite rules and handle URL matching.
	 *
	 * @since 0.34.0
	 *
	 * @var string
	 */
	public string $object_type;

	/**
	 * Class constructor.
	 *
	 * Initializes the endpoint by setting up necessary properties and ensuring
	 * that the provided object type is valid.
	 *
	 * @since 0.34.0
	 *
	 * @param string          $query_var           The query variable used in WP_Query to identify the endpoint.
	 * @param string          $type_name           The name of the post type or taxonomy this endpoint operates on.
	 * @param callable        $validation_callback Callback function used to validate requests made to the endpoint.
	 * @param Endpoint_Type[] $types               List of endpoint types (such as redirects or templates) supported.
	 * @param string          $reg_ex              Regular expression pattern for matching URLs handled by the endpoint.
	 * @param string          $object_type         Type of object, either 'post' (default) or 'taxonomy'.
	 */
	public function __construct(
		string $query_var,
		string $type_name,
		callable $validation_callback,
		array $types,
		string $reg_ex,
		string $object_type = 'post_type'
	) {
		// Construction stores the validated args; the actual registration
		// (rewrite rules + filter / action hooks) happens in init(), which
		// callers invoke explicitly via the `(new Endpoint(...))->init()`
		// chain. Separating construction from registration keeps callers
		// honest about side effects (SonarCloud php:S1848 flags the older
		// "instantiate for side effects" pattern).
		if ( $this->is_valid_registration( $type_name, $types, $object_type ) ) {
			$this->query_var           = $query_var;
			$this->validation_callback = $validation_callback;
			$this->types               = $types;
			$this->reg_ex              = $reg_ex;
			$this->object_type         = $object_type;
		}
	}

	/**
	 * Initializes the endpoint by registering rewrite rules and handling query variables.
	 *
	 * The method generates rewrite rules for the endpoint based on the post type or taxonomy rewrite base
	 * and matches against the provided slugs. It also filters allowed query variables to include
	 * the custom query variable for the endpoint.
	 * The method hooks into the `template_redirect` action to handles template loading
	 * or redirecting based on the endpoint type.
	 *
	 * An object with rewrites disabled gets no rule, but a request with the
	 * endpoint's query var still works, as the calendar links of a single
	 * event have when WordPress gives it a query string URL. An endpoint whose registration failed does nothing.
	 *
	 * @since 0.34.0
	 * @since TBD    Skips a failed registration, and the rule of an object with rewrites disabled.
	 *
	 * @return self
	 */
	public function init(): self {
		if ( ! $this->is_registered() ) {
			return $this;
		}

		if ( $this->has_rewrites() ) {
			$this->add_rule();
		}

		// Allow the custom query variable by filtering the public query vars.
		add_filter( 'query_vars', array( $this, 'allow_query_vars' ) );

		// Handle whether to include a template or redirect the request.
		add_action( 'template_redirect', array( $this, 'template_redirect' ) );

		return $this;
	}

	/**
	 * Whether the constructor accepted the endpoint, so its properties are set.
	 *
	 * @since TBD
	 *
	 * @return bool True if the registration was valid.
	 */
	protected function is_registered(): bool {
		return isset( $this->reg_ex );
	}

	/**
	 * Whether the endpoint's post type or taxonomy has rewrites, as the sitewide endpoint always does.
	 *
	 * @since TBD
	 *
	 * @return bool False if the object was registered with `rewrite` set to false.
	 */
	protected function has_rewrites(): bool {
		return ! is_object( $this->type_object ) || false !== $this->type_object->rewrite;
	}

	/**
	 * Adds the endpoint's rewrite rule.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function add_rule(): void {
		// Build the regular expression pattern for matching the custom endpoint URL structure.
		$reg_ex_pattern = $this->get_regex_pattern();

		// Define the URL structure for handling matched requests via query vars.
		// Example result: 'index.php?post_type=gatherpress_event&name=$matches[1]&gatherpress_calendar=$matches[2]'.
		$rewrite_url = add_query_arg( $this->get_rewrite_atts(), 'index.php' );

		// Add the rewrite rule to WordPress.
		add_rewrite_rule( $reg_ex_pattern, $rewrite_url, 'top' );

		// Trigger a flush of rewrite rules.
		self::maybe_flush_rewrite_rules( $reg_ex_pattern, $rewrite_url );
	}

	/**
	 * Build the regular expression pattern for matching the custom endpoint URL structure,
	 * based on the rewrite base (slug) for the post type or taxonomy.
	 *
	 * @since 0.34.0
	 *
	 * @return string The compiled regex pattern.
	 */
	protected function get_regex_pattern(): string {
		return sprintf(
			$this->reg_ex,
			$this->get_rewrite_base(),
			join( '|', $this->get_slugs() )
		);
	}

	/**
	 * Gets the rewrite base the way WordPress core builds its own rules.
	 *
	 * With `with_front`, the slug follows the permalink front, so the rule
	 * matches the links WordPress generates for the post type or taxonomy.
	 *
	 * @since 0.37.0
	 *
	 * @return string The rewrite base.
	 */
	protected function get_rewrite_base(): string {
		global $wp_rewrite;

		/**
		 * The registered post type or taxonomy object.
		 *
		 * @var WP_Post_Type|WP_Taxonomy $type_object Registration resolved the object before the
		 *                                           endpoint could initialize, and the object-less
		 *                                           sitewide endpoint overrides the regex pattern.
		 */
		$type_object = $this->type_object;

		/**
		 * Rewrite settings of the registered object.
		 *
		 * @var array<string, mixed>|true $rewrite Objects with rewrites disabled get no rule.
		 */
		$rewrite = $type_object->rewrite;

		// Core only fills in rewrite defaults in the admin or with pretty permalinks.
		$prefix = ( $rewrite['with_front'] ?? true ) ? substr( $wp_rewrite->front, 1 ) : $wp_rewrite->root;

		return $prefix . $this->get_rewrite_slug();
	}

	/**
	 * Gets the rewrite slug of the post type or taxonomy.
	 *
	 * @since 0.37.0
	 * @since TBD    Falls back to the object's name, as WordPress core does.
	 *
	 * @return string The rewrite slug.
	 */
	protected function get_rewrite_slug(): string {
		/**
		 * The registered post type or taxonomy object.
		 *
		 * @var WP_Post_Type|WP_Taxonomy $type_object Registration resolved the object before the
		 *                                           endpoint could initialize, and the object-less
		 *                                           sitewide endpoint overrides the regex pattern.
		 */
		$type_object = $this->type_object;

		/**
		 * Rewrite settings of the registered object.
		 *
		 * @var array<string, mixed>|true $rewrite Objects with rewrites disabled get no rule.
		 */
		$rewrite = $type_object->rewrite;

		// With plain permalinks, core leaves the default `true` rather than filling in the slug.
		return empty( $rewrite['slug'] ) ? $type_object->name : $rewrite['slug'];
	}

	/**
	 * Defines the rewrite replacement attributes for the custom feed endpoint.
	 *
	 * This method defines the rewrite replacement attributes
	 * for the custom feed endpoint to be further processed by add_rewrite_rule().
	 *
	 * @since 0.34.0
	 *
	 * @return array<string, string> The rewrite replacement attributes for add_rewrite_rule().
	 */
	public function get_rewrite_atts(): array {
		return array_merge(
			$this->get_object_atts(),
			array( $this->query_var => '$matches[2]' )
		);
	}

	/**
	 * Defines the rewrite replacement attributes that find the requested post or term.
	 *
	 * A post type or taxonomy can rename its own query var or turn it off, so
	 * these are the ones WordPress always has. Only a hierarchical post type
	 * uses its own, if it has one, as core does to find a post by its path.
	 * Without one, core uses `pagename`, but `WP::parse_request()` can skip a
	 * rule with that unless a page has the slug, so `name` is used here.
	 *
	 * @since TBD
	 *
	 * @return array<string, string> The attributes, for the slug as the rule's first match.
	 */
	protected function get_object_atts(): array {
		/**
		 * The registered post type or taxonomy object.
		 *
		 * @var WP_Post_Type|WP_Taxonomy $type_object Registration resolved the object before the
		 *                                           endpoint could initialize, and the object-less
		 *                                           sitewide endpoint has no post or term to find.
		 */
		$type_object = $this->type_object;

		if ( $type_object instanceof WP_Taxonomy ) {
			return array(
				'taxonomy' => $type_object->name,
				'term'     => '$matches[1]',
			);
		}

		$slug_var = $type_object->hierarchical && $type_object->query_var ? (string) $type_object->query_var : 'name';

		return array(
			'post_type' => $type_object->name,
			$slug_var   => '$matches[1]',
		);
	}

	/**
	 * Checks if the rewrite rules need to be flushed and deletes them if necessary.
	 *
	 * This method checks if the generated rewrite rules already exist in the DB,
	 * and if its rewrite URL matches the recently generated rewrite URL.
	 * If any of this checks fail, the rewrite rules will be deleted and WordPress
	 * will regenerate them.
	 *
	 * @since 0.34.0
	 * @since TBD Public and static, so `Private_Feed` can share it.
	 *
	 * @param  string $reg_ex_pattern The regular expression pattern for matching the custom endpoint URL structure.
	 * @param  string $rewrite_url    The URL structure for handling matched requests via query vars.
	 *
	 * @return void
	 */
	public static function maybe_flush_rewrite_rules( string $reg_ex_pattern, string $rewrite_url ): void {
		$rules = get_option( 'rewrite_rules' );

		// Without an array there are no saved rules to outdate. WordPress saves an empty string with
		// plain permalinks, so deleting it would have it saved again on every request.
		if ( is_array( $rules ) && ( $rules[ $reg_ex_pattern ] ?? null ) !== $rewrite_url ) {
			delete_option( 'rewrite_rules' );
		}
	}

	/**
	 * Validates the registration of the endpoint based on timing, object type and given endpoint types.
	 *
	 * This method ensures that:
	 * - The action `init` has been fired, meaning the WordPress environment is fully set up.
	 * - The provided object type (post type or taxonomy) is registered.
	 *
	 * If the validation fails, appropriate warnings are triggered using `wp_trigger_error()`.
	 *
	 * @since 0.34.0
	 *
	 * @param string          $type_name   The name of the post type or taxonomy to validate.
	 * @param Endpoint_Type[] $types       Array of endpoint types to register (redirects/templates).
	 * @param string          $object_type The type of object ('post' or 'taxonomy').
	 *
	 * @return bool                        Returns true if registration is valid, false otherwise.
	 */
	private function is_valid_registration( string $type_name, array $types, string $object_type ): bool {
		if ( 0 === did_action( 'init' ) ) {
			wp_trigger_error(
				__CLASS__,
				'was called too early! Run on init to make all the rewrite-vodoo work.',
				E_USER_WARNING
			);
			return false;
		}

		if ( empty( $types ) ) {
			wp_trigger_error(
				__CLASS__,
				'can not be called without endpoint types. Add at least one of either "Redirect" or "Template" to the list of types.', // phpcs:ignore Generic.Files.LineLength.TooLong
				E_USER_WARNING
			);
			return false;
		}

		if ( ! in_array( $object_type, array( 'post_type', 'taxonomy', 'sitewide' ), true ) ) {
			wp_trigger_error(
				__CLASS__,
				"called on '$type_name' doesn't work, because '$object_type' is no supported object type. Use either 'post_type', 'taxonomy' or 'sitewide'.", // phpcs:ignore Generic.Files.LineLength.TooLong
				E_USER_WARNING
			);
			return false;
		}

		// Store the validated post type or taxonomy object for later use.
		switch ( $object_type ) {
			case 'sitewide':
				return true;
			case 'taxonomy':
				$this->type_object = get_taxonomy( $type_name );
				break;
			case 'post_type':
				$this->type_object = get_post_type_object( $type_name );
				break;
			default:
				// $object_type is constrained above to 'post_type', 'taxonomy', or 'sitewide';
				// this arm satisfies php:S131 and is unreachable in practice.
				break; // @codeCoverageIgnore
		}

		if ( ! $this->type_object instanceof WP_Post_Type && ! $this->type_object instanceof WP_Taxonomy ) {
			wp_trigger_error(
				__CLASS__,
				"was called too early! Make sure the '$type_name' $object_type is already registered.",
				E_USER_WARNING
			);
			return false;
		}

		return true;
	}

	/**
	 * Filters the query variables allowed before processing.
	 *
	 * Adds the custom query variable used by the endpoint to the list of allowed
	 * public query variables so that it can be recognized and used by WordPress.
	 *
	 * @since 0.34.0
	 *
	 * @param string[] $public_query_vars The array of allowed query variable names.
	 *
	 * @return string[]                   The updated array of allowed query variable names.
	 */
	public function allow_query_vars( array $public_query_vars ): array {
		$public_query_vars[] = $this->query_var;
		return $public_query_vars;
	}

	/**
	 * Fires before determining which template to load or whether to redirect.
	 *
	 * This method is responsible for:
	 * - Validating the query to ensure the endpoint is correctly matched.
	 * - Performing redirects if the current endpoint has associated redirects.
	 * - Loading a custom template if the endpoint defines one.
	 *
	 * @since 0.34.0
	 * @since TBD    Also answers a feed requested as `?feed=ical`.
	 *
	 * @see https://developer.wordpress.org/reference/hooks/template_redirect/
	 *
	 * @return void
	 */
	public function template_redirect(): void {
		if ( ! $this->is_valid_query() ) {
			return;
		}

		// Get the currently requested endpoint from the list of registered endpoint types.
		$endpoint_type = current(
			wp_list_filter(
				$this->types,
				array(
					'slug' => $this->get_requested_slug(),
				)
			)
		);

		// All calendar endpoints share one query var, so the slug may belong to
		// another endpoint (or be junk from the query string) even when this
		// endpoint's validation passed. Leave the request to WordPress then.
		if ( ! $endpoint_type instanceof Endpoint_Type ) {
			return;
		}

		$endpoint_type->activate( $this );
	}

	/**
	 * Determine whether the endpoint is meant for a feed
	 * and if it has a proper Template defined.
	 *
	 * @since 0.34.0
	 *
	 * @return string The slug of the endpoint or an empty string if not a feed template.
	 */
	public function has_feed(): string {
		if ( str_contains( $this->reg_ex, 'feed/' ) ) {
			$feed_slug = current( $this->get_slugs( __NAMESPACE__ . '\Template' ) );
			if ( ! empty( $feed_slug ) ) {
				return $feed_slug;
			}
		}
		return '';
	}

	/**
	 * Checks if the current query is valid for this endpoint.
	 *
	 * This method uses the validation callback provided during construction
	 * to ensure that the query is valid. It also checks if the custom query
	 * variable is populated, or the request is the endpoint's feed as `?feed=ical`.
	 *
	 * @since 0.34.0
	 * @since TBD    A feed requested with a query string is valid too.
	 *
	 * @return bool True if the query is valid, false otherwise.
	 */
	public function is_valid_query(): bool {
		return ( $this->validation_callback )() && '' !== $this->get_requested_slug();
	}

	/**
	 * Gets the endpoint slug the request asks for.
	 *
	 * Rewrite rules set the endpoint's query var. A link WordPress builds with a
	 * query string, such as `?feed=ical`, only sets `feed`, so a feed endpoint
	 * takes its own feed slug from it.
	 *
	 * @since TBD
	 *
	 * @return string The slug, or an empty string if the request is not for this endpoint.
	 */
	private function get_requested_slug(): string {
		$slug = get_query_var( $this->query_var );

		if ( ! is_string( $slug ) ) {
			// An array or other junk is not a request for this endpoint.
			return '';
		}

		if ( '' !== $slug ) {
			return $slug;
		}

		$feed = $this->has_feed();

		return ( '' !== $feed && get_query_var( 'feed' ) === $feed ) ? $feed : '';
	}

	/**
	 * Retrieves the slugs of the specified endpoint types.
	 *
	 * This method filters the `types` array to get the slugs for either a specific type of endpoint
	 * (e.g., `Redirect` or `Template`) or returns slugs for all types if no type
	 * is specified.
	 *
	 * @since 0.34.0
	 *
	 * @param string|null $entity (Optional). The class name of the endpoint type to filter by
	 *                            (e.g., 'Redirect' or 'Template'). If null, it retrieves slugs for all types.
	 * @return string[]           An array of slugs for the specified or all types.
	 */
	protected function get_slugs( ?string $entity = null ): array {
		// Determine Endpoint_Types to get slug names from.
		$types = ( null === $entity )
			// All?
			? $this->types
			// Or a specific type?
			: array_filter(
				$this->types,
				function ( $type ) use ( $entity ) {
					return $type->is_of_class( $entity );
				}
			);
		return wp_list_pluck( $types, 'slug' );
	}
}
