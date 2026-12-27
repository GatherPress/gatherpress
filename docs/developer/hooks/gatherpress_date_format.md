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

- [includes/core/classes/event/class-event.php:313](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/class-event.php#L313)
```php
apply_filters( 'gatherpress_date_format', $settings->get( 'date_format' ) )
```

- [includes/core/classes/event/occurrence/class-occurrence.php:122](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/occurrence/class-occurrence.php#L122)
```php
apply_filters( 'gatherpress_date_format', $settings->get( 'date_format' ) )
```

- [includes/core/classes/event/occurrence/class-embed.php:241](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/occurrence/class-embed.php#L241)
```php
apply_filters( 'gatherpress_date_format', $settings->get( 'date_format' ) )
```

- [includes/core/classes/rsvp/class-window.php:156](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/rsvp/class-window.php#L156)
```php
apply_filters( 'gatherpress_date_format', $settings->get( 'date_format' ) )
```



[← All Hooks](Hooks.md)
