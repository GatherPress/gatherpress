<?php
/**
 * Class handles unit tests for GatherPress\Core\Utility.
 *
 * @package GatherPress\Core
 * @since 0.27.0
 */

namespace GatherPress\Tests\Core;

use ErrorException;
use GatherPress\Core\Utility;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility as PMC_Utility;

/**
 * Class Test_Utility.
 *
 * @coversDefaultClass \GatherPress\Core\Utility
 */
class Test_Utility extends Base {

	/**
	 * Coverage for render_template method.
	 *
	 * @covers ::render_template
	 *
	 * @throws ErrorException Throws exception if callback to buffer_and_return is not callable.
	 * @return void
	 */
	public function test_render_template(): void {
		$this->assertEmpty( Utility::render_template( '' ) );

		$description   = 'This is a template for testing.';
		$template_path = GATHERPRESS_CORE_PATH . '/test/integration/php/assets/templates/test-template.php';
		$template      = Utility::render_template( $template_path, array( 'description' => $description ) );
		$this->assertStringContainsString( $description, $template );

		$template = PMC_Utility::buffer_and_return(
			array( Utility::class, 'render_template' ),
			array(
				$template_path,
				array( 'description' => $description ),
				false,
			),
		);
		$this->assertEmpty( $template );

		$template = PMC_Utility::buffer_and_return(
			array( Utility::class, 'render_template' ),
			array(
				$template_path,
				array( 'description' => $description ),
				true,
			),
		);
		$this->assertStringContainsString( $description, $template );
	}

	/**
	 * Coverage for locate_template — resolves a theme override placed in the
	 * registered stylesheet directory.
	 *
	 * @covers ::locate_template
	 *
	 * @return void
	 */
	public function test_locate_template_resolves_theme_override(): void {
		$file_name = 'gatherpress_locate-test-' . wp_generate_password( 6, false, false ) . '.php';
		$tmp_dir   = sys_get_temp_dir() . '/gatherpress-test-theme-' . wp_generate_password( 6, false, false );

		wp_mkdir_p( $tmp_dir );
		$theme_path = trailingslashit( $tmp_dir ) . $file_name;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Tmp scratch dir under sys_get_temp_dir().
		file_put_contents( $theme_path, "<?php // Test stub.\n" );

		$override = static function () use ( $tmp_dir ) {
			return $tmp_dir;
		};
		add_filter( 'stylesheet_directory', $override );
		add_filter( 'template_directory', $override );

		try {
			$this->assertSame(
				$theme_path,
				Utility::locate_template( $file_name, '/nonexistent/plugin/templates' ),
				'locate_template should return the theme override when locate_template() resolves it.'
			);
		} finally {
			remove_filter( 'stylesheet_directory', $override );
			remove_filter( 'template_directory', $override );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Tmp scratch dir.
			unlink( $theme_path );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Tmp scratch dir.
			rmdir( $tmp_dir );
		}
	}

	/**
	 * Coverage for locate_template — falls back to the plugin directory when
	 * the theme has no override. Strips the `gatherpress_` prefix from the
	 * passed file name before checking disk.
	 *
	 * @covers ::locate_template
	 *
	 * @return void
	 */
	public function test_locate_template_resolves_plugin_fallback(): void {
		$expected = sprintf( '%s/includes/templates/calendar/external/ical-download.php', GATHERPRESS_CORE_PATH );

		$this->assertSame(
			$expected,
			Utility::locate_template(
				'gatherpress_ical-download.php',
				sprintf( '%s/includes/templates/calendar/external', GATHERPRESS_CORE_PATH )
			),
			'locate_template should return the bundled plugin template and strip the gatherpress_ prefix.'
		);
	}

	/**
	 * Coverage for locate_template — resolves an exact (already-unprefixed)
	 * filename inside the supplied plugin directory without touching the
	 * prefix-strip fallback.
	 *
	 * @covers ::locate_template
	 *
	 * @return void
	 */
	public function test_locate_template_resolves_exact_plugin_filename(): void {
		$tmp_template = wp_tempnam( 'gatherpress-locate-exact' );
		$dir_path     = dirname( $tmp_template );
		$file_name    = basename( $tmp_template );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Tmp scratch file.
		file_put_contents( $tmp_template, "<?php // Test stub.\n" );

		try {
			$this->assertSame(
				$tmp_template,
				Utility::locate_template( $file_name, $dir_path ),
				'locate_template should resolve an exact plugin filename without the prefix-strip fallback.'
			);
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Tmp scratch file.
			unlink( $tmp_template );
		}
	}

	/**
	 * Coverage for locate_template — returns an empty string when neither the
	 * theme nor the supplied plugin directory has the file.
	 *
	 * @covers ::locate_template
	 *
	 * @return void
	 */
	public function test_locate_template_returns_empty_when_missing(): void {
		$this->assertSame(
			'',
			Utility::locate_template( 'definitely-missing.php', '/nonexistent/plugin/templates' ),
			'locate_template should return an empty string when nothing resolves.'
		);
	}

	/**
	 * Coverage for locate_template — returns an empty string when the theme
	 * has no override and the caller omits the fallback directory.
	 *
	 * @covers ::locate_template
	 *
	 * @return void
	 */
	public function test_locate_template_without_fallback_dir_returns_empty(): void {
		$this->assertSame(
			'',
			Utility::locate_template( 'definitely-missing.php' ),
			'locate_template should return an empty string when no fallback dir is supplied and no theme override.'
		);
	}

	/**
	 * Coverage for resolve_fallback_template_path — returns the file at its
	 * supplied name when it exists on disk.
	 *
	 * @covers ::resolve_fallback_template_path
	 *
	 * @return void
	 */
	public function test_resolve_fallback_template_path_exact_match(): void {
		$tmp_template = wp_tempnam( 'gatherpress-resolve-exact' );
		$dir_path     = dirname( $tmp_template );
		$file_name    = basename( $tmp_template );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Tmp scratch file.
		file_put_contents( $tmp_template, "<?php // Test stub.\n" );

		try {
			$this->assertSame(
				$tmp_template,
				PMC_Utility::invoke_hidden_method(
					new Utility(),
					'resolve_fallback_template_path',
					array( $dir_path, $file_name )
				),
				'resolve_fallback_template_path should return the file at the supplied name when it exists.'
			);
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Tmp scratch file.
			unlink( $tmp_template );
		}
	}

	/**
	 * Coverage for resolve_fallback_template_path — falls back to the
	 * unprefixed file name when the prefixed name does not exist on disk.
	 *
	 * @covers ::resolve_fallback_template_path
	 *
	 * @return void
	 */
	public function test_resolve_fallback_template_path_strips_prefix(): void {
		$fallback_dir = sprintf( '%s/includes/templates/calendar/external', GATHERPRESS_CORE_PATH );
		$expected     = sprintf( '%s/ical-download.php', $fallback_dir );

		$this->assertSame(
			$expected,
			PMC_Utility::invoke_hidden_method(
				new Utility(),
				'resolve_fallback_template_path',
				array( $fallback_dir, 'gatherpress_ical-download.php' )
			),
			'resolve_fallback_template_path should fall back to the unprefixed name when the prefixed name is absent.'
		);
	}

	/**
	 * Coverage for resolve_fallback_template_path — returns an empty string
	 * when neither the prefixed nor the unprefixed name resolves to a file.
	 *
	 * @covers ::resolve_fallback_template_path
	 *
	 * @return void
	 */
	public function test_resolve_fallback_template_path_returns_empty_when_missing(): void {
		$this->assertSame(
			'',
			PMC_Utility::invoke_hidden_method(
				new Utility(),
				'resolve_fallback_template_path',
				array( '/nonexistent/fallback/templates', 'definitely-missing.php' )
			),
			'resolve_fallback_template_path should return an empty string when neither variant exists.'
		);
	}

	/**
	 * Coverage for locate_template — the `gatherpress_template_path` filter
	 * receives the resolved path along with the file name and fallback dir,
	 * and the filter's return value wins over the default resolution.
	 *
	 * @covers ::locate_template
	 *
	 * @return void
	 */
	public function test_locate_template_filter_overrides_resolved_path(): void {
		$captured = array();
		$callback = static function ( $resolved, $file_name, $fallback_dir ) use ( &$captured ) {
			$captured['resolved']     = $resolved;
			$captured['file_name']    = $file_name;
			$captured['fallback_dir'] = $fallback_dir;

			return '/filter/overrode/this.php';
		};

		add_filter( 'gatherpress_template_path', $callback, 10, 3 );

		try {
			$this->assertSame(
				'/filter/overrode/this.php',
				Utility::locate_template( 'definitely-missing.php', '/nonexistent/fallback/templates' ),
				'The gatherpress_template_path filter return value should win over the default resolution.'
			);
			$this->assertSame(
				'',
				$captured['resolved'],
				'Filter should receive the unresolved empty string.'
			);
			$this->assertSame(
				'definitely-missing.php',
				$captured['file_name'],
				'Filter should receive the requested file name.'
			);
			$this->assertSame(
				'/nonexistent/fallback/templates',
				$captured['fallback_dir'],
				'Filter should receive the supplied fallback dir.'
			);
		} finally {
			remove_filter( 'gatherpress_template_path', $callback, 10 );
		}
	}

	/**
	 * Coverage for prefix_key method.
	 *
	 * @covers ::prefix_key
	 *
	 * @return void
	 */
	public function test_prefix_key(): void {
		$this->assertSame(
			'gatherpress_unittest',
			Utility::prefix_key( 'unittest' ),
			'Assert failed that gatherpress_ prefix is applied.'
		);
		$this->assertSame(
			'gatherpress_unittest',
			Utility::prefix_key( 'gatherpress_unittest' ),
			'Assert failed that gatherpress_ prefix is not reapplied if it exists already.'
		);
	}

	/**
	 * Coverage for unprefix_key method.
	 *
	 * @covers ::unprefix_key
	 *
	 * @return void
	 */
	public function test_unprefix_key() {
		$this->assertSame( 'unittest', Utility::unprefix_key( 'gatherpress_unittest' ) );
	}

	/**
	 * `Utility::post_type_label()` reads a single label off a registered
	 * post type so admin UI strings reflect whatever a site builder
	 * filtered the labels to (#1612).
	 *
	 * @covers ::post_type_label
	 *
	 * @return void
	 */
	public function test_post_type_label_returns_registered_label(): void {
		register_post_type(
			'shindig',
			array(
				'public' => false,
				'labels' => array(
					'name'          => 'Shindigs',
					'singular_name' => 'Shindig',
					'add_new_item'  => 'Add New Shindig',
				),
			)
		);

		$this->assertSame( 'Shindigs', Utility::post_type_label( 'name', 'shindig' ) );
		$this->assertSame( 'Shindig', Utility::post_type_label( 'singular_name', 'shindig' ) );
		$this->assertSame( 'Add New Shindig', Utility::post_type_label( 'add_new_item', 'shindig' ) );

		unregister_post_type( 'shindig' );
	}

	/**
	 * `Utility::post_type_label()` returns an empty string for an
	 * unregistered post type rather than warning. Lets call sites fall
	 * back gracefully when the post type isn't (or isn't yet)
	 * registered.
	 *
	 * @covers ::post_type_label
	 *
	 * @return void
	 */
	public function test_post_type_label_unregistered_post_type_returns_empty_string(): void {
		$this->assertSame( '', Utility::post_type_label( 'name', 'definitely_not_a_post_type' ) );
	}

	/**
	 * `Utility::post_type_label()` returns an empty string when the
	 * label key isn't set on the post type, instead of triggering a
	 * notice on the missing dynamic property.
	 *
	 * @covers ::post_type_label
	 *
	 * @return void
	 */
	public function test_post_type_label_missing_key_returns_empty_string(): void {
		register_post_type(
			'shindig',
			array(
				'public' => false,
				'labels' => array(
					'name' => 'Shindigs',
				),
			)
		);

		$this->assertSame( '', Utility::post_type_label( 'no_such_label_key', 'shindig' ) );

		unregister_post_type( 'shindig' );
	}

	/**
	 * `Utility::taxonomy_label()` reads a single label off a registered
	 * taxonomy so admin UI strings reflect whatever a site builder
	 * filtered the labels to (#1612).
	 *
	 * @covers ::taxonomy_label
	 *
	 * @return void
	 */
	public function test_taxonomy_label_returns_registered_label(): void {
		register_taxonomy(
			'shindig_type',
			'post',
			array(
				'public' => false,
				'labels' => array(
					'name'          => 'Shindig Types',
					'singular_name' => 'Shindig Type',
					'add_new_item'  => 'Add New Shindig Type',
				),
			)
		);

		$this->assertSame( 'Shindig Types', Utility::taxonomy_label( 'name', 'shindig_type' ) );
		$this->assertSame( 'Shindig Type', Utility::taxonomy_label( 'singular_name', 'shindig_type' ) );
		$this->assertSame( 'Add New Shindig Type', Utility::taxonomy_label( 'add_new_item', 'shindig_type' ) );

		unregister_taxonomy( 'shindig_type' );
	}

	/**
	 * `Utility::taxonomy_label()` returns an empty string for an
	 * unregistered taxonomy rather than warning. Lets call sites fall
	 * back gracefully when the taxonomy isn't (or isn't yet)
	 * registered.
	 *
	 * @covers ::taxonomy_label
	 *
	 * @return void
	 */
	public function test_taxonomy_label_unregistered_taxonomy_returns_empty_string(): void {
		$this->assertSame( '', Utility::taxonomy_label( 'name', 'definitely_not_a_taxonomy' ) );
	}

	/**
	 * `Utility::taxonomy_label()` returns an empty string when the
	 * label key isn't set on the taxonomy, instead of triggering a
	 * notice on the missing dynamic property.
	 *
	 * @covers ::taxonomy_label
	 *
	 * @return void
	 */
	public function test_taxonomy_label_missing_key_returns_empty_string(): void {
		register_taxonomy(
			'shindig_type',
			'post',
			array(
				'public' => false,
				'labels' => array(
					'name' => 'Shindig Types',
				),
			)
		);

		$this->assertSame( '', Utility::taxonomy_label( 'no_such_label_key', 'shindig_type' ) );
	}

	/**
	 * Coverage for snake_to_camel method.
	 *
	 * @covers ::snake_to_camel
	 *
	 * @return void
	 */
	public function test_snake_to_camel(): void {
		$this->assertSame( 'dateFormat', Utility::snake_to_camel( 'date_format' ) );
		$this->assertSame( 'enableAnonymousRsvp', Utility::snake_to_camel( 'enable_anonymous_rsvp' ) );
		$this->assertSame( 'useEventDateForPublish', Utility::snake_to_camel( 'use_event_date_for_publish' ) );
		$this->assertSame( 'simple', Utility::snake_to_camel( 'simple' ) );
	}

	/**
	 * Coverage for can_edit_post_meta — per-post auth callback shared by every
	 * editor-writable post meta GatherPress registers.
	 *
	 * Routes through `user_can( $user_id, 'edit_post', $object_id )` so the
	 * permission model matches what WP applies to the post itself: Editors
	 * (via `edit_others_posts`) can edit anyone's meta, Authors only their
	 * own posts, Subscribers and logged-out users are denied.
	 *
	 * @covers ::can_edit_post_meta
	 *
	 * @return void
	 */
	public function test_can_edit_post_meta(): void {
		$author_one_id = $this->factory->user->create( array( 'role' => 'author' ) );
		$author_two_id = $this->factory->user->create( array( 'role' => 'author' ) );
		$editor_id     = $this->factory->user->create( array( 'role' => 'editor' ) );
		$subscriber_id = $this->factory->user->create( array( 'role' => 'subscriber' ) );

		$post_id = $this->factory->post->create(
			array(
				'post_type'   => 'post',
				'post_author' => $author_one_id,
				'post_status' => 'publish',
			)
		);

		$this->assertTrue(
			Utility::can_edit_post_meta( false, 'any_meta_key', $post_id, $author_one_id ),
			'The post author should be able to edit their own post meta.'
		);
		$this->assertFalse(
			Utility::can_edit_post_meta( false, 'any_meta_key', $post_id, $author_two_id ),
			'A different author should not be able to edit a post they do not own.'
		);
		$this->assertTrue(
			Utility::can_edit_post_meta( false, 'any_meta_key', $post_id, $editor_id ),
			'An editor should be able to edit any post meta via edit_others_posts.'
		);
		$this->assertFalse(
			Utility::can_edit_post_meta( false, 'any_meta_key', $post_id, $subscriber_id ),
			'A subscriber should not be able to edit any post meta.'
		);
		$this->assertFalse(
			Utility::can_edit_post_meta( false, 'any_meta_key', $post_id, 0 ),
			'A logged-out user (user_id 0) should not be able to edit any post meta.'
		);
	}

	/**
	 * Coverage for timezone_choices method.
	 *
	 * @covers ::timezone_choices
	 *
	 * @return void
	 */
	public function test_timezone_choices(): void {
		$timezones = Utility::timezone_choices();
		$keys      = array(
			'Africa',
			'America',
			'Antarctica',
			'Arctic',
			'Asia',
			'Atlantic',
			'Australia',
			'Europe',
			'Indian',
			'UTC',
			'Manual Offsets',
		);

		$this->assertIsArray( $timezones );

		foreach ( $keys as $key ) {
			$this->assertArrayHasKey( $key, $timezones );
			$this->assertIsArray( $timezones[ $key ] );
		}
	}

	/**
	 * Regression: option values must be raw timezone identifiers, never markup.
	 *
	 * WordPress's `wp_timezone_choice()` markup has shifted across releases —
	 * recent versions added a `dir="auto"` attribute on `<optgroup>` and
	 * `<option>` tags. A greedy `.+` capture in the parser used to pull that
	 * trailing attribute into the option value, so the saved timezone never
	 * matched any option in the editor's select and the dropdown silently
	 * fell back to the first item. This bug has shipped twice; lock it down
	 * with assertions that catch any HTML markup leaking into either group
	 * keys or option values, regardless of which WP version emitted them.
	 *
	 * @since 0.34.0
	 *
	 * @covers ::timezone_choices
	 *
	 * @return void
	 */
	public function test_timezone_choices_keys_and_values_have_no_html_leakage(): void {
		$timezones = Utility::timezone_choices();

		$this->assertNotEmpty(
			$timezones,
			'timezone_choices() should return at least one group.'
		);

		// Tokens that should never appear in a group label or option value /
		// label — any presence indicates HTML markup leaked through the
		// parser. Mapped to a short noun phrase that completes the
		// assertion failure message ("Group label \"...\" contains <reason>").
		$forbidden = array(
			'"'    => 'a quote',
			'<'    => 'a tag character',
			'>'    => 'a tag character',
			'dir=' => 'a `dir=` attribute',
		);

		foreach ( $timezones as $group_label => $options ) {
			foreach ( $forbidden as $needle => $reason ) {
				$this->assertStringNotContainsString(
					$needle,
					$group_label,
					sprintf( 'Group label "%s" contains %s.', $group_label, $reason )
				);
			}

			$this->assertIsArray( $options );

			foreach ( $options as $value => $label ) {
				$value_string = (string) $value;
				foreach ( $forbidden as $needle => $reason ) {
					$this->assertStringNotContainsString(
						$needle,
						$value_string,
						sprintf( 'Option value "%s" contains %s.', $value_string, $reason )
					);
				}

				$label_string = (string) $label;
				foreach ( array( '<', '>' ) as $needle ) {
					$this->assertStringNotContainsString(
						$needle,
						$label_string,
						sprintf( 'Option label "%s" contains a tag character.', $label_string )
					);
				}
			}
		}
	}

	/**
	 * Regression: well-known timezone identifiers must round-trip as exact keys.
	 *
	 * If the parser corrupts option `value` attributes, common identifiers
	 * like `America/New_York` or `UTC` will not appear as exact keys in their
	 * groups — instead the keys carry trailing markup like
	 * `America/New_York" dir="auto`. Asserting that a few canonical
	 * identifiers exist as exact keys is a tight check that catches this
	 * class of regression early.
	 *
	 * @since 0.34.0
	 *
	 * @covers ::timezone_choices
	 *
	 * @return void
	 */
	public function test_timezone_choices_exposes_canonical_identifiers_as_exact_keys(): void {
		$timezones = Utility::timezone_choices();

		$this->assertArrayHasKey( 'America', $timezones );
		$this->assertArrayHasKey( 'America/New_York', $timezones['America'] );

		$this->assertArrayHasKey( 'Europe', $timezones );
		$this->assertArrayHasKey( 'Europe/Berlin', $timezones['Europe'] );

		$this->assertArrayHasKey( 'UTC', $timezones );
		$this->assertArrayHasKey( 'UTC', $timezones['UTC'] );
	}

	/**
	 * Data provider for maybe_convert_utc_offset test.
	 *
	 * @return array
	 */
	public function data_maybe_convert_utc_offset(): array {
		return array(
			array(
				'America/New_York',
				'America/New_York',
			),
			array(
				'UTC',
				'UTC',
			),
			array(
				'UTC+9.5',
				'+09:30',
			),
			array(
				'UTC-7.25',
				'-07:15',
			),
			array(
				'UTC-5.75',
				'-05:45',
			),
			array(
				'UTC+1',
				'+01:00',
			),
		);
	}

	/**
	 * Coverage for maybe_convert_utc_offset method.
	 *
	 * @dataProvider data_maybe_convert_utc_offset
	 *
	 * @covers ::maybe_convert_utc_offset
	 *
	 * @param string $input   Value to pass to method.
	 * @param string $expects Expected response.
	 *
	 * @return void
	 */
	public function test_maybe_convert_utc_offset( $input, $expects ): void {
		$this->assertSame(
			$expects,
			Utility::maybe_convert_utc_offset( $input ),
			'Failed to assert that conversion matches.'
		);
	}

	/**
	 * Coverage for list_timezone_and_utc_offsets method.
	 *
	 * @covers ::list_timezone_and_utc_offsets
	 *
	 * @return void
	 */
	public function test_list_timezone_and_utc_offsets(): void {
		$list      = Utility::list_timezone_and_utc_offsets();
		$timezones = array(
			'America/Belem',
			'Asia/Chita',
			'Europe/Vilnius',
			'UTC',
			'-12:00',
			'-00:30',
			'+09:30',
			'+13:45',
		);
		foreach ( $timezones as $timezone ) {
			$this->assertContains( $timezone, $list, 'Failed to assert timezone is in list.' );
		}
	}

	/**
	 * Data provider for get_system_timezone test.
	 *
	 * @return array
	 */
	public function data_get_system_timezone(): array {
		return array(
			// No gmt_offset and no timezone_string → defaults to UTC.
			array(
				false,
				false,
				'UTC',
			),
			// Whole positive offset.
			array(
				5,
				false,
				'+05:00',
			),
			// Whole negative offset.
			array(
				-4,
				false,
				'-04:00',
			),
			// Fractional offset (e.g. India).
			array(
				5.5,
				false,
				'+05:30',
			),
			// IANA passthrough.
			array(
				false,
				'Europe/London',
				'Europe/London',
			),
			// Etc/GMT is stripped; falls back to gmt_offset.
			array(
				-3,
				'Etc/GMT+3',
				'-03:00',
			),
		);
	}

	/**
	 * Data provider for test_offset_to_timezone_string.
	 *
	 * @since 0.34.0
	 *
	 * @return array
	 */
	public function data_offset_to_timezone_string(): array {
		return array(
			'zero returns UTC'                  => array( 0.0, 'UTC' ),
			'positive whole hour'               => array( 5.0, '+05:00' ),
			'negative whole hour'               => array( -8.0, '-08:00' ),
			'positive half hour (India)'        => array( 5.5, '+05:30' ),
			'negative half hour (Newfoundland)' => array( -3.5, '-03:30' ),
			'positive quarter hour (Kathmandu)' => array( 5.75, '+05:45' ),
		);
	}

	/**
	 * Coverage for offset_to_timezone_string.
	 *
	 * @dataProvider data_offset_to_timezone_string
	 *
	 * @covers ::offset_to_timezone_string
	 *
	 * @param float  $offset   Decimal hour offset from UTC.
	 * @param string $expected Expected DateTimeZone-compatible string.
	 *
	 * @return void
	 */
	public function test_offset_to_timezone_string( float $offset, string $expected ): void {
		$this->assertSame( $expected, Utility::offset_to_timezone_string( $offset ) );
	}

	/**
	 * Data provider for test_normalize_timezone_string.
	 *
	 * @since 0.34.0
	 *
	 * @return array
	 */
	public function data_normalize_timezone_string(): array {
		return array(
			'empty string becomes UTC'           => array( '', 'UTC' ),
			'whitespace-only string becomes UTC' => array( '   ', 'UTC' ),
			'offset +HH:MM passes through'       => array( '+05:30', '+05:30' ),
			'offset -HH:MM passes through'       => array( '-08:00', '-08:00' ),
			'literal UTC passes through'         => array( 'UTC', 'UTC' ),
			'UTC+0 normalizes to UTC'            => array( 'UTC+0', 'UTC' ),
			'UTC-0 normalizes to UTC'            => array( 'UTC-0', 'UTC' ),
			'UTC+5 becomes +05:00'               => array( 'UTC+5', '+05:00' ),
			'UTC-8 becomes -08:00'               => array( 'UTC-8', '-08:00' ),
			'UTC+5.5 becomes +05:30'             => array( 'UTC+5.5', '+05:30' ),
			'UTC+5:30 becomes +05:30'            => array( 'UTC+5:30', '+05:30' ),
			'UTC with zero colon form'           => array( 'UTC+0:00', 'UTC' ),
			'IANA identifier passes through'     => array( 'America/New_York', 'America/New_York' ),
		);
	}

	/**
	 * Coverage for normalize_timezone_string.
	 *
	 * @dataProvider data_normalize_timezone_string
	 *
	 * @covers ::normalize_timezone_string
	 *
	 * @param string $input    Input timezone string.
	 * @param string $expected Expected normalized output.
	 *
	 * @return void
	 */
	public function test_normalize_timezone_string( string $input, string $expected ): void {
		$this->assertSame( $expected, Utility::normalize_timezone_string( $input ) );
	}

	/**
	 * A timezone PHP knows is kept, normalized; one it does not know becomes the site's.
	 *
	 * @covers ::get_known_timezone_string
	 *
	 * @return void
	 */
	public function test_get_known_timezone_string(): void {
		$saved = get_option( 'timezone_string' );

		update_option( 'timezone_string', 'Europe/Paris' );

		$known   = Utility::get_known_timezone_string( 'America/New_York' );
		$offset  = Utility::get_known_timezone_string( 'UTC+5' );
		$unknown = Utility::get_known_timezone_string( 'Mars/Olympus' );

		update_option( 'timezone_string', $saved );

		$this->assertSame( 'America/New_York', $known );
		$this->assertSame( '+05:00', $offset );
		$this->assertSame( 'Europe/Paris', $unknown );
	}

	/**
	 * Coverage for get_system_timezone method.
	 *
	 * @dataProvider data_get_system_timezone
	 *
	 * @covers ::get_system_timezone
	 *
	 * @param int|boolean    $gmt_offset      The GMT offset to simulate getting from WordPress settings for testing.
	 * @param string|boolean $timezone_string The timezone string to simulate getting from WordPress settings
	 *                                        for testing.
	 * @param string         $expects         The expected timezone string result from get_system_timezone.
	 *
	 * @return void
	 */
	public function test_get_system_timezone( $gmt_offset, $timezone_string, $expects ): void {
		$gmt_offset_filter      = add_filter(
			'option_gmt_offset',
			static function () use ( $gmt_offset ) {
				return $gmt_offset;
			}
		);
		$timezone_string_filter = add_filter(
			'option_timezone_string',
			static function () use ( $timezone_string ) {
				return $timezone_string;
			}
		);

		$this->assertSame( $expects, Utility::get_system_timezone() );

		remove_filter( 'option_gmt_offset', $gmt_offset_filter );
		remove_filter( 'option_timezone_string', $timezone_string_filter );
	}

	/**
	 * Coverage for get_login_url.
	 *
	 * @covers ::get_login_url
	 *
	 * @return void
	 */
	public function test_get_login_url(): void {
		$this->assertSame( wp_login_url(), Utility::get_login_url() );

		$post = $this->mock->post()->get();

		$this->assertSame( wp_login_url( get_the_permalink( $post->ID ) ), Utility::get_login_url( $post->ID ) );

		$this->mock->post()->reset();
	}

	/**
	 * Coverage for get_registration_url.
	 *
	 * @covers ::get_registration_url
	 *
	 * @return void
	 */
	public function test_get_registration_url(): void {
		$users_can_register_name    = 'users_can_register';
		$users_can_register_default = get_option( $users_can_register_name );

		update_option( $users_can_register_name, 0 );

		$this->assertEmpty( Utility::get_registration_url() );

		update_option( $users_can_register_name, 1 );

		$this->assertSame( wp_registration_url(), Utility::get_registration_url() );

		$post = $this->mock->post()->get();

		$this->assertSame(
			add_query_arg(
				'redirect',
				get_the_permalink( $post->ID ),
				wp_registration_url()
			),
			Utility::get_registration_url( $post->ID )
		);

		$this->mock->post()->reset();

		update_option( $users_can_register_name, $users_can_register_default );
	}

	/**
	 * Coverage for ensure_user_authentication method.
	 *
	 * @covers ::ensure_user_authentication
	 *
	 * @return void
	 */
	public function test_ensure_user_authentication(): void {
		// Test when no user is determined (anonymous context).
		$user_id = Utility::ensure_user_authentication();

		$this->assertFalse( $user_id, 'Should return false when no user can be determined' );
		$this->assertSame( 0, get_current_user_id(), 'Current user ID should remain 0 for anonymous context' );

		// Test with a logged-in user context.
		$test_user_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $test_user_id );

		// Mock the determine_current_user filter to return our test user.
		add_filter(
			'determine_current_user',
			static function () use ( $test_user_id ) {
				return $test_user_id;
			}
		);

		// The site's own scripts send a real POST.
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$authenticated_user_id     = Utility::ensure_user_authentication();
		unset( $_SERVER['REQUEST_METHOD'] );

		$this->assertSame( $test_user_id, $authenticated_user_id, 'Should return the authenticated user ID' );
		$this->assertSame(
			$test_user_id,
			get_current_user_id(),
			'Current user should be set to the authenticated user'
		);

		// Clean up.
		wp_set_current_user( 0 );
		remove_all_filters( 'determine_current_user' );
	}

	/**
	 * Coverage for ensure_user_authentication leaving a request from another
	 * origin as core resolved it, and restoring the user for the site's own.
	 *
	 * @covers ::ensure_user_authentication
	 *
	 * @return void
	 */
	public function test_ensure_user_authentication_skips_other_origins(): void {
		$user_id     = $this->factory()->user->create();
		$cookie_user = static function () use ( $user_id ): int {
			return $user_id;
		};

		add_filter( 'determine_current_user', $cookie_user, 100 );
		wp_set_current_user( 0 );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['HTTP_ORIGIN']    = 'https://elsewhere.example';
		$other_result              = Utility::ensure_user_authentication();
		$other_user                = get_current_user_id();

		$_SERVER['HTTP_ORIGIN'] = untrailingslashit( home_url() );
		$own_result             = Utility::ensure_user_authentication();
		$own_user               = get_current_user_id();

		unset( $_SERVER['HTTP_ORIGIN'], $_SERVER['REQUEST_METHOD'] );
		remove_filter( 'determine_current_user', $cookie_user, 100 );
		wp_set_current_user( 0 );

		$this->assertFalse( $other_result, 'Failed to assert another origin is not authenticated.' );
		$this->assertSame( 0, $other_user, 'Failed to assert another origin stays logged out.' );
		$this->assertSame( $user_id, $own_result, 'Failed to assert the site\'s origin is authenticated.' );
		$this->assertSame( $user_id, $own_user, 'Failed to assert the site\'s origin gets its user back.' );
	}

	/**
	 * Coverage for ensure_user_authentication on a site served from a
	 * non-default port.
	 *
	 * @covers ::ensure_user_authentication
	 *
	 * @return void
	 */
	public function test_ensure_user_authentication_on_a_non_default_port(): void {
		$user_id     = $this->factory()->user->create();
		$site_url    = static fn(): string => 'https://example.test:8443';
		$cookie_user = static function () use ( $user_id ): int {
			return $user_id;
		};

		add_filter( 'pre_option_home', $site_url );
		add_filter( 'pre_option_siteurl', $site_url );
		add_filter( 'determine_current_user', $cookie_user, 100 );
		wp_set_current_user( 0 );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['HTTP_ORIGIN']    = 'https://example.test';
		$without_port_result       = Utility::ensure_user_authentication();
		$without_port_user         = get_current_user_id();

		$_SERVER['HTTP_ORIGIN'] = 'https://example.test:8443';
		$with_port_result       = Utility::ensure_user_authentication();
		$with_port_user         = get_current_user_id();

		unset( $_SERVER['HTTP_ORIGIN'], $_SERVER['REQUEST_METHOD'] );
		remove_filter( 'pre_option_home', $site_url );
		remove_filter( 'pre_option_siteurl', $site_url );
		remove_filter( 'determine_current_user', $cookie_user, 100 );
		wp_set_current_user( 0 );

		$this->assertFalse( $without_port_result, 'Failed to assert the host without the port is not authenticated.' );
		$this->assertSame( 0, $without_port_user, 'Failed to assert the host without the port stays logged out.' );
		$this->assertSame( $user_id, $with_port_result, 'Failed to assert the origin with the port is authenticated.' );
		$this->assertSame( $user_id, $with_port_user, 'Failed to assert the origin with the port gets its user back.' );
	}

	/**
	 * Coverage for ensure_user_authentication leaving a request that a
	 * `<script>` tag can send as core resolved it.
	 *
	 * A `<script>` tag sends a GET with no `Origin` header, and core lets
	 * `?_method=POST` turn it into a POST route. Only a real POST without
	 * `_jsonp` gets the user back.
	 *
	 * @covers ::ensure_user_authentication
	 *
	 * @return void
	 */
	public function test_ensure_user_authentication_only_for_a_real_post(): void {
		$user_id     = $this->factory()->user->create();
		$cookie_user = static function () use ( $user_id ): int {
			return $user_id;
		};

		add_filter( 'determine_current_user', $cookie_user, 100 );
		wp_set_current_user( 0 );

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$get_result                = Utility::ensure_user_authentication();
		$get_user                  = get_current_user_id();

		unset( $_SERVER['REQUEST_METHOD'] );
		$no_method_result = Utility::ensure_user_authentication();
		$no_method_user   = get_current_user_id();

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->set_url_params( array( '_jsonp' => 'cb' ) );
		$jsonp_result = Utility::ensure_user_authentication();
		$jsonp_user   = get_current_user_id();

		remove_all_filters( 'gatherpress_pre_get_http_input' );
		$_SERVER['HTTP_ORIGIN'] = untrailingslashit( home_url() );
		$post_result            = Utility::ensure_user_authentication();
		$post_user              = get_current_user_id();

		unset( $_SERVER['HTTP_ORIGIN'], $_SERVER['REQUEST_METHOD'] );
		remove_filter( 'determine_current_user', $cookie_user, 100 );
		wp_set_current_user( 0 );

		$this->assertFalse( $get_result, 'Failed to assert a GET is not authenticated.' );
		$this->assertSame( 0, $get_user, 'Failed to assert a GET stays logged out.' );
		$this->assertFalse( $no_method_result, 'Failed to assert a request with no method is not authenticated.' );
		$this->assertSame( 0, $no_method_user, 'Failed to assert a request with no method stays logged out.' );
		$this->assertFalse( $jsonp_result, 'Failed to assert a JSONP request is not authenticated.' );
		$this->assertSame( 0, $jsonp_user, 'Failed to assert a JSONP request stays logged out.' );
		$this->assertSame( $user_id, $post_result, 'Failed to assert the site\'s own POST is authenticated.' );
		$this->assertSame( $user_id, $post_user, 'Failed to assert the site\'s own POST gets its user back.' );
	}

	/**
	 * Coverage for is_same_origin_request.
	 *
	 * @covers ::is_same_origin_request
	 *
	 * @return void
	 */
	public function test_is_same_origin_request(): void {
		$own          = untrailingslashit( home_url() );
		$other_scheme = set_url_scheme( $own, str_starts_with( $own, 'https:' ) ? 'http' : 'https' );

		unset( $_SERVER['HTTP_ORIGIN'] );
		$without_origin = Utility::is_same_origin_request();

		$_SERVER['HTTP_ORIGIN'] = $own;
		$own_origin             = Utility::is_same_origin_request();

		$_SERVER['HTTP_ORIGIN'] = strtoupper( $own );
		$uppercase_origin       = Utility::is_same_origin_request();

		$_SERVER['HTTP_ORIGIN'] = 'https://elsewhere.example';
		$other_origin           = Utility::is_same_origin_request();

		$_SERVER['HTTP_ORIGIN'] = $other_scheme;
		$other_scheme_origin    = Utility::is_same_origin_request();

		$_SERVER['HTTP_ORIGIN'] = 'null';
		$opaque_origin          = Utility::is_same_origin_request();

		unset( $_SERVER['HTTP_ORIGIN'] );

		$this->assertTrue( $without_origin, 'Failed to assert a request without an origin is the site\'s own.' );
		$this->assertTrue( $own_origin, 'Failed to assert the site\'s origin is its own.' );
		$this->assertTrue( $uppercase_origin, 'Failed to assert the origin is compared without regard to case.' );
		$this->assertFalse( $other_origin, 'Failed to assert another origin is not the site\'s own.' );
		$this->assertFalse( $other_scheme_origin, 'Failed to assert another scheme is not the site\'s own.' );
		$this->assertFalse( $opaque_origin, 'Failed to assert an opaque origin is not the site\'s own.' );
	}

	/**
	 * Coverage for is_same_origin_request on a site served from a non-default
	 * port: only the origin with that port is the site's own.
	 *
	 * @covers ::is_same_origin_request
	 *
	 * @return void
	 */
	public function test_is_same_origin_request_on_a_non_default_port(): void {
		$site_url = static fn(): string => 'https://example.test:8443';

		add_filter( 'pre_option_home', $site_url );
		add_filter( 'pre_option_siteurl', $site_url );

		$_SERVER['HTTP_ORIGIN'] = 'https://example.test:8443';
		$with_port              = Utility::is_same_origin_request();

		$_SERVER['HTTP_ORIGIN'] = 'https://example.test';
		$without_port           = Utility::is_same_origin_request();

		$_SERVER['HTTP_ORIGIN'] = 'https://example.test:9443';
		$other_port             = Utility::is_same_origin_request();

		unset( $_SERVER['HTTP_ORIGIN'] );
		remove_filter( 'pre_option_home', $site_url );
		remove_filter( 'pre_option_siteurl', $site_url );

		$this->assertTrue( $with_port, 'Failed to assert the site\'s origin includes its port.' );
		$this->assertFalse( $without_port, 'Failed to assert the same host without the port is another origin.' );
		$this->assertFalse( $other_port, 'Failed to assert the same host on another port is another origin.' );
	}

	/**
	 * Coverage for get_url_origin returning an empty string for a value with
	 * no scheme or host.
	 *
	 * @covers ::get_url_origin
	 *
	 * @return void
	 */
	public function test_get_url_origin_without_a_host(): void {
		foreach ( array( 'null', '/path', '' ) as $url ) {
			$this->assertSame(
				'',
				PMC_Utility::invoke_hidden_static_method( Utility::class, 'get_url_origin', array( $url ) ),
				sprintf( 'Failed to assert %s has no origin.', $url )
			);
		}
	}

	/**
	 * Coverage for get_url_origin normalizing case and default ports.
	 *
	 * @covers ::get_url_origin
	 *
	 * @return void
	 */
	public function test_get_url_origin_normalizes(): void {
		$origins = array(
			'HTTPS://Example.TEST/path'   => 'https://example.test',
			'http://example.test:80'      => 'http://example.test',
			'https://example.test:443/'   => 'https://example.test',
			'https://example.test:8443/a' => 'https://example.test:8443',
			'http://example.test:443'     => 'http://example.test:443',
			'ftp://example.test:21'       => 'ftp://example.test:21',
		);

		foreach ( $origins as $url => $expected ) {
			$this->assertSame(
				$expected,
				PMC_Utility::invoke_hidden_static_method( Utility::class, 'get_url_origin', array( $url ) ),
				sprintf( 'Failed to assert the origin of %s.', $url )
			);
		}
	}

	/**
	 * Data provider for has_css_class test.
	 *
	 * @return array
	 */
	public function data_has_css_class(): array {
		return array(
			// Basic positive cases.
			array(
				'button primary',
				'button',
				true,
				'Should find exact class match',
			),
			array(
				'button primary',
				'primary',
				true,
				'Should find second class',
			),
			array(
				'single-class',
				'single-class',
				true,
				'Should find single class',
			),
			// BEM naming cases that caused the original issue.
			array(
				'gatherpress-modal--type-rsvp-form',
				'gatherpress-modal--type-rsvp-form',
				true,
				'Should find exact BEM class match',
			),
			array(
				'gatherpress-modal--type-rsvp-form other-class',
				'gatherpress-modal--type-rsvp-form',
				true,
				'Should find BEM class in multiple classes',
			),
			array(
				'gatherpress-modal--type-rsvp-form',
				'gatherpress-modal--type-rsvp',
				false,
				'Should NOT match substring of BEM class (original bug)',
			),
			array(
				'gatherpress-modal--type-rsvp other-class',
				'gatherpress-modal--type-rsvp',
				true,
				'Should find exact BEM base class',
			),
			// Negative cases.
			array(
				'button primary',
				'secondary',
				false,
				'Should not find non-existent class',
			),
			array(
				'button-primary',
				'button',
				false,
				'Should not match partial class names',
			),
			array(
				'my-button',
				'button',
				false,
				'Should not match substring',
			),
			// Edge cases.
			array(
				'',
				'button',
				false,
				'Should handle empty class string',
			),
			array(
				'button primary',
				'',
				false,
				'Should handle empty target class',
			),
			array(
				'   button   primary   ',
				'button',
				true,
				'Should handle extra whitespace',
			),
			array(
				"button\tprimary\ntertiary",
				'primary',
				true,
				'Should handle different whitespace characters',
			),
			array(
				'button  primary',
				'primary',
				true,
				'Should handle multiple spaces',
			),
			// Null handling cases.
			array(
				null,
				'button',
				false,
				'Should handle null class string gracefully',
			),
		);
	}

	/**
	 * Coverage for has_css_class method.
	 *
	 * @dataProvider data_has_css_class
	 *
	 * @covers ::has_css_class
	 *
	 * @param string|null $class_string The CSS class string to search in.
	 * @param string      $target_class The specific class to search for.
	 * @param bool        $expected     Expected result.
	 * @param string      $message      Test assertion message.
	 *
	 * @return void
	 */
	public function test_has_css_class(
		?string $class_string,
		string $target_class,
		bool $expected,
		string $message
	): void {
		$this->assertSame(
			$expected,
			Utility::has_css_class( $class_string, $target_class ),
			$message
		);
	}

	/**
	 * A value that is not a string holds no classes.
	 *
	 * A block's `className` attribute can hold any JSON value, so the check
	 * must answer for every type rather than stop at its signature.
	 *
	 * @covers ::has_css_class
	 *
	 * @return void
	 */
	public function test_has_css_class_with_values_that_are_not_strings(): void {
		$values = array(
			'list'   => array( 'gatherpress-target' ),
			'object' => (object) array( 'class' => 'gatherpress-target' ),
			'number' => 42,
			'true'   => true,
			'false'  => false,
			'null'   => null,
		);

		foreach ( $values as $label => $value ) {
			$this->assertFalse(
				Utility::has_css_class( $value, 'gatherpress-target' ),
				sprintf( 'Failed to assert a %s holds no classes.', $label )
			);
		}
	}

	/**
	 * Tests get_http_input method with various sanitizers.
	 *
	 * @since 0.33.0
	 * @covers ::get_http_input
	 *
	 * @return void
	 */
	public function test_get_http_input_with_sanitizers(): void {
		// Set up mock data using pre_ filter.
		$mock_data = array(
			INPUT_POST => array(
				'text_field'     => '  Test Value  ',
				'email_field'    => 'test@example.com',
				'url_field'      => 'https://example.com',
				'textarea_field' => "Target line\nTarget line",
				'key_field'      => 'some-key_123',
				'title_field'    => 'Test Title 123',
				'user_field'     => 'testuser',
				'file_field'     => '/path/to/file.txt',
				'html_field'     => '<strong onclick="alert(1)">Hello</strong>',
			),
			INPUT_GET  => array(
				'page'    => '5',
				'search'  => 'test query',
				'success' => '1',
			),
		);

		// Enable mocking via pre_ filter.
		add_filter(
			'gatherpress_pre_get_http_input',
			static function ( $pre_value, $type, $var_name ) use ( $mock_data ) {
				return $mock_data[ $type ][ $var_name ] ?? null;
			},
			10,
			3
		);

		// Test default sanitization (sanitize_text_field).
		$result = Utility::get_http_input( INPUT_POST, 'text_field' );
		$this->assertEquals( 'Test Value', $result, 'Default sanitization should trim whitespace.' );

		// Test email sanitization.
		$result = Utility::get_http_input( INPUT_POST, 'email_field', 'sanitize_email' );
		$this->assertEquals( 'test@example.com', $result, 'Email should be sanitized.' );

		// Test URL sanitization.
		$result = Utility::get_http_input( INPUT_POST, 'url_field', 'sanitize_url' );
		$this->assertEquals( 'https://example.com', $result, 'URL should be sanitized.' );

		// Test textarea sanitization.
		$result = Utility::get_http_input( INPUT_POST, 'textarea_field', 'sanitize_textarea_field' );
		$this->assertEquals( "Target line\nTarget line", $result, 'Textarea should preserve line breaks.' );

		// Test key sanitization.
		$result = Utility::get_http_input( INPUT_POST, 'key_field', 'sanitize_key' );
		$this->assertEquals( 'some-key_123', $result, 'Key should be sanitized.' );

		// Test title sanitization.
		$result = Utility::get_http_input( INPUT_POST, 'title_field', 'sanitize_title' );
		$this->assertEquals( 'test-title-123', $result, 'Title should be sanitized to slug format.' );

		// Test user sanitization.
		$result = Utility::get_http_input( INPUT_POST, 'user_field', 'sanitize_user' );
		$this->assertEquals( 'testuser', $result, 'Username should be sanitized.' );

		// Test file name sanitization.
		$result = Utility::get_http_input( INPUT_POST, 'file_field', 'sanitize_file_name' );
		$this->assertEquals( 'pathtofile.txt', $result, 'File name should be sanitized.' );

		// Test HTML sanitization with wp_kses_post.
		$result = Utility::get_http_input( INPUT_POST, 'html_field', 'wp_kses_post' );
		$this->assertEquals(
			'<strong>Hello</strong>',
			$result,
			'Event handlers should be removed by wp_kses_post, content preserved.'
		);

		// Test custom sanitization function.
		$result = Utility::get_http_input(
			INPUT_POST,
			'text_field',
			static function ( $value ) {
				return strtoupper( trim( $value ) );
			}
		);
		$this->assertEquals( 'TEST VALUE', $result, 'Custom sanitizer should be applied.' );

		// Test GET parameters.
		$result = Utility::get_http_input( INPUT_GET, 'page', 'absint' );
		$this->assertEquals( '5', $result, 'Page number should be sanitized as absolute integer.' );

		$result = Utility::get_http_input( INPUT_GET, 'search' );
		$this->assertEquals( 'test query', $result, 'Search query should be sanitized with default sanitizer.' );

		// Test non-existent field.
		$result = Utility::get_http_input( INPUT_POST, 'nonexistent' );
		$this->assertEquals( '', $result, 'Non-existent field should return empty string.' );

		// Test with null sanitizer (should use default).
		$result = Utility::get_http_input( INPUT_POST, 'text_field', null );
		$this->assertEquals( 'Test Value', $result, 'Null sanitizer should use default sanitize_text_field.' );

		// Clean up filters.
		remove_all_filters( 'gatherpress_pre_get_http_input' );
	}

	/**
	 * Tests get_http_input method with special characters and encoding.
	 *
	 * @since 0.33.0
	 * @covers ::get_http_input
	 *
	 * @return void
	 */
	public function test_get_http_input_special_characters(): void {
		// Set up mock data with special characters.
		$mock_data = array(
			INPUT_POST => array(
				'quoted_field'  => 'Test with "quotes" and \'apostrophes\'',
				'slashed_field' => 'Test with \\backslashes\\ and /forward/',
				'unicode_field' => 'Test with émojis 🎉 and ünicode',
				'entity_field'  => 'Test &amp; entities &lt;html&gt;',
			),
		);

		add_filter(
			'gatherpress_pre_get_http_input',
			static function ( $pre_value, $type, $var_name ) use ( $mock_data ) {
				return $mock_data[ $type ][ $var_name ] ?? null;
			},
			10,
			3
		);

		// Test handling of quotes.
		$result = Utility::get_http_input( INPUT_POST, 'quoted_field' );
		$this->assertEquals( 'Test with "quotes" and \'apostrophes\'', $result );

		// Backslashes are kept, since filter_input() input was never slashed.
		$result = Utility::get_http_input( INPUT_POST, 'slashed_field' );
		$this->assertEquals( 'Test with \\backslashes\\ and /forward/', $result );

		// Test handling of unicode.
		$result = Utility::get_http_input( INPUT_POST, 'unicode_field' );
		$this->assertEquals( 'Test with émojis 🎉 and ünicode', $result );

		// Test handling of HTML entities.
		$result = Utility::get_http_input( INPUT_POST, 'entity_field' );
		$this->assertEquals( 'Test &amp; entities &lt;html&gt;', $result );

		// Clean up.
		remove_all_filters( 'gatherpress_pre_get_http_input' );
	}

	/**
	 * Tests get_server_input reads, sanitizes and defaults $_SERVER values.
	 *
	 * @since 0.37.2
	 * @covers ::get_server_input
	 *
	 * @return void
	 */
	public function test_get_server_input(): void {
		$saved = $_SERVER;

		$_SERVER['HTTP_SEC_PURPOSE'] = ' prefetch<b> ';
		$_SERVER['HTTP_X_TEST']      = 'It\\\'s';
		$_SERVER['HTTP_X_ARRAY']     = array( 'prefetch' );
		unset( $_SERVER['HTTP_X_MISSING'] );

		try {
			$this->assertSame(
				'prefetch',
				Utility::get_server_input( 'HTTP_SEC_PURPOSE' ),
				'Sanitized as text by default.'
			);
			$this->assertSame(
				'PREFETCH<B>',
				Utility::get_server_input( 'HTTP_SEC_PURPOSE', static fn( $v ) => strtoupper( trim( $v ) ) ),
				'A given sanitizer is used.'
			);
			$this->assertSame( "It's", Utility::get_server_input( 'HTTP_X_TEST' ), 'The value is unslashed.' );
			$this->assertSame(
				'',
				Utility::get_server_input( 'HTTP_X_ARRAY' ),
				'A value that is not a string is empty.'
			);
			$this->assertSame( '', Utility::get_server_input( 'HTTP_X_MISSING' ), 'A missing value is empty.' );
		} finally {
			$_SERVER = $saved;
		}
	}

	/**
	 * Tests get_request_input reads POST first and falls back to GET.
	 *
	 * @since 0.37.0
	 * @covers ::get_request_input
	 *
	 * @return void
	 */
	public function test_get_request_input(): void {
		$this->set_url_params(
			array(
				'both'     => 'from get',
				'get_only' => 'from get',
				'get_dash' => 'get-dash',
			)
		);
		$this->set_post_params(
			array(
				'both'      => 'from post',
				'post_only' => 'from post',
				'post_dash' => 'post-dash',
				'path'      => 'C:\\Users',
			)
		);

		$this->assertSame( 'from post', Utility::get_request_input( 'both' ), 'Failed to assert POST wins.' );
		$this->assertSame( 'from get', Utility::get_request_input( 'get_only' ), 'Failed to assert GET is read.' );
		$this->assertSame( 'from post', Utility::get_request_input( 'post_only' ), 'Failed to assert POST is read.' );
		$this->assertSame( '', Utility::get_request_input( 'missing' ), 'Failed to assert a missing key is empty.' );
		$this->assertSame( 'C:\\Users', Utility::get_request_input( 'path' ), 'Failed to assert backslashes stay.' );

		$sanitizer = static fn( string $value ): string => str_replace( '-', '_', $value );

		$this->assertSame(
			'post_dash',
			Utility::get_request_input( 'post_dash', $sanitizer ),
			'Failed to assert the sanitizer runs on POST.'
		);
		$this->assertSame(
			'get_dash',
			Utility::get_request_input( 'get_dash', $sanitizer ),
			'Failed to assert the sanitizer runs on GET.'
		);
	}

	/**
	 * Tests get_wp_referer method.
	 *
	 * @since 0.33.0
	 * @covers ::get_wp_referer
	 *
	 * @return void
	 */
	public function test_get_wp_referer(): void {
		// Test when referer is available.
		$expected_referer = 'https://example.com/test-page';

		add_filter(
			'gatherpress_pre_get_wp_referer',
			static function () use ( $expected_referer ) {
				return $expected_referer;
			}
		);

		$result = Utility::get_wp_referer();

		$this->assertEquals(
			$expected_referer,
			$result,
			'Should return the mocked referer URL.'
		);

		// Clean up.
		remove_all_filters( 'gatherpress_pre_get_wp_referer' );

		// Test when referer is false.
		add_filter(
			'gatherpress_pre_get_wp_referer',
			static function () {
				return false;
			}
		);

		$result = Utility::get_wp_referer();

		$this->assertFalse(
			$result,
			'Should return false when no referer is available.'
		);

		// Clean up.
		remove_all_filters( 'gatherpress_pre_get_wp_referer' );
	}

	/**
	 * Tests get_wp_referer without filter (normal WordPress behavior).
	 *
	 * @since 0.33.0
	 * @covers ::get_wp_referer
	 *
	 * @return void
	 */
	public function test_get_wp_referer_without_filter(): void {
		// When no pre-filter is applied, it should call wp_get_referer().
		// In test environment, wp_get_referer() typically returns false.
		$result = Utility::get_wp_referer();

		// Should return whatever wp_get_referer() returns (typically false in tests).
		$this->assertFalse(
			$result,
			'Should return false when wp_get_referer has no referer in test environment.'
		);
	}

	/**
	 * Tests safe_exit returns early during unit tests instead of calling exit().
	 *
	 * @since 0.33.0
	 * @covers ::safe_exit
	 *
	 * @return void
	 */
	public function test_safe_exit_in_unit_tests(): void {
		// In unit test environment, safe_exit should return early instead of calling exit().
		// If this test completes, it means safe_exit returned instead of exiting.
		Utility::safe_exit();

		// If we reach this assertion, safe_exit returned successfully.
		$this->assertTrue( true, 'safe_exit should return early during unit tests' );
	}

	/**
	 * Coverage for get_block_names with simple block.
	 *
	 * @covers ::get_block_names
	 *
	 * @return void
	 */
	public function test_get_block_names_simple(): void {
		$blocks = array(
			'blockName' => 'core/paragraph',
		);

		$this->assertSame(
			array( 'core/paragraph' ),
			Utility::get_block_names( $blocks )
		);
	}

	/**
	 * Coverage for get_block_names with nested blocks.
	 *
	 * @covers ::get_block_names
	 *
	 * @return void
	 */
	public function test_get_block_names_nested(): void {
		$blocks = array(
			'blockName'   => 'core/group',
			'innerBlocks' => array(
				array(
					'blockName' => 'core/paragraph',
				),
				array(
					'blockName' => 'gatherpress/event-date',
				),
			),
		);

		$this->assertSame(
			array( 'core/group', 'core/paragraph', 'gatherpress/event-date' ),
			Utility::get_block_names( $blocks )
		);
	}

	/**
	 * Coverage for get_block_names with deeply nested blocks.
	 *
	 * @covers ::get_block_names
	 *
	 * @return void
	 */
	public function test_get_block_names_deeply_nested(): void {
		$blocks = array(
			'blockName'   => 'core/group',
			'innerBlocks' => array(
				array(
					'blockName'   => 'core/columns',
					'innerBlocks' => array(
						array(
							'blockName'   => 'core/column',
							'innerBlocks' => array(
								array(
									'blockName' => 'core/paragraph',
								),
							),
						),
					),
				),
			),
		);

		$this->assertSame(
			array( 'core/group', 'core/columns', 'core/column', 'core/paragraph' ),
			Utility::get_block_names( $blocks )
		);
	}

	/**
	 * Coverage for get_block_names with no blockName.
	 *
	 * @covers ::get_block_names
	 *
	 * @return void
	 */
	public function test_get_block_names_no_blockname(): void {
		$blocks = array(
			'attrs' => array(),
		);

		$this->assertSame(
			array(),
			Utility::get_block_names( $blocks )
		);
	}

	/**
	 * What each character list claims, and what they share.
	 *
	 * The two are not a partition. A timezone is neither a date nor a time,
	 * so both strips drop it: `remove_non_time_format_chars()` because a
	 * zone is not a time, and `remove_time_format_chars()` because an
	 * all-day date is floating and has no zone to name. The characters that
	 * stand for a whole datetime go the same way.
	 *
	 * Between them the two lists account for every character PHP's `date()`
	 * gives a meaning to, so nothing survives both strips by being unknown
	 * to either.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::time_format_chars
	 * @covers ::non_time_format_chars
	 *
	 * @return void
	 */
	public function test_format_char_lists_claim_the_right_characters(): void {
		$time     = Utility::time_format_chars();
		$non_time = Utility::non_time_format_chars();

		$dates = str_split( 'dDjlNSwzWFmMntLoXxYy' );
		$times = str_split( 'aABgGhHisuv' );
		$both  = str_split( 'eIOPpTZcrU' );

		$this->assertSame(
			$dates,
			array_values( array_intersect( $non_time, $dates ) ),
			'Failed to assert the date characters are stripped to leave a time.'
		);
		$this->assertSame(
			array(),
			array_intersect( $time, $dates ),
			'Failed to assert a date character is never stripped from an all-day format.'
		);

		$this->assertSame(
			$times,
			array_values( array_intersect( $time, $times ) ),
			'Failed to assert the time characters are stripped to leave a date.'
		);
		$this->assertSame(
			array(),
			array_intersect( $non_time, $times ),
			'Failed to assert a time character is never stripped to leave a time.'
		);

		$this->assertSame(
			array(),
			array_diff( $both, $time ),
			'Failed to assert a zone is dropped from an all-day format.'
		);
		$this->assertSame(
			array(),
			array_diff( $both, $non_time ),
			'Failed to assert a zone is dropped when only the time is wanted.'
		);

		$this->assertSame(
			array(),
			array_diff(
				array_merge( $dates, $times, $both ),
				array_merge( $time, $non_time )
			),
			'Failed to assert every formatting character is accounted for.'
		);
	}

	/**
	 * Stripping the time leaves the date behind.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::remove_time_format_chars
	 *
	 * @dataProvider data_remove_time_format_chars
	 *
	 * @param string $format   The format to strip.
	 * @param string $expected What should be left.
	 *
	 * @return void
	 */
	public function test_remove_time_format_chars( string $format, string $expected ): void {
		$this->assertSame(
			$expected,
			Utility::remove_time_format_chars( $format ),
			'Failed to assert the time was stripped out of the format.'
		);
	}

	/**
	 * Data provider for remove_time_format_chars.
	 *
	 * @since 0.36.0
	 *
	 * @return array[]
	 */
	public function data_remove_time_format_chars(): array {
		return array(
			'a date and a time keeps the date'            => array( 'F j, Y g:i a', 'F j, Y' ),
			'only a time keeps nothing'                   => array( 'g:i a', '' ),
			'only a date is left alone'                   => array( 'M j', 'M j' ),
			'the timezone goes with the time'             => array( 'F j, Y T', 'F j, Y' ),
			'an empty format stays empty'                 => array( '', '' ),
			'a dash separator is trimmed off'             => array( 'Y-m-d H:i', 'Y-m-d' ),
			'a slash separator is trimmed off'            => array( 'd/m/Y H:i', 'd/m/Y' ),
			'punctuation alone keeps nothing'             => array( ':', '' ),
			'german datetime with escaped Uhr keeps date' => array( 'j. F Y, H:i \U\h\r', 'j. F Y' ),
			'time with escaped Uhr keeps nothing'         => array( 'H:i \U\h\r', '' ),
			'spanish date with escaped de keeps date'     => array( 'j \d\e F \d\e Y, H:i', 'j \d\e F \d\e Y' ),
			'reversed order time before date keeps date'  => array( 'H:i, j. F Y', 'j. F Y' ),
			'a date, time and timezone keep the date'     => array( 'D, M j, Y, g:i a T', 'D, M j, Y' ),
			'german um between date and time is dropped'  => array( 'j. F Y \u\m H:i \U\h\r', 'j. F Y' ),
			'german Uhr before the time is dropped'       => array( 'j F Y, \U\h\r H:i', 'j F Y' ),
			'japanese datetime keeps day suffix'          => array( 'Y年n月j日 H:i', 'Y年n月j日' ),
			'korean datetime keeps day suffix'            => array( 'Y년 n월 j일 H:i', 'Y년 n월 j일' ),
		);
	}

	/**
	 * Stripping everything but the time leaves the time behind.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::remove_non_time_format_chars
	 *
	 * @dataProvider data_remove_non_time_format_chars
	 *
	 * @param string $format   The format to strip.
	 * @param string $expected What should be left.
	 *
	 * @return void
	 */
	public function test_remove_non_time_format_chars( string $format, string $expected ): void {
		$this->assertSame(
			$expected,
			Utility::remove_non_time_format_chars( $format ),
			'Failed to assert everything but the time was stripped out.'
		);
	}

	/**
	 * Data provider for remove_non_time_format_chars.
	 *
	 * @since 0.36.0
	 *
	 * @return array[]
	 */
	public function data_remove_non_time_format_chars(): array {
		return array(
			'a date and a time keeps the time'            => array( 'F j, Y g:i a', 'g:i a' ),
			'only a date keeps nothing'                   => array( 'F j, Y', '' ),
			'only a time is left alone'                   => array( 'g:i a', 'g:i a' ),
			'an empty format stays empty'                 => array( '', '' ),
			'german datetime with escaped Uhr keeps time' => array( 'j. F Y, H:i \U\h\r', 'H:i \U\h\r' ),
			'time with escaped Uhr is left alone'         => array( 'H:i \U\h\r', 'H:i \U\h\r' ),
			'spanish date with escaped de keeps time'     => array( 'j \d\e F \d\e Y, H:i', 'H:i' ),
			'reversed order time before date keeps time'  => array( 'H:i \U\h\r, j. F Y', 'H:i \U\h\r' ),
			'date and time with leading punctuation trim' => array( 'Y-m-d H:i:s', 'H:i:s' ),
			'datetime with timezone drops timezone'       => array( 'D, M j, Y, g:i a T', 'g:i a' ),
			'time only with timezone drops timezone'      => array( 'g:i a T', 'g:i a' ),
			'german um between date and time is dropped'  => array( 'j. F Y \u\m H:i \U\h\r', 'H:i \U\h\r' ),
			'german Uhr before the time is dropped'       => array( 'j F Y, \U\h\r H:i', 'H:i' ),
		);
	}

	/**
	 * Coverage for tokenize_date_format.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::tokenize_date_format
	 *
	 * @return void
	 */
	public function test_tokenize_date_format(): void {
		$tokens = Utility::tokenize_date_format( 'j. F Y, H:i \U\h\r' );

		$this->assertSame(
			array(
				array(
					'type'  => 'char',
					'value' => 'j',
				),
				array(
					'type'  => 'char',
					'value' => '.',
				),
				array(
					'type'  => 'char',
					'value' => ' ',
				),
				array(
					'type'  => 'char',
					'value' => 'F',
				),
				array(
					'type'  => 'char',
					'value' => ' ',
				),
				array(
					'type'  => 'char',
					'value' => 'Y',
				),
				array(
					'type'  => 'char',
					'value' => ',',
				),
				array(
					'type'  => 'char',
					'value' => ' ',
				),
				array(
					'type'  => 'char',
					'value' => 'H',
				),
				array(
					'type'  => 'char',
					'value' => ':',
				),
				array(
					'type'  => 'char',
					'value' => 'i',
				),
				array(
					'type'  => 'char',
					'value' => ' ',
				),
				array(
					'type'  => 'literal',
					'value' => '\U\h\r',
				),
			),
			$tokens,
			'tokenize_date_format should keep a run of escaped characters as one literal and others as characters.'
		);

		// Trailing backslash edge case.
		$trailing = Utility::tokenize_date_format( 'H:i\\' );
		$this->assertSame(
			array(
				array(
					'type'  => 'char',
					'value' => 'H',
				),
				array(
					'type'  => 'char',
					'value' => ':',
				),
				array(
					'type'  => 'char',
					'value' => 'i',
				),
				array(
					'type'  => 'literal',
					'value' => '\\',
				),
			),
			$trailing,
			'tokenize_date_format should handle a trailing backslash without error.'
		);
	}

	/**
	 * Splitting a format puts each piece with the date or the time.
	 *
	 * Called directly because the strip methods reach it through a same-class
	 * delegation that xdebug does not trace.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::split_date_time_format
	 *
	 * @dataProvider data_split_date_time_format
	 *
	 * @param string $format   The format to split.
	 * @param array  $expected The date part and the time part.
	 *
	 * @return void
	 */
	public function test_split_date_time_format( string $format, array $expected ): void {
		$this->assertSame(
			$expected,
			PMC_Utility::invoke_hidden_method( new Utility(), 'split_date_time_format', array( $format ) ),
			'Failed to assert the format was split into its date and time parts.'
		);
	}

	/**
	 * Data provider for split_date_time_format.
	 *
	 * @since 0.36.0
	 *
	 * @return array[]
	 */
	public function data_split_date_time_format(): array {
		return array(
			'the date comes first' => array(
				'j. F Y \u\m H:i \U\h\r',
				array(
					'date' => 'j. F Y',
					'time' => 'H:i \U\h\r',
				),
			),
			'the time comes first' => array(
				'H:i \U\h\r, j. F Y',
				array(
					'date' => 'j. F Y',
					'time' => 'H:i \U\h\r',
				),
			),
			'only a date'          => array(
				'Y年n月j日 T',
				array(
					'date' => 'Y年n月j日',
					'time' => '',
				),
			),
			'only a time'          => array(
				'g:i a T',
				array(
					'date' => '',
					'time' => 'g:i a',
				),
			),
			'no format characters' => array(
				'\a\t',
				array(
					'date' => '',
					'time' => '',
				),
			),
		);
	}

	/**
	 * Finding a format character skips escaped text.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::find_format_char
	 *
	 * @return void
	 */
	public function test_find_format_char(): void {
		$tokens = Utility::tokenize_date_format( '\H j H' );

		$this->assertSame(
			4,
			PMC_Utility::invoke_hidden_method( new Utility(), 'find_format_char', array( $tokens, array( 'H' ) ) ),
			'Failed to assert the escaped H was skipped for the format character.'
		);
		$this->assertNull(
			PMC_Utility::invoke_hidden_method( new Utility(), 'find_format_char', array( $tokens, array( 'G' ) ) ),
			'Failed to assert a character the format does not use is not found.'
		);
	}

	/**
	 * Dropping the lead-in removes the escaped words and spaces ending a date.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::drop_lead_in
	 *
	 * @return void
	 */
	public function test_drop_lead_in(): void {
		$this->assertSame(
			Utility::tokenize_date_format( 'j. F Y' ),
			PMC_Utility::invoke_hidden_method(
				new Utility(),
				'drop_lead_in',
				array( Utility::tokenize_date_format( 'j. F Y \u\m ' ) )
			),
			'Failed to assert the escaped word and spaces before the time were dropped.'
		);
		$this->assertSame(
			array(),
			PMC_Utility::invoke_hidden_method(
				new Utility(),
				'drop_lead_in',
				array( Utility::tokenize_date_format( ' \u\m' ) )
			),
			'Failed to assert a lead-in with nothing before it leaves no tokens.'
		);
	}

	/**
	 * Joining tokens leaves out the skipped characters and trims the ends.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::join_format_tokens
	 *
	 * @return void
	 */
	public function test_join_format_tokens(): void {
		$this->assertSame(
			'g:i a \T',
			PMC_Utility::invoke_hidden_method(
				new Utility(),
				'join_format_tokens',
				array( Utility::tokenize_date_format( ' - g:i a \T T.' ), array( 'T' ) )
			),
			'Failed to assert the skipped character was left out, the escaped one kept, and the ends trimmed.'
		);
	}

	/**
	 * Coverage for date_format_choices.
	 *
	 * @covers ::date_format_choices
	 * @covers ::build_format_choices
	 *
	 * @return void
	 */
	public function test_date_format_choices(): void {
		$choices = Utility::date_format_choices();
		$formats = array_column( $choices, 'format' );

		$this->assertContains(
			'l, F j, Y',
			$formats,
			'Failed to assert the weekday-led default is offered.'
		);
		$this->assertContains(
			'Y-m-d',
			$formats,
			'Failed to assert the ISO format is offered.'
		);
		$this->assertSame(
			wp_date( 'Y-m-d' ),
			$choices[ array_search( 'Y-m-d', $formats, true ) ]['example'],
			'Failed to assert each format is paired with the date it renders.'
		);
	}

	/**
	 * Coverage for time_format_choices.
	 *
	 * @covers ::time_format_choices
	 *
	 * @return void
	 */
	public function test_time_format_choices(): void {
		$formats = array_column( Utility::time_format_choices(), 'format' );

		$this->assertContains(
			'H:i',
			$formats,
			'Failed to assert the 24-hour format is offered.'
		);
		$this->assertContains(
			'g:i A',
			$formats,
			'Failed to assert the 12-hour format is offered.'
		);
	}

	/**
	 * Adding a format through the filter offers it with its example.
	 *
	 * @covers ::date_format_choices
	 *
	 * @return void
	 */
	public function test_date_format_choices_is_filterable(): void {
		add_filter(
			'gatherpress_date_formats',
			static fn(): array => array( 'D, j M Y' )
		);

		$choices = Utility::date_format_choices();

		remove_all_filters( 'gatherpress_date_formats' );

		$this->assertSame(
			array(
				array(
					'format'  => 'D, j M Y',
					'example' => wp_date( 'D, j M Y' ),
				),
			),
			$choices,
			'Failed to assert the filtered list is the one offered.'
		);
	}

	/**
	 * Coverage for the time format filter.
	 *
	 * @covers ::time_format_choices
	 *
	 * @return void
	 */
	public function test_time_format_choices_is_filterable(): void {
		add_filter(
			'gatherpress_time_formats',
			static fn(): array => array( 'H:i:s' )
		);

		$formats = array_column( Utility::time_format_choices(), 'format' );

		remove_all_filters( 'gatherpress_time_formats' );

		$this->assertSame(
			array( 'H:i:s' ),
			$formats,
			'Failed to assert the filtered list is the one offered.'
		);
	}

	/**
	 * Empty and duplicate formats are dropped rather than offered twice.
	 *
	 * @covers ::build_format_choices
	 *
	 * @return void
	 */
	public function test_format_choices_drop_empty_and_duplicate_formats(): void {
		add_filter(
			'gatherpress_date_formats',
			static fn(): array => array( 'Y-m-d', '', 'Y-m-d', 'd.m.Y' )
		);

		$formats = array_column( Utility::date_format_choices(), 'format' );

		remove_all_filters( 'gatherpress_date_formats' );

		$this->assertSame(
			array( 'Y-m-d', 'd.m.Y' ),
			$formats,
			'Failed to assert empties and duplicates were dropped.'
		);
	}

	/**
	 * Coverage for find_block.
	 *
	 * @covers ::find_block
	 *
	 * @return void
	 */
	public function test_find_block(): void {
		$calendar = array(
			'blockName' => 'gatherpress/calendar',
			'attrs'     => array( 'viewType' => 'week' ),
		);
		$blocks   = array(
			'not a block',
			array(
				'blockName'   => 'core/paragraph',
				'innerBlocks' => 'not blocks',
			),
			array(
				'blockName'   => 'core/group',
				'innerBlocks' => array( $calendar ),
			),
		);

		$this->assertSame( $calendar, Utility::find_block( $blocks, 'gatherpress/calendar', true ) );
		$this->assertNull(
			Utility::find_block( $blocks, 'gatherpress/calendar' ),
			'Failed to assert only the top level is searched by default.'
		);
		$this->assertSame( $blocks[1], Utility::find_block( $blocks, 'core/paragraph' ) );
		$this->assertNull( Utility::find_block( $blocks, 'core/image', true ) );
	}

	/**
	 * The current URL comes from the home URL's scheme, host and port, plus the request's path and query.
	 *
	 * @since 0.37.0
	 * @covers ::get_current_url
	 *
	 * @return void
	 */
	public function test_get_current_url(): void {
		$set_home = static fn() => 'https://example.org:8443/site';

		$_SERVER['REQUEST_URI'] = '/site/event/party/?a=1&gatherpress_modal=1-1&b=2';
		add_filter( 'home_url', $set_home );

		$this->assertSame(
			'https://example.org:8443/site/event/party/?a=1&gatherpress_modal=1-1&b=2',
			Utility::get_current_url(),
			'The URL keeps the request path and query.'
		);
		$this->assertSame(
			'https://example.org:8443/site/event/party/?a=1&b=2',
			Utility::get_current_url( array( 'gatherpress_modal' ) ),
			'Query args to remove are left out.'
		);

		remove_filter( 'home_url', $set_home );
		unset( $_SERVER['REQUEST_URI'] );

		$this->assertSame(
			home_url( '/' ),
			Utility::get_current_url(),
			'Without a request URI, the URL is the home page.'
		);
	}

	/**
	 * Only a front-end page request counts as one.
	 *
	 * @since 0.37.0
	 * @covers ::is_page_request
	 *
	 * @return void
	 */
	public function test_is_page_request(): void {
		$this->go_to( home_url( '/' ) );

		$this->assertTrue( Utility::is_page_request(), 'A front-end page is a page request.' );

		add_filter( 'wp_doing_ajax', '__return_true' );
		$ajax = Utility::is_page_request();
		remove_filter( 'wp_doing_ajax', '__return_true' );

		$this->assertFalse( $ajax, 'An Ajax request is not.' );

		$this->go_to( get_feed_link() );

		$this->assertFalse( Utility::is_page_request(), 'A feed is not.' );

		set_current_screen( 'dashboard' );
		$admin = Utility::is_page_request();
		set_current_screen( 'front' );

		$this->assertFalse( $admin, 'The admin is not.' );
	}
}
