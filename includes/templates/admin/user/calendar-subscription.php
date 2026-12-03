<?php
/**
 * User Calendar Subscription Template.
 *
 * Shows the user's private calendar feed address and lets them, or someone
 * who can edit their profile, replace it with a new one.
 *
 * @package GatherPress\Core
 * @since TBD
 */

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

if ( ! isset( $feed_url, $is_own, $regenerate_field ) ) {
	return;
}
?>
<div class="gatherpress-profile__calendar-subscription">
	<h2 id="gatherpress-user-calendar-subscription">
		<?php esc_html_e( 'Calendar Subscription', 'gatherpress' ); ?>
	</h2>
	<table class="form-table" aria-describedby="gatherpress-user-calendar-subscription">
		<?php if ( $is_own ) : ?>
			<tr>
				<th scope="row"><label for="gatherpress-calendar-feed-url"><?php esc_html_e( 'Private feed address', 'gatherpress' ); ?></label></th>
				<td>
					<?php if ( '' !== $feed_url ) : ?>
						<input
							type="text"
							id="gatherpress-calendar-feed-url"
							class="large-text code"
							value="<?php echo esc_url( $feed_url ); ?>"
							readonly
						/>
						<p class="description">
							<?php esc_html_e( 'Add this address to your calendar app to see every event you can view, including private ones. Keep it secret: anyone with the address can read the feed.', 'gatherpress' ); ?>
						</p>
					<?php else : ?>
						<p class="description">
							<?php esc_html_e( 'A private feed address needs pretty permalinks. Choose a permalink structure other than Plain under Settings, Permalinks.', 'gatherpress' ); ?>
						</p>
					<?php endif; ?>
				</td>
			</tr>
		<?php endif; ?>
		<tr>
			<th scope="row"><?php esc_html_e( 'New address', 'gatherpress' ); ?></th>
			<td>
				<label for="gatherpress-regenerate-calendar-token">
					<input
						name="<?php echo esc_attr( $regenerate_field ); ?>"
						type="checkbox"
						id="gatherpress-regenerate-calendar-token"
						value="1"
					/>
					<?php esc_html_e( 'Replace the private feed address when saving', 'gatherpress' ); ?>
				</label>
				<p class="description">
					<?php esc_html_e( 'Calendars subscribed with the old address stop updating.', 'gatherpress' ); ?>
				</p>
			</td>
		</tr>
	</table>
</div>
