<?php
/**
 * Class handles unit tests for GatherPress\Core\Notification.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core;

use GatherPress\Core\Notification;
use GatherPress\Tests\Base;

/**
 * Class Test_Notification.
 *
 * @coversDefaultClass \GatherPress\Core\Notification
 */
class Test_Notification extends Base {

	/**
	 * Check that the notification carries its parts, and composes the email once, on demand.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::email
	 *
	 * @return void
	 */
	public function test_email_is_composed_once_on_demand(): void {
		$recipient    = array(
			'is_user'    => false,
			'user_id'    => 0,
			'comment_id' => 4,
			'email'      => '',
			'name'       => 'Remote Attendee',
			'provider'   => 'fediverse',
		);
		$composed     = array();
		$notification = new Notification(
			$recipient,
			'reminder',
			array( 'post_id' => 12 ),
			static function ( array $row ) use ( &$composed ): array {
				$composed[] = $row['name'];

				return array(
					'subject' => 'Starting soon',
					'body'    => '<p>Body</p>',
				);
			}
		);

		$this->assertSame( $recipient, $notification->recipient );
		$this->assertSame( 'reminder', $notification->type );
		$this->assertSame( array( 'post_id' => 12 ), $notification->payload );
		$this->assertSame( array(), $composed, 'Nothing is composed until the email is asked for.' );

		$this->assertSame( 'Starting soon', $notification->email()['subject'] );
		$this->assertSame( 'Starting soon', $notification->email()['subject'] );
		$this->assertSame( array( 'Remote Attendee' ), $composed, 'The email is composed once, for the recipient.' );
	}
}
