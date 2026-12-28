# gatherpress_email_queued


Fires after a GatherPress email is queued.

No recipient has been looked up yet: they are found batch by
batch when the job runs. Lets a plugin keep a record of the
email from the moment it is queued.

## Auto-generated Example

```php
add_action(
   'gatherpress_email_queued',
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

- [includes/core/classes/class-mailer.php:557](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/class-mailer.php#L557)
```php
do_action( 'gatherpress_email_queued', $type, $payload )
```



[← All Hooks](Hooks.md)
