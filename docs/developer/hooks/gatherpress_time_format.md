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

- [includes/core/classes/rsvp/class-window.php:170](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/rsvp/class-window.php#L170)
```php
apply_filters( 'gatherpress_time_format', $settings->get( 'time_format' ) )
```

- [includes/core/classes/event/class-event.php:326](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/class-event.php#L326)
```php
apply_filters( 'gatherpress_time_format', $settings->get( 'time_format' ) )
```

- [includes/core/classes/event/occurrence/class-embed.php:248](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/occurrence/class-embed.php#L248)
```php
apply_filters( 'gatherpress_time_format', $settings->get( 'time_format' ) )
```

- [includes/core/classes/event/occurrence/class-occurrence.php:176](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/occurrence/class-occurrence.php#L176)
```php
apply_filters( 'gatherpress_time_format', $settings->get( 'time_format' ) )
```



[← All Hooks](Hooks.md)
