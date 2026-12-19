# gatherpress_query_loop_vars


This filter is documented in includes/core/classes/blocks/class-event-query.php

## Auto-generated Example

```php
add_filter(
   'gatherpress_query_loop_vars',
    function(
        array<string, mixed>,
        array<string,,
        bool $inherited,
         = null
    ) {
        // Your code here.
        return mixed>;
    },
    10,
    3
);
```

## Parameters

- *`array<string,`* `mixed>` $query_args  Arguments to be passed to WP_Query.
- `array<string,` mixed> $block_query The block's query attribute, or the Other variable names: `$attrs`, `$block_query`, `$request_params`, `$get_params`
- *`bool`* `$inherited` Whether the Query Loop inherits the main query.
- ``

## Returns

`array<string,` mixed> Arguments to be passed to WP_Query.

## Files

- [includes/core/classes/blocks/class-event-query.php:283](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/blocks/class-event-query.php#L283)
```php
apply_filters(
				'gatherpress_query_loop_vars',
				$query_args,
				$parsed_block['attrs']['query'],
				true,
			)
```

- [includes/core/classes/blocks/class-event-query.php:503](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/blocks/class-event-query.php#L503)
```php
apply_filters(
			'gatherpress_query_loop_vars',
			$query_args,
			$block_query,
			false
		)
```

- [includes/core/classes/blocks/class-event-query.php:723](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/blocks/class-event-query.php#L723)
```php
apply_filters(
			'gatherpress_query_loop_vars',
			$custom_args,
			$request_params,
			false,
		)
```

- [includes/core/classes/blocks/class-calendar-query.php:664](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/blocks/class-calendar-query.php#L664)
```php
apply_filters( 'gatherpress_query_loop_vars', $query_args, $block_query, false )
```

- [includes/core/classes/class-shadow-source.php:172](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/class-shadow-source.php#L172)
```php
apply_filters(
			'gatherpress_query_loop_vars',
			$custom_args,
			$request->get_params(),
			false
		)
```



[← All Hooks](Hooks.md)
