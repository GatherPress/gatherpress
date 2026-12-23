# gatherpress_timezone


This filter is documented in includes/core/classes/event/class-event.php

## Auto-generated Example

```php
add_filter(
   'gatherpress_timezone',
    function( $timezone ) {
        // Your code here.
        return $timezone;
    }
);
```

## Parameters

- `$timezone` Other variable names: `$get_name`

## Files

- [includes/core/classes/event/class-event.php:1002](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/class-event.php#L1002)
```php
apply_filters( 'gatherpress_timezone', $data['timezone'] )
```

- [includes/core/classes/event/class-occurrence.php:100](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/class-occurrence.php#L100)
```php
apply_filters( 'gatherpress_timezone', $zone->getName() )
```

- [includes/core/classes/event/class-current-occurrence.php:342](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/class-current-occurrence.php#L342)
```php
apply_filters( 'gatherpress_timezone', $occurrence['timezone'] )
```



[← All Hooks](Hooks.md)
