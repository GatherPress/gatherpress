# gatherpress_date_format


This filter is documented in includes/core/classes/event/class-event.php

## Auto-generated Example

```php
add_filter(
   'gatherpress_date_format',
    function( $get ) {
        // Your code here.
        return $get;
    }
);
```

## Parameters

- `$get`

## Files

- [includes/core/classes/rsvp/class-window.php:156](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/rsvp/class-window.php#L156)
```php
apply_filters( 'gatherpress_date_format', $settings->get( 'date_format' ) )
```

- [includes/core/classes/event/class-event.php:311](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/class-event.php#L311)
```php
apply_filters( 'gatherpress_date_format', $settings->get( 'date_format' ) )
```

- [includes/core/classes/event/class-occurrence.php:75](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/class-occurrence.php#L75)
```php
apply_filters( 'gatherpress_date_format', $settings->get( 'date_format' ) )
```



[← All Hooks](Hooks.md)
