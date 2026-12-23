# gatherpress_email_batch_sent


Lets a site track how many people a GatherPress email reached, one batch at a time.

Fires after each batch is sent. `$sent` counts the notifications
delivered after the consent check, whether emailed or sent by an
RSVP provider another way, so adding it up over every batch gives
how many people the email reached. A notification a provider skips
is not counted. The last batch can be empty, with `$sent` of 0:
when a batch fills up, the mailer runs one more to find out it was
the last.

## Auto-generated Example

```php
add_action(
   'gatherpress_email_batch_sent',
    function(
        string $type,
        array $payload,
        int $sent,
        array $cursor
    ) {
        // Your code here.
    },
    10,
    4
);
```

## Parameters

- *`string`* `$type` The mail type, e.g. `event` or `site_message`.
- *`array`* `$payload` Plain data the email was queued with.
- *`int`* `$sent` How many notifications this batch delivered.
- *`array`* `$cursor` Where this batch started.

## Files

- [includes/core/classes/class-mailer.php:693](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/class-mailer.php#L693)
```php
do_action( 'gatherpress_email_batch_sent', $type, $payload, $sent, $cursor )
```



[← All Hooks](Hooks.md)
