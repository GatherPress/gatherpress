# gatherpress_event_rule_max_times


Filters the most times of day a repeat rule accepts.

Every time of day adds work to each date lookup, so a page that
shows a series slows down as a rule gains times. Raise the limit
for events that need more showtimes a day, such as half-hour
slots. A rule with more times is invalid and adds no dates.

## Auto-generated Example

```php
add_filter(
   'gatherpress_event_rule_max_times',
    function( int $max_times ) {
        // Your code here.
        return $max_times;
    }
);
```

## Parameters

- *`int`* `$max_times` The most times of day, 24 by default.

## Returns

`int` The most times of day.

## Files

- [includes/core/classes/event/repeat/class-rule.php:1142](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/repeat/class-rule.php#L1142)
```php
apply_filters( 'gatherpress_event_rule_max_times', self::MAX_TIMES )
```



[← All Hooks](Hooks.md)
