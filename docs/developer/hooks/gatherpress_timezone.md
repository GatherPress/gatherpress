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

- [includes/core/classes/event/class-event.php:1004](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/class-event.php#L1004)
```php
apply_filters( 'gatherpress_timezone', $data['timezone'] )
```

- [includes/core/classes/event/occurrence/class-occurrence.php:121](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/occurrence/class-occurrence.php#L121)
```php
apply_filters( 'gatherpress_timezone', $zone->getName() )
```

- [includes/core/classes/event/occurrence/class-current.php:343](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/occurrence/class-current.php#L343)
```php
apply_filters( 'gatherpress_timezone', $occurrence['timezone'] )
```



[← All Hooks](Hooks.md)
