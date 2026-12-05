<?php
/**
 * RSVP confirmation emails.
 *
 * @package GatherPress\Core\Rsvp
 * @since 0.37.0
 */

namespace GatherPress\Core\Rsvp;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Mailer;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;

/**
 * Class Email.
 *
 * Decides who the RSVP confirmation email goes to and what it says. Someone
 * who RSVPs without an account gets a link that confirms their RSVP. Mailer
 * queues and sends it.
 *
 * @since 0.37.0
 *
 * @phpstan-import-type Recipient from Mailer
 * @phpstan-import-type Payload from Mailer
 */
final class Email {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The Mailer type for RSVP confirmation emails.
	 *
	 * @since 0.37.0
	 *
	 * @var string
	 */
	const CONFIRMATION_TYPE = 'rsvp_confirmation';

	/**
	 * Class constructor.
	 *
	 * @since 0.37.0
	 */
	protected function __construct() {
		$this->register_mail_types();
	}

	/**
	 * Tell Mailer who the confirmation email goes to and what it says.
	 *
	 * @since 0.37.0
	 *
	 * @return void
	 */
	private function register_mail_types(): void {
		// The link is what confirms the RSVP, so it skips the opt-in.
		Mailer::get_instance()->register(
			self::CONFIRMATION_TYPE,
			array(
				'context'    => Mailer::CONTEXT_RSVP,
				'recipients' => $this->get_confirmation_recipient( ... ),
				'compose'    => $this->compose_confirmation_email( ... ),
			)
		);
	}

	/**
	 * Queue the confirmation email for an RSVP.
	 *
	 * @since 0.37.0
	 *
	 * @param int $comment_id The RSVP comment ID.
	 *
	 * @return bool True when the email is queued.
	 */
	public function queue_confirmation( int $comment_id ): bool {
		return Mailer::get_instance()->queue( self::CONFIRMATION_TYPE, array( 'comment_id' => $comment_id ) );
	}

	/**
	 * Get the person a queued confirmation email goes to.
	 *
	 * @since 0.37.0
	 *
	 * @param array $payload The queued email: its `comment_id`.
	 * @phpstan-param Payload $payload
	 *
	 * @return array<int, Recipient> The RSVP's email address, or nothing when the RSVP is gone.
	 */
	private function get_confirmation_recipient( array $payload ): array {
		$token   = new Token( (int) ( $payload['comment_id'] ?? 0 ) );
		$comment = $token->get_comment();

		if ( ! $comment ) {
			return array();
		}

		return array(
			array(
				'is_user'    => false,
				'user_id'    => 0,
				'comment_id' => (int) $comment->comment_ID,
				'email'      => $token->get_email(),
				'name'       => $comment->comment_author,
			),
		);
	}

	/**
	 * Build a queued confirmation email.
	 *
	 * The token is created here, as the email goes out, so its 24 hours start
	 * then rather than when the RSVP was made. Mailer only composes for a
	 * recipient it is about to send to, so counting recipients creates none.
	 *
	 * @since 0.37.0
	 * @since TBD    Shows the RSVP's date of a repeating event.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @param array $recipient The person who RSVP'd, required by Mailer's compose signature.
	 * @param array $payload   The queued email: its `comment_id`.
	 * @phpstan-param Recipient $recipient
	 * @phpstan-param Payload $payload
	 *
	 * @return array{subject: string, body: string, headers: array<int, string>} The email.
	 */
	private function compose_confirmation_email( array $recipient, array $payload ): array {
		$comment_id = (int) ( $payload['comment_id'] ?? 0 );
		$token      = ( new Token( $comment_id ) )->generate_token();
		$post       = $token->get_post();
		$post_id    = $post ? $post->ID : 0;

		// For a repeating event, the RSVP's date: shown in the email, and where its link goes.
		return Occurrence_Link::get_instance()->with_date(
			$post_id,
			Occurrence_Link::get_instance()->date_of( $comment_id ),
			fn(): array => $this->confirmation_email( $token, $post_id )
		);
	}

	/**
	 * Build the confirmation email.
	 *
	 * @since TBD
	 *
	 * @param Token $token   The RSVP's token, generated.
	 * @param int   $post_id The event post ID, or 0 if it's gone.
	 *
	 * @return array{subject: string, body: string, headers: array<int, string>} The email.
	 */
	private function confirmation_email( Token $token, int $post_id ): array {
		$title = $post_id ? get_the_title( $post_id ) : __( 'this event', 'gatherpress' );

		return array(
			'subject' => sprintf(
				/* translators: %s: Event title. */
				__( 'Confirm your RSVP for %s', 'gatherpress' ),
				$title
			),
			'body'    => Utility::render_template(
				sprintf( '%s/includes/templates/admin/emails/rsvp-token-confirmation.php', GATHERPRESS_CORE_PATH ),
				array(
					'event_id'  => $post_id,
					'token_url' => $token->generate_url(),
				)
			),
			'headers' => array( 'Content-Type: text/html; charset=UTF-8' ),
		);
	}
}
