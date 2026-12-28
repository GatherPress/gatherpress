# gatherpress_event_rules_refusal


Filters why an event's repeat rules can't be saved, so what's bound to its occurrences can refuse to lose
them.

## Auto-generated Example

```php
add_filter(
   'gatherpress_event_rules_refusal',
    function(
        WP_Error|null,
        int $post_id,
        array<int, array<string,
    ) {
        // Your code here.
        return WP_Error|null;
    },
    10,
    3
);
```

## Parameters

- `WP_Error|null` $refusal Why the rules can't be saved, or null when they can. Other variable names: `$refusal`
- *`int`* `$post_id` The event post ID.
- *`array<int,`* `array<string,` mixed>> $rows    The rules to save, as meta rows.

## Returns

`WP_Error|null` Why the rules can't be saved, or null when they can.

## Files

- [includes/core/classes/event/repeat/class-rules.php:1048](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/repeat/class-rules.php#L1048)
```php
apply_filters( 'gatherpress_event_rules_refusal', $refusal, $post_id, $rows )
```



[← All Hooks](Hooks.md)
