# gatherpress_event_logistics_change_fields


Filters which changes to an event count.

Return fewer keys to ignore some changes. A key that was not found
is ignored, so this filter cannot report a change that did not happen.


`datetime_end`, `timezone`, `venue`, `status`.
a status change that does not count by default.

## Auto-generated Example

```php
add_filter(
   'gatherpress_event_logistics_change_fields',
    function(
        GatherPress\string[] $keys,
        GatherPress\string[] $found,
        int
    ) {
        // Your code here.
        return $keys;
    },
    10,
    3
);
```

## Parameters

- *`GatherPress\string[]`* `$keys` The changes since the last message that count: `datetime_start`,
- *`GatherPress\string[]`* `$found` Every value that changed since the last message, including
- `int` $post_id The event post ID, or an occurrence's override, a child of the event. Other variable names: `$post_id`

## Files

- [includes/core/classes/event/class-change.php:787](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/class-change.php#L787)
```php
apply_filters( 'gatherpress_event_logistics_change_fields', $keys, $found, $post_id )
```



[← All Hooks](Hooks.md)
