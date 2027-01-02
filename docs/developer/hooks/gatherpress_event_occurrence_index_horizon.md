# gatherpress_event_occurrence_index_horizon


Filters how many months ahead repeating events are indexed for queries.

Lists and calendars show a repeating event's occurrences up to this far
ahead. A longer horizon stores more rows; occurrences beyond it still
resolve by recurrence ID for per-occurrence pages, show on calendars as projected occurrences, and
take no RSVPs until the horizon reaches them. The Repeat schedule
panel's change preview lists occurrences this far ahead of the first occurrence
it compares.

## Auto-generated Example

```php
add_filter(
   'gatherpress_event_occurrence_index_horizon',
    function( int $months ) {
        // Your code here.
        return $months;
    }
);
```

## Parameters

- *`int`* `$months` The number of months. Defaults to 12.

## Returns

`int` The number of months, at least 1.

## Files

- [includes/core/classes/event/occurrence/class-index.php:1493](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/occurrence/class-index.php#L1493)
```php
apply_filters( 'gatherpress_event_occurrence_index_horizon', self::HORIZON_MONTHS )
```



[← All Hooks](Hooks.md)
