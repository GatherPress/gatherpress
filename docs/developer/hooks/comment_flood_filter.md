# comment_flood_filter

## Auto-generated Example

```php
add_filter(
   'comment_flood_filter',
    function(
        bool $false,
        $last,
        $now
    ) {
        // Your code here.
        return $false;
    },
    10,
    3
);
```

## Parameters

- *`bool`* `$false`
- `$last`
- `$now`

## Files

- [includes/core/classes/rsvp/class-form.php:898](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/rsvp/class-form.php#L898)
```php
apply_filters( 'comment_flood_filter', false, $last, $now )
```



[← All Hooks](Hooks.md)
