# gatherpress_time_format


This filter is documented in includes/core/classes/event/class-event.php

## Auto-generated Example

```php
add_filter(
   'gatherpress_time_format',
    function( $get ) {
        // Your code here.
        return $get;
    }
);
```

## Parameters

- `$get`

## Files

- [includes/core/classes/event/class-event.php:312](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/class-event.php#L312)
```php
apply_filters( 'gatherpress_time_format', $settings->get( 'time_format' ) )
```

- [includes/core/classes/event/class-occurrence.php:79](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/class-occurrence.php#L79)
```php
apply_filters( 'gatherpress_time_format', $settings->get( 'time_format' ) )
```

- [includes/core/classes/rsvp/class-rsvp.php:1306](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/rsvp/class-rsvp.php#L1306)
```php
apply_filters( 'gatherpress_time_format', $settings->get( 'time_format' ) )
```



[← All Hooks](Hooks.md)
