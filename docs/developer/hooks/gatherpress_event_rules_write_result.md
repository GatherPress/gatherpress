# gatherpress_event_rules_write_result


Filters whether what's bound to an event's occurrences followed a write of its repeat rules.

Runs inside the write's transaction, so false or a WP_Error undoes
the write, the rules and whatever followed them together.


the whole schedule was replaced.

## Auto-generated Example

```php
add_filter(
   'gatherpress_event_rules_write_result',
    function(
        bool true|WP_Error|false,
        int $post_id,
        GatherPress\Rule[] $previous,
        string $from = null
    ) {
        // Your code here.
        return true|WP_Error|false;
    },
    10,
    4
);
```

## Parameters

- *`bool`* `true|WP_Error|false` $carried  True so far, or why something couldn't follow. Other variable names: `$true`
- *`int`* `$post_id` The event post ID.
- *`GatherPress\Rule[]`* `$previous` The rules before the write.
- *`string|null`* `$from` The first local date the change applies to, as `Y-m-d`, or null when

## Returns

`true|WP_Error|false` True once everything followed, or false or a WP_Error to undo the write.

## Files

- [includes/core/classes/event/repeat/class-rules.php:647](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/repeat/class-rules.php#L647)
```php
apply_filters(
			'gatherpress_event_rules_write_result',
			true,
			(int) ( $this->event->post->ID ?? 0 ),
			$previous,
			$from?->format( Rule::DATE_FORMAT )
		)
```



[← All Hooks](Hooks.md)
