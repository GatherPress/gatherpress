# gatherpress_calendar_projection_months


Filters how many months ahead a calendar shows a repeating event's occurrences.

Occurrences up to the occurrence index's horizon are stored. A calendar that
shows days past the horizon works the occurrences out from each event's
repeat rules when it is viewed, up to this far, and shows them as
projected occurrences, without links. Raise it to let people look further ahead,
or lower it so a crawler following a calendar's next link stops
sooner. A limit shorter than the horizon has no effect.

## Auto-generated Example

```php
add_filter(
   'gatherpress_calendar_projection_months',
    function( int $months ) {
        // Your code here.
        return $months;
    }
);
```

## Parameters

- *`int`* `$months` The number of months. Defaults to 60.

## Returns

`int` The number of months.

## Files

- [includes/core/classes/calendar/class-projection.php:287](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/calendar/class-projection.php#L287)
```php
apply_filters( 'gatherpress_calendar_projection_months', self::LIMIT_MONTHS )
```



[← All Hooks](Hooks.md)
