# gatherpress_event_dates_carried


Filters whether what's bound to a repeating event's dates followed them over a schedule change.

Part of the schedule's write, so false or a WP_Error undoes it.

## Auto-generated Example

```php
add_filter(
   'gatherpress_event_dates_carried',
    function(
        bool true|WP_Error|false,
        int $post_id,
        array<string,,
        string|null
    ) {
        // Your code here.
        return true|WP_Error|false;
    },
    10,
    4
);
```

## Parameters

- *`bool`* `true|WP_Error|false` $carried  True so far, or why something couldn't follow. Other variable names: `$true`
- *`int`* `$post_id` The event post ID.
- `array<string,` string> $map      Each carried date's old ID to its new one. Empty when none moved. Other variable names: `$map`
- `string|null` $previous The first date's ID before the change. Other variable names: `$first_id`

## Returns

`true|WP_Error|false` True once everything followed, or false or a WP_Error to undo the write.

## Files

- [includes/core/classes/event/class-date-aliases.php:149](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/class-date-aliases.php#L149)
```php
apply_filters(
			'gatherpress_event_dates_carried',
			true,
			$post_id,
			$map,
			self::first_id( $previous, $post_id )
		)
```



[← All Hooks](Hooks.md)
