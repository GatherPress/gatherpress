<?php
/**
 * RSVP Response intent.
 *
 * @package GatherPress\Core\Rsvp\Response
 * @since 0.35.0
 */

namespace GatherPress\Core\Rsvp\Response;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Rsvp\Response\Provider\Base as Provider;

/**
 * RSVP Response intent.
 *
 * @since 0.35.0
 */
final class Intent {

	/**
	 * Compose a request of an RSVP response (not saved, but the intent).
	 *
	 * @since 0.35.0
	 * @since TBD    Can keep the anonymity the saved RSVP has.
	 *
	 * @param Data     $data            The data value object of the RSVP response.
	 * @param Provider $provider        The RSVP provider that issues the RSVP response/intent.
	 * @param bool     $keeps_anonymity Optional. Whether the request says nothing about anonymity, so the RSVP keeps
	 *                                  what is saved when the change is made. The data's own value is ignored then.
	 */
	public function __construct(
		public readonly Data $data,
		public readonly Provider $provider,
		public readonly bool $keeps_anonymity = false
	) {}

	/**
	 * The intent with its anonymity settled, given the response already saved.
	 *
	 * @since TBD
	 *
	 * @param State|null $current_response The saved response, read under the lock, if any.
	 *
	 * @return self This intent when it says whether to be anonymous, or one with the saved choice. Someone new is
	 *              listed by name.
	 */
	public function settle_anonymity( ?State $current_response ): self {
		if ( ! $this->keeps_anonymity ) {
			return $this;
		}

		return new self(
			new Data(
				$this->data->identity,
				$this->data->status,
				$this->data->guests,
				null !== $current_response && $current_response->data->anonymous,
				$this->data->timestamp
			),
			$this->provider
		);
	}

	/**
	 * Generate an intent to change the state of a saved RSVP.
	 *
	 * @since 0.35.0
	 *
	 * @param State $state The desired state.
	 *
	 * @return Intent An intent with the attending status applied.
	 */
	public static function attend( State $state ): self {
		return new self(
			$state->data->with_status( Status::ATTENDING ),
			$state->provider,
		);
	}
}
