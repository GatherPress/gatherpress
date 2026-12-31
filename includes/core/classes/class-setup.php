<?php
/**
 * Manages plugin setup and initialization.
 *
 * This class handles various aspects of plugin setup, including registering custom post types and taxonomies,
 * creating custom database tables, and setting up plugin hooks.
 *
 * @package GatherPress\Core
 * @since 0.27.0
 */

namespace GatherPress\Core;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use Exception;
use GatherPress\Core\Admin\Dashboard;
use GatherPress\Core\Admin\Email;
use GatherPress\Core\Admin\Notices\Setup as Notices_Setup;
use GatherPress\Core\Admin\Plugin_Row;
use GatherPress\Core\Calendar\External\Cache as Calendar_Cache;
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Rsvp\Counts as Rsvp_Counts;
use GatherPress\Core\Rsvp\External_Id;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Traits\Singleton;
use WP_Site;

/**
 * Class Setup.
 *
 * Manages plugin setup and initialization.
 *
 * @since 0.27.0
 */
final class Setup {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The most sites a network activation sets up from the browser.
	 *
	 * Setting up more takes longer than a web request is allowed to run, so a
	 * larger network activates with WP-CLI, which has no time limit.
	 *
	 * @since TBD
	 *
	 * @var int
	 */
	public const NETWORK_ACTIVATION_SITE_LIMIT = 300;

	/**
	 * Constructor for the Setup class.
	 *
	 * Initializes and sets up various components of the plugin. Once this
	 * constructor completes, `gatherpress.php` fires the
	 * `gatherpress_loaded` action so subsystems that registered listeners
	 * during instantiation (e.g. the RSVP `Provider_Registry`'s
	 * core-provider registration) run with all classes already wired up.
	 *
	 * @since 0.27.0
	 */
	protected function __construct() {
		$this->instantiate_classes();
		$this->setup_hooks();
	}

	/**
	 * Instantiate singleton classes.
	 *
	 * This method initializes various singleton classes used by the plugin.
	 * It may throw an Exception if there are issues instantiating the classes.
	 *
	 * @since 0.27.0
	 *
	 * @return void
	 *
	 * @throws Exception If there are issues instantiating singleton classes.
	 */
	protected function instantiate_classes(): void {
		Assets::get_instance();
		Blocks\Setup::get_instance();
		Calendar\External\Setup::get_instance();
		Cli::get_instance();
		Coexistence_Guard::get_instance();
		Dashboard::get_instance();
		Email::get_instance();
		Embed::get_instance();
		Event\Setup::get_instance();
		Export::get_instance();
		Feed::get_instance();
		Geocoding::get_instance();
		Import::get_instance();
		// Remove in 0.39.0.
		Legacy\Map_Settings::get_instance();
		// Remove in 0.39.0.
		Legacy\Venue_Map::get_instance();
		Mailer::get_instance();
		Notices_Setup::get_instance();
		Plugin_Row::get_instance();
		Rsvp\Setup::get_instance();
		Settings::get_instance();
		Site_Health::get_instance();
		Shadow_Source::get_instance();
		Topic::get_instance();
		User::get_instance();
		Venue\Setup::get_instance();
	}

	/**
	 * Set up hooks for various purposes.
	 *
	 * This method adds hooks for different purposes as needed.
	 *
	 * @since 0.27.0
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		register_activation_hook( GATHERPRESS_CORE_FILE, array( $this, 'activate_gatherpress_plugin' ) );
		register_deactivation_hook( GATHERPRESS_CORE_FILE, array( $this, 'deactivate_gatherpress_plugin' ) );

		add_action( 'admin_init', array( $this, 'check_plugin_version' ) );
		add_action( 'admin_init', array( $this, 'add_privacy_policy_content' ) );
		add_action( 'admin_notices', array( $this, 'check_gatherpress_alpha' ) );
		add_action( 'network_admin_notices', array( $this, 'check_gatherpress_alpha' ) );
		add_action( 'wp_initialize_site', array( $this, 'on_site_create' ) );
		add_action( 'send_headers', array( $this, 'smash_table' ) );

		add_filter( 'block_categories_all', array( $this, 'register_gatherpress_block_category' ) );
		add_filter( 'wpmu_drop_tables', array( $this, 'on_site_delete' ) );
		add_filter( 'body_class', array( $this, 'add_gatherpress_body_classes' ) );
		add_filter( 'is_protected_meta', array( $this, 'protect_gatherpress_meta' ), 10, 2 );
		add_filter(
			sprintf(
				'plugin_action_links_%s/%s',
				basename( GATHERPRESS_CORE_PATH ),
				basename( GATHERPRESS_CORE_FILE )
			),
			array( $this, 'filter_plugin_action_links' )
		);
		add_filter(
			sprintf(
				'network_admin_plugin_action_links_%s/%s',
				basename( GATHERPRESS_CORE_PATH ),
				basename( GATHERPRESS_CORE_FILE )
			),
			array( $this, 'filter_plugin_action_links' )
		);





		/**
		 * Embed needs to have trailing slash "/" to work!
		 */
		add_filter( 'embed_template', function ( $template ) {

			if ( 'gatherpress_event' === get_post_type() ) {


				add_action('embed_content',function() : void {
					echo do_blocks('<!-- wp:separator -->
					<hr class="wp-block-separator has-alpha-channel-opacity"/>
					<!-- /wp:separator -->
					
					<!-- wp:gatherpress/event-date /-->
					
					<!-- wp:gatherpress/venue /-->
					
					<!-- wp:separator -->
					<hr class="wp-block-separator has-alpha-channel-opacity"/>
					<!-- /wp:separator -->');
				}, 20 );
				// Needed to show GatherPress block icons.
				add_action( 'embed_head', 'wp_enqueue_scripts', -10 );
				add_action( 'embed_head', function() : void {
					// Fix icon positioning.
					// Override ".dashicon" defaults loaded for oEmbeds.
					echo '<style>.gatherpress-venue__icon .dashicon {top:0;}</style>';
				}, 10 );

				// add_action( 'embed_head', function() : void {
				// 	wp_enqueue_style( 'global-styles' );
				// }, 20 );

				remove_action( 'embed_content_meta', 'print_embed_comments_button' );
				remove_action( 'embed_content_meta', 'print_embed_sharing_button' );
				remove_action( 'embed_footer', 'print_embed_sharing_dialog' );
				add_action( 'embed_content_meta', function () {
					if ( is_404() || ! ( get_comments_number() || comments_open() ) ) {
						return;
					}
					?>
					<div class="wp-embed-comments">
						<a href="<?php comments_link(); ?>" target="_top">
							<span class="dashicons dashicons-admin-comments"></span>
							<?php
							printf(
								/* translators: %s: Number of comments. */
								_n(
									'%s <span class="screen-reader-text">Approved RSVP</span>',
									'%s <span class="screen-reader-text">Approved RSVPs</span>',
									get_comments_number()
								),
								number_format_i18n( get_comments_number() )
							);
							?>
						</a>
					</div>
					<?php
				}, 9 );
			}
			return $template;
		} );

	}

	/**
	 * Add custom links to the plugin action links in the WordPress plugins list.
	 *
	 * This method adds a 'Settings' link to the plugin's action links in the WordPress plugins list.
	 *
	 * @since 0.27.0
	 *
	 * @param array<string, string> $actions An array of existing action links.
	 *
	 * @return array<string, string> An updated array of action links, including the 'Settings' link.
	 */
	public function filter_plugin_action_links( array $actions ): array {
		$settings = Settings::get_instance();
		$page     = Utility::prefix_key( $settings->get_main_sub_page() );

		return array_merge(
			array(
				'settings' => '<a href="' .
					esc_url(
						add_query_arg( 'page', $page, admin_url( Settings::PARENT_SLUG ) )
					) .
					'">' . esc_html__( 'Settings', 'gatherpress' ) . '</a>',
			),
			$actions
		);
	}

	/**
	 * Activates the GatherPress plugin.
	 *
	 * This method handles the activation of the GatherPress plugin. If the plugin
	 * is being activated network-wide in a multisite installation, it iterates
	 * through each blog in the network and performs necessary setup actions
	 * (creating tables). If not network-wide, it only performs the setup actions
	 * for the current site.
	 *
	 * A network too large to set up in one web request isn't activated from
	 * the browser: the network admin is told to use WP-CLI, and WordPress
	 * doesn't record the activation.
	 *
	 * @since 0.27.0
	 * @since TBD    Sets up every site, not only the first 100, and refuses a network too large for the browser.
	 *
	 * @global wpdb $wpdb WordPress database abstraction object.
	 *
	 * @param bool $network_wide Whether the plugin is being activated network-wide.
	 *
	 * @return void
	 */
	public function activate_gatherpress_plugin( bool $network_wide ): void {
		if ( is_multisite() && $network_wide ) {
			if ( $this->is_too_large_to_activate() ) {
				$command = sprintf(
					'wp plugin activate %s --network',
					dirname( plugin_basename( GATHERPRESS_CORE_FILE ) )
				);

				wp_die(
					wp_kses(
						sprintf(
							/* translators: 1: number of sites, 2: WP-CLI command. */
							__(
								// phpcs:ignore Generic.Files.LineLength.TooLong
								'GatherPress was not activated. Setting up a network of more than %1$s sites takes longer than the browser allows, so activate it with WP-CLI instead: %2$s',
								'gatherpress'
							),
							number_format_i18n( $this->network_activation_site_limit() ),
							'<code>' . esc_html( $command ) . '</code>'
						),
						array( 'code' => array() )
					),
					esc_html__( 'GatherPress was not activated', 'gatherpress' ),
					array(
						'back_link' => true,
						'response'  => 200,
					)
				);
			}

			// Get all sites in the network and activate plugin on each one.
			$site_ids = get_sites(
				array(
					'fields'     => 'ids',
					'number'     => 0, // All sites. The default stops at 100.
					'network_id' => get_current_site()->id,
				)
			);

			foreach ( array_values( $site_ids ) as $index => $site_id ) {
				switch_to_blog( $site_id );
				$this->create_tables();
				restore_current_blog();

				// Each site's options stay in memory otherwise, which adds up over thousands of sites from WP-CLI.
				if ( 0 === ( $index + 1 ) % 100 && wp_cache_supports( 'flush_runtime' ) ) {
					wp_cache_flush_runtime();
				}
			}
		} else {
			$this->create_tables();
		}
	}

	/**
	 * Deactivate the GatherPress plugin.
	 *
	 * This method is called when deactivating the GatherPress plugin. It flushes the rewrite rules to ensure
	 * proper functionality.
	 *
	 * @since 0.27.0
	 *
	 * @return void
	 */
	public function deactivate_gatherpress_plugin(): void {
		flush_rewrite_rules();
	}

	/**
	 * Check if plugin version has changed and flush rewrite rules if needed.
	 *
	 * This method runs on admin_init to detect plugin updates. When the stored
	 * version differs from the current version, it schedules a rewrite rules flush
	 * to ensure any changes to rewrite rules take effect automatically.
	 *
	 * @since 0.33.1
	 *
	 * @return void
	 */
	public function check_plugin_version(): void {
		if ( ! defined( 'GATHERPRESS_VERSION' ) ) {
			return; // @codeCoverageIgnore
		}

		$stored_version  = get_option( 'gatherpress_version', '' );
		$current_version = GATHERPRESS_VERSION;

		if ( $stored_version !== $current_version ) {
			// Ensure per-blog tables exist — covers multisite cases where a
			// subsite's table was never created (e.g. site created before
			// plugin activation, or an `on_site_create` race). dbDelta is
			// idempotent so re-running here is safe.
			//
			// Note: create_tables() also re-adds the online-event term and
			// schedules a rewrite flush. Those side effects are intentional on
			// a version change — don't split the self-heal out without
			// accounting for them.
			$this->create_tables();
			$this->schedule_rewrite_flush();
			// A new version can write calendars differently, so calendar apps
			// should not keep a copy the old one made.
			Calendar_Cache::get_instance()->mark_changed();
			update_option( 'gatherpress_version', $current_version );
		}
	}

	/**
	 * Schedule rewrite rules flush by deleting the core rewrite_rules option.
	 *
	 * WordPress will automatically regenerate rewrite rules on the next request
	 * when the rewrite_rules option is missing. This is more efficient than
	 * calling flush_rewrite_rules() directly and removes the need for a custom
	 * flag option.
	 *
	 * @since 0.33.0
	 *
	 * @return void
	 */
	private function schedule_rewrite_flush(): void {
		delete_option( 'rewrite_rules' );
	}

	/**
	 * Adds a privacy policy statement.
	 *
	 * Every plugin that collects, uses, or stores user data,
	 * or passes it to an external source or third party,
	 * should add a section of suggested text to the privacy policy postbox.
	 *
	 * This is best done with wp_add_privacy_policy_content( $plugin_name, $policy_text ).
	 * This will allow site administrators to pull that information into their site’s privacy policy.
	 *
	 * The HTML contents of the $content supports use of a specialized .privacy-policy-tutorial CSS class
	 * which can be used to provide supplemental information.
	 * Any content contained within HTML elements that have the .privacy-policy-tutorial CSS class applied
	 * will be omitted from the clipboard when the section content is copied.
	 *
	 * @see https://developer.wordpress.org/plugins/privacy/suggesting-text-for-the-site-privacy-policy/
	 *
	 * @since 0.33.0
	 *
	 * @return void
	 */
	public function add_privacy_policy_content(): void {
		$content = '<h2>' .
			__( 'Inform your viewers about GatherPress\' use of OpenStreetMap services.', 'gatherpress' ) .
			'</h2>'
				. '<p><strong class="privacy-policy-tutorial">' . __( 'Suggested Text:', 'gatherpress' ) . '</strong> '
				. __(
					'When viewing maps on event or venue pages, your IP address and certain technical information (such as browser type and referrer URL) are transmitted to the OpenStreetMap Foundation, which operates the map service. ', // phpcs:ignore Generic.Files.LineLength.TooLong
					'gatherpress'
				)
				. sprintf(
					// translators: %1$s: privacy policy URL of the OpenStreetMap foundation.
					__(
						'This data is processed according to their <a href="%1$s" target="_blank">privacy policy</a>. ',
						'gatherpress'
					),
					'https://osmfoundation.org/wiki/Privacy_Policy'
				)
				. sprintf(
					// translators: %1$s: privacy policy URL of the OpenStreetMap foundation.
					__(
						'For more information about what data OpenStreetMap collects and how it is used, please refer to their <a href="%1$s" target="_blank">privacy documents</a>.', // phpcs:ignore Generic.Files.LineLength.TooLong
						'gatherpress'
					),
					'https://osmfoundation.org/wiki/Privacy_Policy'
				)
				. '</p>';

		wp_add_privacy_policy_content( 'GatherPress', wp_kses_post( wpautop( $content, false ) ) );
	}

	/**
	 * Add GatherPress-specific body classes to the existing body classes.
	 *
	 * This method appends custom body classes, such as 'gatherpress-enabled' and
	 * 'gatherpress-theme-{theme-name}', to the array of existing body classes.
	 *
	 * @since 0.27.0
	 *
	 * @param string[] $classes Existing body classes.
	 *
	 * @return string[] An updated array of body classes.
	 */
	public function add_gatherpress_body_classes( array $classes ): array {
		$classes[] = 'gatherpress-enabled';
		$classes[] = sprintf( 'gatherpress-theme-%s', esc_attr( get_stylesheet() ) );

		return $classes;
	}

	/**
	 * Register GatherPress block category.
	 *
	 * This method registers the GatherPress block category and adds it to the array
	 * of registered block categories.
	 *
	 * @since 0.27.0
	 *
	 * @param array<int, array<string, string|null>> $block_categories Array of registered block categories.
	 *
	 * @return array<int, array<string, string|null>> An updated array of block categories.
	 */
	public function register_gatherpress_block_category( array $block_categories ): array {
		$category = array(
			'slug'  => 'gatherpress',
			'title' => __( 'GatherPress', 'gatherpress' ),
			'icon'  => 'nametag',
		);

		array_unshift( $block_categories, $category );

		return $block_categories;
	}

	/**
	 * Add the 'Online event' term to the venue taxonomy.
	 *
	 * This method adds the 'Online event' term to the venue taxonomy if it does not exist,
	 * or updates it if it already exists. This term is used to categorize online events.
	 *
	 * @since 0.27.0
	 *
	 * @return void
	 */
	public function add_online_event_term(): void {
		Venue\Setup::get_instance()->register_taxonomy();

		$term_name = __( 'Online event', 'gatherpress' );
		$term_slug = Venue\Setup::ONLINE_EVENT_TERM_SLUG;

		// Ensure the online-event term exists in each registered venue taxonomy.
		foreach ( get_post_types_by_support( Venue::SUPPORT ) as $venue_post_type ) {
			$taxonomy = Venue\Setup::get_instance()->get_taxonomy( $venue_post_type );
			$term     = term_exists( $term_slug, $taxonomy );

			// Only a taxonomy-scoped hit comes back as the `term_id` array; anything else means there is
			// nothing to update in this taxonomy yet.
			if ( is_array( $term ) ) {
				wp_update_term(
					intval( $term['term_id'] ),
					$taxonomy,
					array(
						'name' => $term_name,
						'slug' => $term_slug,
					),
				);
			} else {
				wp_insert_term(
					$term_name,
					$taxonomy,
					array(
						'slug' => $term_slug,
					)
				);
			}
		}
	}

	/**
	 * Handles actions to be taken when a new site is created in a multisite network.
	 *
	 * This function checks if the 'gatherpress' plugin is active across the network.
	 * If it is, it switches to the new site, calls the `create_table()` function,
	 * and then restores the current blog.
	 *
	 * @since 0.29.1
	 *
	 * @param WP_Site $new_site the newly created site.
	 *
	 * @return void
	 */
	public function on_site_create( WP_Site $new_site ): void {
		// Defensive shim for contexts where wp-admin/includes/plugin.php
		// hasn't been loaded (WP-CLI, REST, early wp_initialize_site paths).
		// Under PHPUnit this file is always loaded, so the branch below is
		// unreachable — the whole block is flagged @codeCoverageIgnore.
		// phpcs:ignore Squiz.Commenting.InlineComment.InvalidEndChar -- PHPUnit annotation must match exactly.
		// @codeCoverageIgnoreStart
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			$plugin_php = ABSPATH . 'wp-admin/includes/plugin.php';

			if ( file_exists( $plugin_php ) ) {
				// @phpstan-ignore requireOnce.fileNotFound
				require_once $plugin_php; // NOSONAR.
			}
		}
		// phpcs:ignore Squiz.Commenting.InlineComment.InvalidEndChar -- PHPUnit annotation must match exactly.
		// @codeCoverageIgnoreEnd

		if ( ! is_plugin_active_for_network( plugin_basename( GATHERPRESS_CORE_FILE ) ) ) {
			return;
		}

		switch_to_blog( intval( $new_site->blog_id ) );
		$this->create_tables();
		restore_current_blog();
	}

	/**
	 * Delete custom tables on site deletion.
	 *
	 * This method is called when a site is deleted, and it allows the plugin to specify
	 * which custom tables associated with the plugin should be deleted. It returns an
	 * updated array of table names to be dropped during site deletion.
	 *
	 * @since 0.27.0
	 * @since TBD   Also drops the occurrence index, RSVP occurrence, RSVP external ID and RSVP count tables.
	 *
	 * @param string[] $tables An array of names of the site tables to be dropped.
	 *
	 * @return string[] An updated array of table names to be deleted during site deletion.
	 */
	public function on_site_delete( array $tables ): array {
		$tables[] = Event::table();
		$tables[] = Occurrence_Index::table();
		$tables[] = Occurrence_Link::table();
		$tables[] = External_Id::table();
		$tables[] = Rsvp_Counts::table();

		return $tables;
	}

	/**
	 * Creates necessary database tables for the GatherPress plugin.
	 *
	 * This method creates the required database tables for storing event and RSVP data.
	 * It constructs SQL queries for creating the tables with appropriate charset and collation,
	 * and then executes these queries using the `dbDelta` function to ensure the tables are created
	 * or updated as necessary. Additionally, it calls methods to add the online event term
	 * and to set a flag for flushing rewrite rules.
	 *
	 * @since 0.27.0
	 * @since TBD   Also creates the occurrence index, RSVP occurrence and RSVP external ID tables.
	 * @since TBD   Has the RSVP counts filled again.
	 *
	 * @global wpdb $wpdb WordPress database abstraction object.
	 * @return void
	 */
	protected function create_tables(): void {
		global $wpdb;

		$sql             = array();
		$charset_collate = $wpdb->get_charset_collate();
		$prefix          = $wpdb->prefix;

		$table = sprintf( Event::TABLE_FORMAT, $prefix );
		$sql[] = "CREATE TABLE {$table} (
					post_id bigint(20) unsigned NOT NULL default '0',
					datetime_start datetime NOT NULL default '0000-00-00 00:00:00',
					datetime_start_gmt datetime NOT NULL default '0000-00-00 00:00:00',
					datetime_end datetime NOT NULL default '0000-00-00 00:00:00',
					datetime_end_gmt datetime NOT NULL default '0000-00-00 00:00:00',
					timezone varchar(255) default NULL,
					PRIMARY KEY  (post_id),
					KEY datetime_start_gmt (datetime_start_gmt),
					KEY datetime_end_gmt (datetime_end_gmt)
				) {$charset_collate};";

		// Loading WordPress core file for dbDelta function, not importing a class.
		require_once ABSPATH . 'wp-admin/includes/upgrade.php'; // NOSONAR.

		dbDelta( $sql );

		Occurrence_Index::get_instance()->create_table();
		Occurrence_Link::get_instance()->create_table();
		External_Id::get_instance()->create_table();
		// RSVPs changed while the plugin was off, or by a version that counted them differently, aren't in the counts.
		Rsvp_Counts::get_instance()->invalidate();
		$this->add_online_event_term();
		$this->schedule_rewrite_flush();
	}

	/**
	 * Checks if the GatherPress Alpha plugin is active and renders an admin notice if not.
	 *
	 * This method verifies whether the GatherPress Alpha plugin is currently active.
	 * If the plugin is not active, it renders an admin notice template to inform the user
	 * that the GatherPress Alpha plugin is required for compatibility and development purposes.
	 *
	 * @since 0.30.0
	 *
	 * @return void
	 */
	public function check_gatherpress_alpha(): void {
		/**
		 * Filters whether GatherPress Alpha is considered active.
		 *
		 * Allows tests to override the constant check.
		 *
		 * @since 0.27.0
		 *
		 * @param bool $is_alpha_active Whether GatherPress Alpha is active.
		 */
		$is_alpha_active = apply_filters( 'gatherpress_is_alpha_active', defined( 'GATHERPRESS_ALPHA_VERSION' ) );
		$screen          = get_current_screen();

		if (
			$is_alpha_active ||
			// Without a screen there is no admin page to attach the notice to.
			null === $screen ||
			filter_var( ! current_user_can( 'install_plugins' ), FILTER_VALIDATE_BOOLEAN ) || (
				! str_contains( $screen->id, 'plugins' ) &&
				! str_contains( $screen->id, 'plugin-install' ) &&
				! str_contains( $screen->id, 'gatherpress' )
			)
		) {
			return;
		}

		wp_admin_notice(
			__(
				// phpcs:ignore Generic.Files.LineLength.TooLong
				'The GatherPress Alpha plugin is not installed or activated. This plugin is currently in heavy development and requires GatherPress Alpha to handle breaking changes. Please <a href="https://github.com/GatherPress/gatherpress-alpha" target="_blank">download and install GatherPress Alpha</a> to ensure compatibility and avoid issues.',
				'gatherpress'
			),
			array(
				'type'        => 'warning',
				'dismissible' => true,
			)
		);
	}

	/**
	 * Protect GatherPress meta from the Custom Fields panel.
	 *
	 * This prevents GatherPress meta fields from appearing in the Custom Fields
	 * metabox in the block editor. When Custom Fields are enabled, WordPress
	 * saves all visible meta values on post save, which can overwrite values
	 * set by the JavaScript editor with stale data. Hiding these fields also
	 * prevents users from editing them in the wrong place.
	 *
	 * @since 0.33.3
	 *
	 * @param bool   $is_protected Whether the meta key is protected.
	 * @param string $meta_key     The meta key being checked.
	 *
	 * @return bool True if the meta key should be protected, false otherwise.
	 */
	public function protect_gatherpress_meta( bool $is_protected, string $meta_key ): bool {
		if ( str_starts_with( $meta_key, 'gatherpress_' ) ) {
			return true;
		}

		return $is_protected;
	}

	/**
	 * Smash tables and add a custom HTTP header to show undying love for the Buffalo Bills.
	 *
	 * ♫ Let’s Go Buffalo! ♫
	 *
	 * @since 0.33.0
	 *
	 * @return void
	 */
	public function smash_table(): void {
		header( 'X-Bills-Mafia: Go Bills!' );
	}

	/**
	 * Whether the network has more sites than a browser activation can set up.
	 *
	 * @since TBD
	 *
	 * @return bool True when the network should be activated with WP-CLI instead.
	 */
	private function is_too_large_to_activate(): bool {
		return get_sites(
			array(
				'count'      => true,
				'network_id' => get_current_site()->id,
			)
		) > $this->network_activation_site_limit();
	}

	/**
	 * The most sites a network activation sets up in this request.
	 *
	 * @since TBD
	 *
	 * @return int The site limit, unlimited from WP-CLI.
	 */
	private function network_activation_site_limit(): int {
		$is_cli = defined( 'WP_CLI' ) && WP_CLI;

		/**
		 * Filters the most sites a network activation sets up from the browser.
		 * Raise it on a host that allows long requests, so a larger network can
		 * be activated from the Plugins screen instead of WP-CLI.
		 *
		 * A network over the limit is not activated, and the network admin is
		 * told to use WP-CLI. WP-CLI has no time limit, so there the limit starts
		 * out unlimited (`PHP_INT_MAX`); change it only when `$is_cli` is false.
		 *
		 * @since TBD
		 *
		 * @param int  $limit  The most sites to set up.
		 * @param bool $is_cli Whether WP-CLI runs the activation.
		 *
		 * @return int The most sites to set up.
		 */
		return (int) apply_filters(
			'gatherpress_network_activation_site_limit',
			$is_cli ? PHP_INT_MAX : self::NETWORK_ACTIVATION_SITE_LIMIT,
			$is_cli
		);
	}
}
