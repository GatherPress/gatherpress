<?php
/**
 * Base test class for GatherPress.
 *
 * @package GatherPress
 * @since   0.33.0
 */

namespace GatherPress\Tests;

use GatherPress\Core\Mailer;
use GatherPress\Core\Rewrite_Rules;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Token;
use PMC\Unit_Test\Base as PMC_Base;
use PMC\Unit_Test\Utility;
use ReflectionException;
use ReflectionMethod;

/**
 * Define as abstract class to prevent test suite from scanning for test methods.
 */
abstract class Base extends PMC_Base {

	/**
	 * The rules `Rewrite_Rules` had tracked before the test, put back afterwards.
	 *
	 * @since TBD
	 *
	 * @var array<string, string>
	 */
	private array $tracked_rewrite_rules = array();

	/**
	 * Saves the rewrite rules GatherPress has tracked, as WordPress doesn't reset the singleton between tests.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		$this->tracked_rewrite_rules = Utility::get_hidden_property( Rewrite_Rules::get_instance(), 'rules' );
	}

	/**
	 * Puts back the rewrite rules GatherPress had tracked, so rules a test adds don't reach later tests.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Utility::set_and_get_hidden_property( Rewrite_Rules::get_instance(), 'rules', $this->tracked_rewrite_rules );

		parent::tear_down();
	}

	/**
	 * Asserts hooks are registered correctly and counts them.
	 *
	 * This method extends the parent assert_hooks functionality by also verifying
	 * that the number of action and filter hooks found in the setup_hooks method
	 * matches what is expected based on the hooks array.
	 *
	 * @since 0.33.0
	 *
	 * @param array      $hooks                Array of hooks to assert with structure:
	 *                                         [
	 *                                             'type'     => (string) 'action' or 'filter',
	 *                                             'name'     => (string) Hook name,
	 *                                             'priority' => (int) Priority,
	 *                                             'callback' => (callable) Callback,
	 *                                         ].
	 * @param object     $class_instance_closure Instance of the class being tested.
	 * @param array|null $maybe_invoke_methods   Optional. Methods to invoke.
	 *
	 * @return void
	 */
	public function assert_hooks(
		array $hooks,
		$class_instance_closure = null,
		array $maybe_invoke_methods = array()
	): void {
		parent::assert_hooks( $hooks, $class_instance_closure, $maybe_invoke_methods );

		// Get class name from instance.
		$class_name = get_class( $class_instance_closure );

		// Count actions and filters from hooks array.
		$expected_counts = array(
			'actions' => count(
				array_filter(
					$hooks,
					function ( $hook ) {
						return 'action' === $hook['type'];
					}
				)
			),
			'filters' => count(
				array_filter(
					$hooks,
					function ( $hook ) {
						return 'filter' === $hook['type'];
					}
				)
			),
		);

		// Get actual counts from setup_hooks method.
		$actual_counts = $this->count_hook_registrations(
			get_class( $class_instance_closure ),
			'setup_hooks'
		);

		$this->assertEquals(
			$expected_counts['actions'],
			$actual_counts['actions'],
			sprintf(
				'Expected %d actions but found %d in setup_hooks()',
				$expected_counts['actions'],
				$actual_counts['actions']
			)
		);

		$this->assertEquals(
			$expected_counts['filters'],
			$actual_counts['filters'],
			sprintf(
				'Expected %d filters but found %d in setup_hooks()',
				$expected_counts['filters'],
				$actual_counts['filters']
			)
		);
	}

	/**
	 * Count the number of hook registrations in a method.
	 *
	 * Analyzes the method's code to count add_filter and add_action calls.
	 *
	 * @since 0.33.0
	 *
	 * @param string $class_name  The name of the class containing the method.
	 * @param string $method_name The name of the method to analyze.
	 *
	 * @return array{actions: int, filters: int} Array with counts of actions and filters.
	 */
	public function count_hook_registrations(
		string $class_name,
		string $method_name
	): array {
		try {
			$reflection = new ReflectionMethod( $class_name, $method_name );
		} catch ( ReflectionException $e ) {
			return array(
				'actions' => 0,
				'filters' => 0,
			);
		}

		$start_line = $reflection->getStartLine();
		$end_line   = $reflection->getEndLine();
		$file       = $reflection->getFileName();

		if ( false === $file ) {
			return array(
				'actions' => 0,
				'filters' => 0,
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$source = file_get_contents( $file );

		if ( false === $source ) {
			return array(
				'actions' => 0,
				'filters' => 0,
			);
		}

		$tokens = token_get_all( $source );

		$action_count = 0;
		$filter_count = 0;
		$current_line = 1;
		$in_method    = false;

		foreach ( $tokens as $token ) {
			// Skip non-array tokens.
			if ( ! is_array( $token ) ) {
				continue;
			}

			list( $token_id, $token_text, $token_line ) = $token;

			// Track current line number.
			$current_line = $token_line;

			// Check if we're in the target method.
			if ( $current_line >= $start_line && $current_line <= $end_line ) {
				$in_method = true;
			} elseif ( $current_line > $end_line ) {
				break;
			}

			if ( $in_method && T_STRING === $token_id ) {
				if ( 'add_action' === $token_text ) {
					++$action_count;
				} elseif ( 'add_filter' === $token_text ) {
					++$filter_count;
				}
			}
		}

		return array(
			'actions' => $action_count,
			'filters' => $filter_count,
		);
	}

	/**
	 * Give a comment a status `wp_set_comment_status()` doesn't know.
	 *
	 * @since TBD
	 *
	 * @param int    $comment_id The comment ID.
	 * @param string $status     The `comment_approved` value.
	 *
	 * @return void
	 */
	public function set_comment_status( int $comment_id, string $status ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One row, with its cache cleared.
		$wpdb->update( $wpdb->comments, array( 'comment_approved' => $status ), array( 'comment_ID' => $comment_id ) );
		clean_comment_cache( $comment_id );
	}

	/**
	 * Run every queued Mailer job, including the batches they queue, as cron would.
	 *
	 * @since 0.37.0
	 *
	 * @return void
	 */
	public function run_mail_jobs(): void {
		do {
			$jobs = array();

			foreach ( (array) _get_cron_array() as $timestamp => $hooks ) {
				foreach ( $hooks[ Mailer::JOB_HOOK ] ?? array() as $event ) {
					$jobs[] = array( $timestamp, $event['args'] );
				}
			}

			foreach ( $jobs as $job ) {
				wp_unschedule_event( $job[0], Mailer::JOB_HOOK, $job[1] );
				Mailer::get_instance()->process_job( ...$job[1] );
			}
		} while ( ! empty( $jobs ) );
	}

	/**
	 * Give the request an event's RSVP session cookie, as the browser sends it.
	 *
	 * @since 0.37.0
	 *
	 * @param int    $post_id      The event's post ID.
	 * @param string $token_string The `{comment_id}_{token}` string the cookie holds.
	 *
	 * @return void
	 */
	public function set_rsvp_session_cookie( int $post_id, string $token_string ): void {
		add_filter(
			'gatherpress_pre_get_http_input',
			static fn( $pre_value, int $type, string $var_name ) => INPUT_COOKIE === $type
				&& Token::get_cookie_name( $post_id ) === $var_name ? $token_string : $pre_value,
			10,
			3
		);
	}

	/**
	 * Run a callback as if the browser sent the request with a method and origin.
	 *
	 * @since 0.37.3
	 *
	 * @param string   $method   The real HTTP method.
	 * @param callable $callback The callback to run.
	 * @param string   $origin   Optional. The `Origin` header. Default none.
	 *
	 * @return mixed The callback's result.
	 */
	public function with_request_method( string $method, callable $callback, string $origin = '' ): mixed {
		$server = $_SERVER;

		$_SERVER['REQUEST_METHOD'] = $method;
		$_SERVER['HTTP_ORIGIN']    = $origin;

		try {
			return $callback();
		} finally {
			$_SERVER = $server;
		}
	}

	/**
	 * Put the fixed occurrences tests use, in 2099, within the occurrence index's horizon.
	 *
	 * An occurrence of a repeating event past the horizon takes no RSVPs, so a
	 * test that responds to one first extends the horizon. WordPress removes
	 * the filter after the test.
	 *
	 * Only as far as a test needs, and only in tests that need it: each save
	 * of a repeating event without an end stores every occurrence up to the horizon.
	 *
	 * @since TBD
	 *
	 * @param int $year The last year to include.
	 *
	 * @return void
	 */
	public function extend_index_horizon( int $year = 2099 ): void {
		$months = ( $year + 1 - (int) gmdate( 'Y' ) ) * 12;

		add_filter( 'gatherpress_event_occurrence_index_horizon', static fn(): int => $months );
	}

	/**
	 * Give the request URL parameters, as `Utility::get_http_input()` reads them.
	 *
	 * @since 0.37.0
	 *
	 * @param array<string, mixed> $params URL parameters, with false for one that is not a string.
	 *
	 * @return void
	 */
	public function set_url_params( array $params ): void {
		add_filter(
			'gatherpress_pre_get_http_input',
			static fn( $pre_value, int $type, string $var_name ) => INPUT_GET === $type
				&& array_key_exists( $var_name, $params ) ? $params[ $var_name ] : $pre_value,
			10,
			3
		);
	}

	/**
	 * Give the request POST fields, as `Utility::get_http_input()` reads them.
	 *
	 * @since 0.37.0
	 *
	 * @param array<string, mixed> $params POST fields, with false for one that is not a string.
	 *
	 * @return void
	 */
	public function set_post_params( array $params ): void {
		add_filter(
			'gatherpress_pre_get_http_input',
			static fn( $pre_value, int $type, string $var_name ) => INPUT_POST === $type
				&& array_key_exists( $var_name, $params ) ? $params[ $var_name ] : $pre_value,
			10,
			3
		);
	}

	/**
	 * Mock a function's return value for testing.
	 *
	 * @since 0.33.0
	 *
	 * @param string   $function_name The name of the function to mock.
	 * @param callable $callback      The callback to use as the mock.
	 *
	 * @return void
	 */
	public function set_fn_return( string $function_name, callable $callback ): void {
		// Store the mock callback in a global variable for the namespaced function to use.
		$GLOBALS[ 'gatherpress_test_' . $function_name . '_mock' ] = $callback;
	}

	/**
	 * Remove function mock.
	 *
	 * @since 0.33.0
	 *
	 * @param string $function_name The name of the function to unmock.
	 *
	 * @return void
	 */
	public function unset_fn_return( string $function_name ): void {
		unset( $GLOBALS[ 'gatherpress_test_' . $function_name . '_mock' ] );
	}

	/**
	 * Save someone's choice to be anonymous as another request would, just before the next lock is taken.
	 *
	 * Written to the database only, since another request doesn't clear what this one cached.
	 *
	 * @since TBD
	 *
	 * @param int  $post_id   The event's post ID.
	 * @param int  $user_id   The user. One without an RSVP gets a new one.
	 * @param bool $anonymous Whether they choose to be anonymous.
	 *
	 * @return void
	 */
	protected function choose_anonymity_before_lock( int $post_id, int $user_id, bool $anonymous ): void {
		$choose = static function () use ( $post_id, $user_id, $anonymous ): void {
			global $wpdb;

			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery -- As another request writes it.
			$comment_id = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT comment_ID FROM {$wpdb->comments} WHERE comment_post_ID = %d AND user_id = %d",
					$post_id,
					$user_id
				)
			);

			if ( ! $comment_id ) {
				$wpdb->insert(
					$wpdb->comments,
					array(
						'comment_post_ID'  => $post_id,
						'user_id'          => $user_id,
						'comment_type'     => Rsvp::COMMENT_TYPE,
						'comment_approved' => '1',
						'comment_content'  => '',
						'comment_author'   => 'Someone',
					)
				);

				$comment_id = (int) $wpdb->insert_id;
			}

			$meta = array(
				'comment_id' => $comment_id,
				'meta_key'   => Rsvp::ANONYMOUS_META_KEY,
			);

			$wpdb->delete( $wpdb->commentmeta, $meta );

			if ( $anonymous ) {
				$wpdb->insert( $wpdb->commentmeta, $meta + array( 'meta_value' => '1' ) );
			}
			// phpcs:enable
		};

		$this->run_before_lock( $choose );
	}

	/**
	 * Run a callback once, just before the next lock is taken, as another request could.
	 *
	 * @since TBD
	 *
	 * @param callable $callback The code to run.
	 *
	 * @return void
	 */
	protected function run_before_lock( callable $callback ): void {
		$run = static function ( string $query ) use ( &$run, $callback ): string {
			if ( str_starts_with( $query, 'SELECT GET_LOCK(' ) ) {
				remove_filter( 'query', $run );
				$callback();
			}

			return $query;
		};

		add_filter( 'query', $run );
	}

	/**
	 * Remove every hook an object registered.
	 *
	 * @since TBD
	 *
	 * @param object $instance The object.
	 *
	 * @return void
	 */
	protected function remove_hooks_of( object $instance ): void {
		global $wp_filter;

		foreach ( $wp_filter as $hook => $filters ) {
			foreach ( $filters->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if ( is_array( $callback['function'] ) && $instance === $callback['function'][0] ) {
						remove_filter( $hook, $callback['function'], $priority );
					}
				}
			}
		}
	}
}
