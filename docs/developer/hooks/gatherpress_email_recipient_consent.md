# gatherpress_email_recipient_consent


Filters whether a recipient consents to a GatherPress email.

Lets a site set its own consent rule per kind of email, for example
requiring an explicit opt-in before a site-wide message goes out.
`$consent` defaults to the recipient's opt-in, or to true for the
`rsvp` context. A recipient row's `email` can be empty or invalid
when its RSVP provider reaches people another way.

## Auto-generated Example

```php
add_filter(
   'gatherpress_email_recipient_consent',
    function(
        bool $consent,
        array $recipient,
        string $context
    ) {
        // Your code here.
        return $consent;
    },
    10,
    3
);
```

## Parameters

- *`bool`* `$consent` Whether the recipient consents.
- *`array`* `$recipient` Recipient row from a mail path.
- *`string`* `$context` Mail path asking for consent.

## Returns

`bool` Whether the recipient consents.

## Files

- [includes/core/classes/class-mailer.php:233](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/class-mailer.php#L233)
```php
apply_filters(
			'gatherpress_email_recipient_consent',
			self::CONTEXT_RSVP === $context || $this->is_eligible( $recipient, $context ),
			$recipient,
			$context
		)
```



[← All Hooks](Hooks.md)
