# gatherpress_event_occurrence_index_horizon


Filters how many months ahead repeating events are indexed for queries.

Lists and calendars show a repeating event's dates up to this far
ahead. A longer horizon stores more rows; dates beyond it still
resolve by key for per-date pages, show on calendars as projected dates, and
take no RSVPs until the horizon reaches them. The Repeat schedule
panel's change preview lists dates this far ahead of the first date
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

- [includes/core/classes/event/class-occurrence-index.php:1200](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/class-occurrence-index.php#L1200)
```php
apply_filters( 'gatherpress_event_occurrence_index_horizon', self::HORIZON_MONTHS )
```



[← All Hooks](Hooks.md)
