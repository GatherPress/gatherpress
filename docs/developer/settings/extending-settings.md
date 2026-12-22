# Extending Settings

This guide shows how to add custom settings to GatherPress from a companion plugin or theme.

## Adding a New Settings Tab

Create a class that extends `GatherPress\Core\Settings\Base`:

```php
<?php

namespace My_Plugin\Settings;

use GatherPress\Core\Settings\Base;
use GatherPress\Core\Traits\Singleton;

class Notifications extends Base {
    use Singleton;

    protected function get_slug(): string {
        return 'notifications';
    }

    protected function get_name(): string {
        return __( 'Notifications', 'my-plugin' );
    }

    protected function get_priority(): int {
        return 5; // Lower = earlier in tab order.
    }

    protected function get_sections(): array {
        return array(
            'email' => array(
                'name'        => __( 'Email Settings', 'my-plugin' ),
                'description' => __( 'Configure email notifications.', 'my-plugin' ),
                'options'     => array(
                    'notify_on_rsvp' => array(
                        'labels' => array(
                            'name' => __( 'RSVP Notifications', 'my-plugin' ),
                        ),
                        'field'  => array(
                            'label'   => __( 'Send email when someone RSVPs.', 'my-plugin' ),
                            'type'    => 'checkbox',
                            'options' => array(
                                'default' => false,
                            ),
                        ),
                    ),
                    'admin_email' => array(
                        'labels' => array(
                            'name' => __( 'Admin Email', 'my-plugin' ),
                        ),
                        'field'  => array(
                            'label'   => __( 'Email address for notifications.', 'my-plugin' ),
                            'type'    => 'text',
                            'size'    => 'regular',
                            'options' => array(
                                'default' => '',
                            ),
                        ),
                    ),
                ),
            ),
        );
    }
}
```

Then instantiate it in your plugin:

```php
add_action( 'plugins_loaded', function() {
    if ( class_exists( 'GatherPress\Core\Settings\Base' ) ) {
        My_Plugin\Settings\Notifications::get_instance();
    }
});
```

Your tab will appear in the GatherPress settings page, and your options are automatically:

- Stored in the shared `gatherpress_settings` option
- Sanitized based on field type
- Included in import/export, unless the option opts out (see [exportable and importable](#exportable-and-importable))
- Stripped when matching their defaults

## Reading and Writing Your Custom Settings

```php
use GatherPress\Core\Settings;

$settings = Settings::get_instance();

// Read.
$notify = $settings->get( 'notify_on_rsvp' ); // false (default)
$email  = $settings->get( 'admin_email' );     // '' (default)

// Write. Values matching the default are automatically removed.
$settings->set( 'notify_on_rsvp', true );
```

## Field Types

### checkbox

Boolean toggle. Sanitized to `(bool)`.

```php
'my_option' => array(
    'labels' => array( 'name' => __( 'Label', 'my-plugin' ) ),
    'field'  => array(
        'label'   => __( 'Description shown next to the checkbox.', 'my-plugin' ),
        'type'    => 'checkbox',
        'options' => array( 'default' => false ),
    ),
),
```

### text

Text input. Sanitized with `sanitize_text_field()`.

```php
'my_option' => array(
    'labels' => array( 'name' => __( 'Label', 'my-plugin' ) ),
    'field'  => array(
        'label'   => __( 'Description shown above the input.', 'my-plugin' ),
        'type'    => 'text',
        'size'    => 'regular', // 'small', 'regular', or 'large'.
        'options' => array( 'default' => 'default value' ),
    ),
),
```

### number

Numeric input. Sanitized with `intval()`.

```php
'my_option' => array(
    'labels' => array( 'name' => __( 'Label', 'my-plugin' ) ),
    'field'  => array(
        'label'   => __( 'Description.', 'my-plugin' ),
        'type'    => 'number',
        'size'    => 'small',
        'options' => array(
            'default' => 10,
            'min'     => '1',
            'max'     => '100',
        ),
    ),
),
```

### select

Dropdown. Sanitized with `sanitize_text_field()`.

```php
'my_option' => array(
    'labels' => array( 'name' => __( 'Label', 'my-plugin' ) ),
    'field'  => array(
        'label'   => __( 'Description.', 'my-plugin' ),
        'type'    => 'select',
        'options' => array(
            'default' => 'option_a',
            'items'   => array(
                'option_a' => __( 'Option A', 'my-plugin' ),
                'option_b' => __( 'Option B', 'my-plugin' ),
            ),
        ),
    ),
),
```

### autocomplete

Dynamic search field for selecting posts or users. Value stored as JSON string.

```php
'my_option' => array(
    'labels' => array( 'name' => __( 'Label', 'my-plugin' ) ),
    'field'  => array(
        'type'    => 'autocomplete',
        'options' => array(
            'type'    => 'user', // or 'page'.
            'label'   => __( 'Select users', 'my-plugin' ),
            'limit'   => 5,
            'default' => '[]',
        ),
    ),
),
```

## Field Config Options

### Preview

Add a live preview below text fields. Create a template in `includes/templates/admin/settings/partials/`:

```php
'field' => array(
    'type'    => 'text',
    'options' => array( 'default' => 'Y-m-d' ),
    'preview' => array(
        'template' => 'my-preview', // Renders partials/my-preview.php.
        'custom'   => 'extra data', // Passed to the template.
    ),
),
```

### Rewrite

Flag fields that affect permalink structure. When these change, rewrite rules are automatically flushed:

```php
'field' => array(
    'type'    => 'text',
    'rewrite' => true,
    'options' => array( 'default' => 'my-slug' ),
),
```

### show_if (conditional visibility)

Show a field only when one or more controlling fields hold a specific value, which is useful for "this setting only matters when that other setting is on" relationships. For example, hiding the Google Maps API Key field unless Google is the selected map provider.

`show_if` is a sibling of `field`, not nested inside it. It maps controlling field keys to expected values:

```php
'google_maps_api_key' => array(
    'labels'      => array( 'name' => __( 'Google Maps API Key', 'my-plugin' ) ),
    'description' => __( 'Required when Google Maps is selected.', 'my-plugin' ),
    'field'       => array(
        'type'    => 'text',
        'size'    => 'regular',
        'options' => array( 'default' => '' ),
    ),
    'show_if'     => array(
        'map_platform' => 'google',
    ),
),
```

#### Match semantics

- **Scalar value**: string equality after casting. `'map_platform' => 'google'` matches when the controlling field's current value (coerced to string) equals `'google'`.
- **Array of values**: OR within one key. `'map_platform' => array( 'google', 'mapbox' )` matches when the current value is either.
- **Negation**: `array( 'not' => value )` or `array( 'not' => array( … ) )`. The inverse: show when the current value is **not** (one of) the given value(s). Useful for "show unless disabled" without enumerating every enabled variant.
- **Multiple keys**: AND across keys. Every entry in the `show_if` array must be satisfied for the field to be visible.

```php
'show_if' => array(
    'map_platform'    => array( 'google', 'mapbox' ),
    'map_render_mode' => 'interactive',
),
```

The negation form is what the RSVP settings page uses to hide the mode-dependent fields whenever RSVP Mode is `disabled`, rather than listing `enabled`, `per_event_enabled`, `per_event_disabled`, so the intent reads directly and a future mode doesn't silently fall out of the condition:

```php
'show_if' => array(
    'rsvp_mode' => array( 'not' => 'disabled' ),
),
```

Negating an empty value shows a field only once another one has something in it, such as the RSVP window's unit, which hides until its number is filled in: `'rsvp_opens_before' => array( 'not' => '' )`.

The negation form is available since 0.35.0.

#### Hidden ≠ cleared

Hiding a field is purely visual. Its stored value is **never** dropped just because the field is currently hidden. If a user enters a Google Maps API key, switches the platform to OSM, and saves, the key remains in the `gatherpress_settings` option. Switching back to Google reveals the field with its prior value intact.

This works because (a) the field row is hidden via CSS, so the input still posts its value, and (b) the save path merges submitted input with the previously stored options. Any field key not in POST keeps its existing value.

#### Constraints (v1)

- **Same page only.** The controlling field must live on the same settings tab as the dependent field.
- **Single controller per key.** Each option key on a settings page renders one input; that's the input the JS will resolve.
- **Comparisons are string-based.** Booleans and numbers are coerced to string before comparing.
- **A checkbox controller compares on what it submits**, not on its `checked` property: `'1'` when it is on and `''` when it is off. PHP stores a checkbox as a bool and compares `(string) $value`, and the JS reports the same two values so both sides agree. To show a field only while a toggle is off, declare `'my_toggle' => ''`.

### exportable and importable

Settings travel between sites through the export and import on the Tools tab. Two flags, both siblings of `field` and both on unless the declaration says otherwise, take an option out of that.

`'exportable' => false` leaves the value out of an export, for something that describes this one site and should not be handed around in a file. It implies the other flag: a value that may not leave here has no business being written into it by a file either.

`'importable' => false` is the narrower one, for a value worth reading in an export but never worth applying on the way back in.

```php
'uninstall_events' => array(
    'labels'     => array( 'name' => __( 'Events', 'my-plugin' ) ),
    'field'      => array(
        'type'    => 'checkbox',
        'options' => array( 'default' => false ),
    ),
    'exportable' => false,
),
```

An import skips these keys and reports them separately from keys it does not recognize, because the two mean different things to whoever reads the result, and the Tools tab says so rather than calling a refusal an unknown key.

Reach for this when the harm of setting an option by accident outweighs the convenience of carrying it between sites. GatherPress uses it for the Uninstall tab. Every other setting shows its effect as soon as it is wrong, so a bad import is visible; a switch that only acts when the plugin is deleted does nothing until much later, possibly for somebody who never ran the import, and what it removes is gone.

## Key Uniqueness

All option keys must be globally unique across all tabs and sections. If two extensions register the same key, an admin error notice is displayed:

> GatherPress: Duplicate settings keys found: my_option. Each key must be unique.

Use a prefix for your keys to avoid collisions (e.g., `myplugin_notify_on_rsvp`).

## Custom (Non-Form) Tabs

For tabs that need custom UI instead of the standard settings form (like the Tools or Credits tabs), hook into `gatherpress_settings_section` at priority 9:

```php
protected function setup_hooks(): void {
    parent::setup_hooks();

    add_action( 'gatherpress_settings_section', array( $this, 'settings_section' ), 9 );
}

public function settings_section( string $page ): void {
    if ( Utility::unprefix_key( $page ) === $this->slug ) {
        remove_action(
            'gatherpress_settings_section',
            array( Settings::get_instance(), 'render_settings_form' )
        );

        // Render your custom template.
        Utility::render_template( '/path/to/your/template.php', array(), true );
    }
}
```

## Related Hooks

- [`gatherpress_sub_pages`](../hooks/gatherpress_sub_pages.md) -- Filter to modify the sub-pages array directly
- [`gatherpress_roles`](../hooks/gatherpress_roles.md) -- Filter to add custom roles to the Roles tab
