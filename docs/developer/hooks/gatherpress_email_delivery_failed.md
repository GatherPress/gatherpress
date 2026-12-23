# gatherpress_email_delivery_failed


Lets a site record a notification that failed to reach one recipient, for example in a log.

Fires when delivery to one recipient throws, from the email or from
an RSVP provider. The recipient is counted as not delivered and the
batch carries on. Unlike the debugging warning, it fires whether or
not `WP_DEBUG` is on.

## Auto-generated Example

```php
add_action(
   'gatherpress_email_delivery_failed',
    function(
        string $type,
        array $payload,
        array $recipient,
        Exception $exception
    ) {
        // Your code here.
    },
    10,
    4
);
```

## Parameters

- *`string`* `$type` The mail type, e.g. `event`, or empty outside a mail type.
- *`array`* `$payload` Plain data the mail type was queued with.
- *`array`* `$recipient` The recipient row whose delivery failed.
- *`Exception`* `$exception` What was thrown.

## Files

- [includes/core/classes/class-mailer.php:475](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/class-mailer.php#L475)
```php
do_action( 'gatherpress_email_delivery_failed', $type, $payload, $recipient, $exception )
```



[← All Hooks](Hooks.md)
