<?php
/**
 * User Calendar Subscription Template.
 *
 * Lets the user, or someone who can edit their profile, replace the user's
 * private calendar feed address.
 *
 * @package GatherPress\Core
 * @since TBD
 */

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

if ( ! isset( $regenerate_field ) ) {
	return;
}
?>
<div class="gatherpress-profile__calendar-subscription">
	<h2 id="gatherpress-user-calendar-subscription">
		<?php esc_html_e( 'Calendar Subscription', 'gatherpress' ); ?>
	</h2>
	<table class="form-table" aria-describedby="gatherpress-user-calendar-subscription">
		<tr>
			<th scope="row"><?php esc_html_e( 'Private feed address', 'gatherpress' ); ?></th>
			<td>
				<label for="gatherpress-regenerate-calendar-token">
					<input
						name="<?php echo esc_attr( $regenerate_field ); ?>"
						type="checkbox"
						id="gatherpress-regenerate-calendar-token"
						aria-describedby="gatherpress-regenerate-calendar-token-description"
						value="1"
					/>
					<?php esc_html_e( 'Replace the private feed address when saving', 'gatherpress' ); ?>
				</label>
				<p class="description" id="gatherpress-regenerate-calendar-token-description">
					<?php esc_html_e( 'Calendars subscribed with the old address stop updating.', 'gatherpress' ); ?>
				</p>
			</td>
		</tr>
	</table>
</div>
