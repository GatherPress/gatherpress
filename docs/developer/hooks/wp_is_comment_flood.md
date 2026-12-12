# wp_is_comment_flood

## Auto-generated Example

```php
add_filter(
   'wp_is_comment_flood',
    function(
        bool $false,
        $ip,
        $email,
        $date,
        bool $true
    ) {
        // Your code here.
        return $false;
    },
    10,
    5
);
```

## Parameters

- *`bool`* `$false`
- `$ip`
- `$email`
- `$date`
- *`bool`* `$true`

## Files

- [includes/core/classes/rsvp/class-form.php:850](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/rsvp/class-form.php#L850)
```php
apply_filters( 'wp_is_comment_flood', false, $ip, $email, $date, true )
```



[← All Hooks](Hooks.md)
