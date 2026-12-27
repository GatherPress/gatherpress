# gatherpress_email_completed


Fires after the last batch of a GatherPress email is sent.

## Auto-generated Example

```php
add_action(
   'gatherpress_email_completed',
    function(
        string $type,
        array $payload
    ) {
        // Your code here.
    },
    10,
    2
);
```

## Parameters

- *`string`* `$type` The mail type, e.g. `event` or `site_message`.
- *`array`* `$payload` Plain data the email was queued with.

## Files

- [includes/core/classes/class-mailer.php:708](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/class-mailer.php#L708)
```php
do_action( 'gatherpress_email_completed', $type, $payload )
```



[← All Hooks](Hooks.md)
