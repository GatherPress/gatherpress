# gatherpress_datetime_format


This filter is documented in includes/core/classes/event/class-event.php

## Auto-generated Example

```php
add_filter(
   'gatherpress_datetime_format',
    function(
        string $format,
        string string,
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
- *`string`* `string` $which  Which datetime is being formatted, 'start' or 'end'. Other variable names: `$which`, `$start`
- *`bool`* `$local` Whether the datetime is rendered in local time rather than GMT.

## Files

- [includes/core/classes/event/class-event.php:640](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/class-event.php#L640)
```php
apply_filters( 'gatherpress_datetime_format', $format, $which, $local )
```

- [includes/core/classes/event/class-event.php:864](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/class-event.php#L864)
```php
apply_filters( 'gatherpress_datetime_format', $format, $which, $local )
```

- [includes/core/classes/event/class-occurrence.php:84](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/class-occurrence.php#L84)
```php
apply_filters( 'gatherpress_datetime_format', $format, 'start', true )
```



[← All Hooks](Hooks.md)
