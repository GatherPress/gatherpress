# gatherpress_email_batch_sent


Fires after one batch of a GatherPress email is sent.

`$sent` counts the emails handed to `wp_mail()`, after the consent
check, so adding it up over every batch gives how many people the
email reached. The last batch can be empty, with `$sent` of 0: when
a batch fills up, the mailer runs one more to find out it was the last.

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
- *`int`* `$sent` How many emails this batch delivered.
- *`array`* `$cursor` Where this batch started.

## Files

- [includes/core/classes/class-mailer.php:562](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/class-mailer.php#L562)
```php
do_action( 'gatherpress_email_batch_sent', $type, $payload, $sent, $cursor )
```



[← All Hooks](Hooks.md)
