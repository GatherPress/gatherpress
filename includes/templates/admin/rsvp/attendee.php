<?php
/**
 * RSVP attendee cell template.
 *
 * @package GatherPress\Core
 * @since 0.33.0
 * @since TBD    Shows the avatar the RSVP's provider gives, and links the name to the account.
 *
 * @var string|null $avatar_url  Optional. The avatar URL the RSVP's provider gives. Without it,
 *                                          core's avatar for the comment is shown.
 * @var string      $edit_url    The edit screen of the attendee's account. Empty without an account, or
 *                                          when the viewer can't edit it, and the name is shown unlinked.
 */

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

if ( ! isset( $comment, $username, $email, $ip_search_url ) ) {
	return;
}

// Swap only the image source: core still renders the tag, size, classes and srcset.
$gatherpress_use_provider_avatar = static function ( array $args ) use ( $avatar_url ): array {
	if ( $avatar_url ) {
		$args['url'] = add_query_arg( 's', $args['size'], $avatar_url );
	}

	return $args;
};

add_filter( 'get_avatar_data', $gatherpress_use_provider_avatar );
$gatherpress_avatar = get_avatar( get_comment( $comment['comment_ID'] ), 60, 'mystery' );
remove_filter( 'get_avatar_data', $gatherpress_use_provider_avatar );
?>
<div class="gatherpress-attendee-info">
	<div>
		<?php echo $gatherpress_avatar; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core's get_avatar returns escaped markup. ?>
	</div>
	<div>
		<strong>
			<?php if ( '' !== $edit_url ) : ?>
				<a href="<?php echo esc_url( $edit_url ); ?>">
					<?php echo esc_html( $username ); ?>
				</a>
			<?php else : ?>
				<?php echo esc_html( $username ); ?>
			<?php endif; ?>
		</strong>
		<?php if ( '' !== $email ) : ?>
			<br />
			<a href="<?php echo esc_url( 'mailto:' . $email ); ?>">
				<?php echo esc_html( $email ); ?>
			</a>
		<?php endif; ?>
		<br />
		<a href="<?php echo esc_url( $ip_search_url ); ?>">
			<?php echo esc_html( $comment['comment_author_IP'] ); ?>
		</a>
	</div>
</div>
