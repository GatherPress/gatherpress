<?php
/**
 * Class handles unit tests for GatherPress\Core\Rsvp\External_Id.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Rsvp;

use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\External_Id;
use GatherPress\Tests\Base;
use WP_Comment_Query;

/**
 * Class Test_External_Id.
 *
 * @coversDefaultClass \GatherPress\Core\Rsvp\External_Id
 */
class Test_External_Id extends Base {

	/**
	 * Make sure the table is there.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		External_Id::get_instance()->maybe_install();
	}

	/**
	 * A comment ID that has a row in the table.
	 *
	 * @since TBD
	 *
	 * @param string $type The comment type.
	 *
	 * @return int The comment ID.
	 */
	protected function linked_comment( string $type = Rsvp::COMMENT_TYPE ): int {
		$comment_id = $this->factory->comment->create( array( 'comment_type' => $type ) );

		$this->assertTrue( External_Id::get_instance()->link( $comment_id, 'tickets', 42 ) );

		return $comment_id;
	}

	/**
	 * A comment's row.
	 *
	 * @since TBD
	 *
	 * @param int $comment_id The comment ID.
	 *
	 * @return array<string, string>|null The row, or null when it has none.
	 */
	protected function row( int $comment_id ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading a plugin-owned table.
		return $wpdb->get_row(
			$wpdb->prepare(
				'SELECT provider, external_id FROM %i WHERE comment_id = %d',
				External_Id::table(),
				$comment_id
			),
			ARRAY_A
		);
	}

	/**
	 * Coverage for the hooks.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = External_Id::get_instance();
		$hooks    = array(
			array(
				'type'     => 'action',
				'name'     => 'init',
				'priority' => 10,
				'callback' => array( $instance, 'maybe_install' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'comments_clauses',
				'priority' => 10,
				'callback' => array( $instance, 'scope_clauses' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'pre_get_comments',
				'priority' => 10,
				'callback' => array( $instance, 'vary_cache_key' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'deleted_comment',
				'priority' => 10,
				'callback' => array( $instance, 'unlink' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * The table is created once, with the keys its queries use, and a failure waits before the next try.
	 *
	 * @since TBD
	 *
	 * @covers ::table
	 * @covers ::is_ready
	 * @covers ::maybe_install
	 * @covers ::create_table
	 *
	 * @return void
	 */
	public function test_install(): void {
		global $wpdb;

		$instance = External_Id::get_instance();

		$this->assertSame( $wpdb->prefix . 'gatherpress_rsvp_external_ids', External_Id::table() );

		delete_option( External_Id::SCHEMA_OPTION );
		$this->assertFalse( $instance->is_ready() );

		$instance->maybe_install();
		$this->assertTrue( $instance->is_ready() );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading a plugin-owned table's keys.
		$keys = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', External_Id::table() ), ARRAY_A );

		$this->assertSame(
			array( 'PRIMARY comment_id', 'person external_id', 'person provider' ),
			array_map( static fn( array $key ): string => $key['Key_name'] . ' ' . $key['Column_name'], $keys )
		);

		// A failed create leaves it unready.
		delete_option( External_Id::SCHEMA_OPTION );
		$break      = static fn( string $query ): string => str_starts_with( $query, 'SHOW' ) ? 'NOT SQL' : $query;
		$suppressed = $wpdb->suppress_errors( true );

		add_filter( 'query', $break );
		$instance->maybe_install();
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppressed );

		$this->assertFalse( $instance->is_ready() );

		$instance->maybe_install();
		$this->assertFalse( $instance->is_ready(), 'Not tried again yet.' );

		delete_transient( External_Id::INSTALL_FAILED_TRANSIENT );
		$instance->maybe_install();
		$this->assertTrue( $instance->is_ready() );
	}

	/**
	 * A row is replaced rather than repeated, and nothing is stored without the table.
	 *
	 * @since TBD
	 *
	 * @covers ::link
	 *
	 * @return void
	 */
	public function test_link(): void {
		global $wpdb;

		$instance   = External_Id::get_instance();
		$comment_id = $this->linked_comment();

		$this->assertTrue( $instance->link( $comment_id, 'members', 43 ) );
		$this->assertSame(
			array(
				'provider'    => 'members',
				'external_id' => '43',
			),
			$this->row( $comment_id )
		);

		delete_option( External_Id::SCHEMA_OPTION );
		$this->assertFalse( $instance->link( $comment_id, 'tickets', 44 ) );
		update_option( External_Id::SCHEMA_OPTION, External_Id::SCHEMA_VERSION );

		// A failed write has the next request check for the table.
		$break      = static fn( string $query ): string => str_starts_with( $query, 'REPLACE' ) ? 'NOT SQL' : $query;
		$suppressed = $wpdb->suppress_errors( true );

		add_filter( 'query', $break );
		$linked = $instance->link( $comment_id, 'tickets', 44 );
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppressed );

		$this->assertFalse( $linked );
		$this->assertSame( '43', $this->row( $comment_id )['external_id'], 'The row it had stays.' );
		$this->assertFalse( $instance->is_ready() );

		$instance->maybe_install();
		$this->assertTrue( $instance->is_ready() );
	}

	/**
	 * Deleting an RSVP removes its row. Trashing it, or deleting another comment, doesn't.
	 *
	 * @since TBD
	 *
	 * @covers ::unlink
	 *
	 * @return void
	 */
	public function test_unlink(): void {
		$instance = External_Id::get_instance();
		$rsvp     = $this->linked_comment();
		$other    = $this->linked_comment( 'comment' );

		wp_trash_comment( $rsvp );
		$this->assertNotNull( $this->row( $rsvp ), 'A trashed RSVP can be restored.' );

		delete_option( External_Id::SCHEMA_OPTION );
		$instance->unlink( $rsvp, get_comment( $rsvp ) );
		update_option( External_Id::SCHEMA_OPTION, External_Id::SCHEMA_VERSION );
		$this->assertNotNull( $this->row( $rsvp ), 'Without the table there is nothing to do.' );

		wp_delete_comment( $rsvp, true );
		wp_delete_comment( $other, true );

		$this->assertNull( $this->row( $rsvp ) );
		$this->assertNotNull( $this->row( $other ), 'Only RSVPs have rows to remove.' );
	}

	/**
	 * Only a query for a person is narrowed and cached apart, and it finds none without the table.
	 *
	 * @since TBD
	 *
	 * @covers ::scope_clauses
	 * @covers ::vary_cache_key
	 *
	 * @return void
	 */
	public function test_scopes_a_query_to_a_person(): void {
		$instance = External_Id::get_instance();
		$query    = new WP_Comment_Query();
		$clauses  = array(
			'join'  => '',
			'where' => 'x',
		);

		$query->query_vars = array( 'cache_domain' => 'mine' );
		$instance->vary_cache_key( $query );

		$this->assertSame( $clauses, $instance->scope_clauses( $clauses, $query ) );
		$this->assertSame( 'mine', $query->query_vars['cache_domain'] );

		$query->query_vars[ External_Id::QUERY_VAR ] = array(
			'provider' => "o'tickets",
			'id'       => 42,
		);
		$instance->vary_cache_key( $query );

		$this->assertSame( "mine:gatherpress_external_o'tickets/42", $query->query_vars['cache_domain'] );

		$scoped = $instance->scope_clauses( $clauses, $query );

		$this->assertStringContainsString( External_Id::table(), $scoped['join'] );
		$this->assertStringContainsString( "= 'o\\'tickets'", $scoped['where'], 'The provider is escaped.' );

		unset( $query->query_vars['cache_domain'] );
		$instance->vary_cache_key( $query );
		$this->assertStringStartsWith( 'core:', $query->query_vars['cache_domain'] );

		delete_option( External_Id::SCHEMA_OPTION );
		$this->assertSame( 'x AND 1 = 0', $instance->scope_clauses( $clauses, $query )['where'] );
		update_option( External_Id::SCHEMA_OPTION, External_Id::SCHEMA_VERSION );
	}
}
