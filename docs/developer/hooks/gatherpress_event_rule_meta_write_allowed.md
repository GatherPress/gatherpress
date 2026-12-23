# gatherpress_event_rule_meta_write_allowed


Filters whether rule meta may be written directly, outside the `Rules` write methods.

Rules should change through `Rules::replace()`, `change_from()` and
`stop()`, which keep past occurrences. Importers that copy meta as it was
exported, such as the WordPress Importer, are let through by default.

## Auto-generated Example

```php
add_filter(
   'gatherpress_event_rule_meta_write_allowed',
    function(
        bool $allowed,
        int $object_id
    ) {
        // Your code here.
        return $allowed;
    },
    10,
    2
);
```

## Parameters

- *`bool`* `$allowed` Whether the write is allowed. Defaults to true while `WP_IMPORTING` is set.
- *`int`* `$object_id` The post ID.

## Returns

`bool` Whether the write is allowed.

## Files

- [includes/core/classes/event/repeat/class-rules.php:659](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/repeat/class-rules.php#L659)
```php
apply_filters(
			'gatherpress_event_rule_meta_write_allowed',
			defined( 'WP_IMPORTING' ) && WP_IMPORTING,
			$object_id
		)
```



[← All Hooks](Hooks.md)
