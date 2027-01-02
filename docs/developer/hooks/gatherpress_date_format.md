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

- [includes/core/classes/event/class-event.php:325](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/class-event.php#L325)
```php
apply_filters( 'gatherpress_date_format', $settings->get( 'date_format' ) )
```

- [includes/core/classes/event/occurrence/class-embed.php:241](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/occurrence/class-embed.php#L241)
```php
apply_filters( 'gatherpress_date_format', $settings->get( 'date_format' ) )
```

- [includes/core/classes/event/occurrence/class-occurrence.php:172](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/occurrence/class-occurrence.php#L172)
```php
apply_filters( 'gatherpress_date_format', $settings->get( 'date_format' ) )
```



[← All Hooks](Hooks.md)
