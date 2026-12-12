# gatherpress_datetime_format


Filters the format an event's datetime is rendered with.

Applies to every context an event date is shown in, since they
all format through this method: the singular event, an archive,
the Event Date block and a query loop alike. The machine-readable
ISO accessors bypass it, so a format filter cannot alter the
datetime attribute values.

## Auto-generated Example

```php
add_filter(
   'gatherpress_datetime_format',
    function(
        string $format,
        string $start,
        bool $local
    ) {
        // Your code here.
        return $format;
    },
    10,
    3
);
```

## Parameters

- *`string`* `$format` The PHP date format.
- *`string`* `$start` Other variable names: `string $which  Which datetime is being formatted, 'start' or 'end'.`, `$which`
- *`bool`* `$local` Whether the datetime is rendered in local time rather than GMT.

## Files

- [includes/core/classes/event/class-occurrence.php:90](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/class-occurrence.php#L90)
```php
apply_filters( 'gatherpress_datetime_format', $format, 'start', true )
```

- [includes/core/classes/event/class-event.php:652](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/class-event.php#L652)
```php
apply_filters( 'gatherpress_datetime_format', $format, $which, $local )
```

- [includes/core/classes/event/class-event.php:851](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/class-event.php#L851)
```php
apply_filters( 'gatherpress_datetime_format', $format, $which, $local )
```



[← All Hooks](Hooks.md)
