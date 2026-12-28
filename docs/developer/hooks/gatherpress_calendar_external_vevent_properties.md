# gatherpress_calendar_external_vevent_properties


Filters the property lines of an event's entry in iCal downloads and feeds.

Add, change or remove lines, such as a `CATEGORIES` line. Each is a
whole content line without its line break, and is folded afterwards.
Escape text values with `External::escape_ical_text()`. A repeating
event has an entry for each of its rules and times of day, with an
`RRULE` line, and for each occurrence with changes of its own, with a
`RECURRENCE-ID` line. Calendars find an entry again by its `UID`.

## Auto-generated Example

```php
add_filter(
   'gatherpress_calendar_external_vevent_properties',
    function(
        GatherPress\string[] $properties,
        int $post_id
    ) {
        // Your code here.
        return $properties;
    },
    10,
    2
);
```

## Parameters

- *`GatherPress\string[]`* `$properties` The property lines, without `BEGIN:VEVENT` and `END:VEVENT`.
- *`int`* `$post_id` The event post ID.

## Returns

`GatherPress\string[]` The property lines.

## Files

- [includes/core/classes/calendar/external/class-external.php:457](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/calendar/external/class-external.php#L457)
```php
apply_filters(
			'gatherpress_calendar_external_vevent_properties',
			$properties,
			$post->ID
		)
```



[← All Hooks](Hooks.md)
