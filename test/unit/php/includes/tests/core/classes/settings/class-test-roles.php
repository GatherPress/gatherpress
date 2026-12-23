<?php
/**
 * Class handles unit tests for GatherPress\Core\Settings\Roles.
 *
 * @package GatherPress\Core
 * @since 0.27.0
 */

namespace GatherPress\Tests\Core\Settings;

use GatherPress\Core\Settings\Roles;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Roles.
 *
 * @coversDefaultClass \GatherPress\Core\Settings\Roles
 */
class Test_Roles extends Base {

	/**
	 * Clears the roles kept on the singleton, so no later test reads this one's list.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Utility::set_and_get_hidden_property( Roles::get_instance(), 'user_roles', array() );

		parent::tear_down();
	}

	/**
	 * Coverage for get_slug method.
	 *
	 * @covers ::get_slug
	 *
	 * @return void
	 */
	public function test_get_slug(): void {
		$instance = Roles::get_instance();
		$slug     = Utility::invoke_hidden_method( $instance, 'get_slug' );

		$this->assertSame( 'roles_settings', $slug, 'Failed to assert slug is roles_settings.' );
	}

	/**
	 * Coverage for get_name method.
	 *
	 * @covers ::get_name
	 *
	 * @return void
	 */
	public function test_get_name(): void {
		$instance = Roles::get_instance();
		$name     = Utility::invoke_hidden_method( $instance, 'get_name' );

		$this->assertSame( 'Roles', $name, 'Failed to assert name is Roles.' );
	}

	/**
	 * Coverage for get_priority method.
	 *
	 * @covers ::get_priority
	 *
	 * @return void
	 */
	public function test_get_priority(): void {
		$instance = Roles::get_instance();
		$priority = Utility::invoke_hidden_method( $instance, 'get_priority' );

		$this->assertEquals( 10, $priority, 'Failed to assert correct priority.' );
	}

	/**
	 * Coverage for get_sections method.
	 *
	 * @covers ::get_sections
	 *
	 * @return void
	 */
	public function test_get_sections(): void {
		$instance = Roles::get_instance();

		$section = Utility::invoke_hidden_method( $instance, 'get_sections' );
		$this->assertSame( 'Roles', $section['roles']['name'], 'Failed to assert name is Roles.' );
		$this->assertSame(
			'Organizers',
			$section['roles']['options']['organizer']['labels']['name'],
			'Failed to assert name is Organizers.'
		);
	}

	/**
	 * Coverage for get_user_roles method.
	 *
	 * @covers ::get_user_roles
	 *
	 * @return void
	 */
	public function test_get_user_roles(): void {
		$instance   = Roles::get_instance();
		$user_roles = $instance->get_user_roles();

		$this->assertIsArray( $user_roles['organizer'], 'Failed to assert user role is an array.' );
	}

	/**
	 * The settings tree is built once however often the roles are read, and again for another language.
	 *
	 * @since TBD
	 *
	 * @covers ::get_user_roles
	 *
	 * @return void
	 */
	public function test_get_user_roles_reads_the_settings_once(): void {
		$instance = Roles::get_instance();
		$builds   = 0;
		$count    = static function ( array $sub_pages ) use ( &$builds ): array {
			++$builds;

			return $sub_pages;
		};
		$locale   = static fn(): string => 'de_DE';

		Utility::set_and_get_hidden_property( $instance, 'user_roles', array() );
		add_filter( 'gatherpress_sub_pages', $count );

		$first = $instance->get_user_roles();

		$this->assertSame( $first, $instance->get_user_roles() );
		$this->assertSame( 1, $builds, 'The second read uses the roles of the first.' );

		add_filter( 'determine_locale', $locale );
		$instance->get_user_roles();
		$this->assertSame( 2, $builds, 'Another language has its own labels.' );

		remove_filter( 'determine_locale', $locale );
		$instance->get_user_roles();
		$this->assertSame( 2, $builds, 'The first language is still kept.' );
	}

	/**
	 * Each site of a network has its own role list.
	 *
	 * @since TBD
	 *
	 * @group multisite
	 *
	 * @covers ::get_user_roles
	 *
	 * @return void
	 */
	public function test_get_user_roles_keeps_a_list_for_each_site(): void {
		$instance = Roles::get_instance();
		$site_id  = $this->factory()->blog->create();

		Utility::set_and_get_hidden_property( $instance, 'user_roles', array() );
		add_filter(
			'gatherpress_roles',
			static function ( array $roles ) use ( $site_id ): array {
				if ( get_current_blog_id() === $site_id ) {
					$roles['host'] = $roles['organizer'];
				}

				return $roles;
			}
		);

		$main_roles = $instance->get_user_roles();

		switch_to_blog( $site_id );

		$site_roles = $instance->get_user_roles();

		restore_current_blog();

		$this->assertArrayNotHasKey( 'host', $main_roles );
		$this->assertArrayHasKey( 'host', $site_roles, 'The other site reads its own roles.' );
		$this->assertSame( $main_roles, $instance->get_user_roles(), 'The first site keeps its own list.' );
	}

	/**
	 * A list read before the roles were registered isn't kept.
	 *
	 * @since TBD
	 *
	 * @covers ::get_user_roles
	 *
	 * @return void
	 */
	public function test_get_user_roles_reads_an_empty_list_again(): void {
		$instance = Roles::get_instance();

		Utility::set_and_get_hidden_property( $instance, 'user_roles', array() );
		add_filter( 'gatherpress_sub_pages', '__return_empty_array', PHP_INT_MAX );

		$this->assertSame( array(), $instance->get_user_roles(), 'The roles section is not there.' );

		remove_filter( 'gatherpress_sub_pages', '__return_empty_array', PHP_INT_MAX );

		$this->assertArrayHasKey( 'organizer', $instance->get_user_roles() );
	}

	/**
	 * Coverage for get_user_role method.
	 *
	 * @covers ::get_user_role
	 *
	 * @return void
	 */
	public function test_get_user_role(): void {
		$instance = Roles::get_instance();
		$user     = $this->mock->user()->get();

		$this->assertSame( 'Member', $instance->get_user_role( $user->ID ), 'Failed to assert user is Member.' );

		$option = array(
			'organizer' => wp_json_encode(
				array(
					array(
						'id'    => $user->ID,
						'slug'  => $user->data->user_nicename,
						'value' => $user->data->user_login,
					),
				)
			),
		);

		update_option( 'gatherpress_settings', $option );

		$this->assertSame( 'Organizer', $instance->get_user_role( $user->ID ), 'Failed to assert user is Organizer.' );

		delete_option( 'gatherpress_settings' );
	}

	/**
	 * Coverage for get_user_role with empty role data (guard clause).
	 *
	 * When a role setting contains an empty JSON array, the method
	 * should skip it and return the default 'Member' role.
	 *
	 * @covers ::get_user_role
	 *
	 * @return void
	 */
	public function test_get_user_role_with_empty_role_data(): void {
		$instance = Roles::get_instance();

		// Set organizer to '0' which passes Settings::get() but triggers empty() guard.
		update_option( 'gatherpress_settings', array( 'organizer' => '0' ) );

		$user = $this->mock->user()->get();

		$this->assertSame(
			'Member',
			$instance->get_user_role( $user->ID ),
			'Failed to assert user is Member when role data is empty.'
		);

		delete_option( 'gatherpress_settings' );
	}
}
