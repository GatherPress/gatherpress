# gatherpress_event_rules_max_count


Filters the most repeat rules one event can have.

Each schedule change adds rules and keeps the ones it ends, since
they hold the past occurrences, and every read and write of the schedule
handles all of them. A write that would leave more is refused.

## Auto-generated Example

```php
add_filter(
   'gatherpress_event_rules_max_count',
    function( int $max_rules ) {
        // Your code here.
        return $max_rules;
    }
);
```

## Parameters

- *`int`* `$max_rules` The most rules, 100 by default.

## Returns

`int` The most rules.

## Files

- [includes/core/classes/event/repeat/class-rules.php:1013](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/repeat/class-rules.php#L1013)
```php
apply_filters( 'gatherpress_event_rules_max_count', self::MAX_RULES )
```



[← All Hooks](Hooks.md)
