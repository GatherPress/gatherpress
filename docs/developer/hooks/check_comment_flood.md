# check_comment_flood

## Auto-generated Example

```php
add_action(
   'check_comment_flood',
    function(
        $ip,
        $email,
        $date,
        bool $true
    ) {
        // Your code here.
    },
    10,
    4
);
```

## Parameters

- `$ip`
- `$email`
- `$date`
- *`bool`* `$true`

## Files

- [includes/core/classes/rsvp/class-form.php:847](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/rsvp/class-form.php#L847)
```php
do_action( 'check_comment_flood', $ip, $email, $date, true )
```



[← All Hooks](Hooks.md)
