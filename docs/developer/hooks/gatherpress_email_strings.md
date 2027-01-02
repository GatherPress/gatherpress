# gatherpress_email_strings


Filters the wording in event emails, for sites that use another word for "RSVP", such as "Attend".

Runs in the recipient's language, so strings can be translated. A
string left out keeps its default.

Text in one email is named for its mail type and part, such as
`waiting_list_promotion_subject`. A button several emails share is
named for its action, such as `change_rsvp_button`.

## Example

add_filter(
'gatherpress_email_strings',
function ( array $strings ): array {
$strings['rsvp_button'] = __( 'Attend', 'my-plugin' );

return $strings;
}
);

## Parameters

- *`array<string,`* `string>` $strings
- *`int`* `$post_id` Event post ID.
  - *`string`* `$rsvp_button` Button in an event update.
  - *`string`* `$change_rsvp_button` Button in a reminder or an email about a schedule
  - *`string`* `$waiting_list_promotion_subject` Subject of the email sent when someone moves off the
  - *`string`* `$waiting_list_promotion_message` Message of that email. %s is the event title. Write

## Returns

`array<string,` string> Strings, keyed by name.

## Files

- [includes/core/classes/event/class-email.php:802](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/class-email.php#L802)
```php
apply_filters( 'gatherpress_email_strings', $strings, $post_id )
```



[← All Hooks](Hooks.md)
