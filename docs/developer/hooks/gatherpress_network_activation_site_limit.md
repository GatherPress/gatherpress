# gatherpress_network_activation_site_limit


Filters the most sites a network activation sets up from the browser.
Raise it on a host that allows long requests, so a larger network can
be activated from the Plugins screen instead of WP-CLI.

A network over the limit is not activated, and the network admin is
told to use WP-CLI. WP-CLI has no time limit, so there the limit starts
out unlimited (`PHP_INT_MAX`); change it only when `$is_cli` is false.

## Auto-generated Example

```php
add_filter(
   'gatherpress_network_activation_site_limit',
    function(
        int $limit,
        bool $is_cli
    ) {
        // Your code here.
        return $limit;
    },
    10,
    2
);
```

## Parameters

- *`int`* `$limit` The most sites to set up.
- *`bool`* `$is_cli` Whether WP-CLI runs the activation.

## Returns

`int` The most sites to set up.

## Files

- [includes/core/classes/class-setup.php:708](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/class-setup.php#L708)
```php
apply_filters(
			'gatherpress_network_activation_site_limit',
			$is_cli ? PHP_INT_MAX : self::NETWORK_ACTIVATION_SITE_LIMIT,
			$is_cli
		)
```



[← All Hooks](Hooks.md)
