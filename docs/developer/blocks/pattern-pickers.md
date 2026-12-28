# Pattern pickers

Several GatherPress blocks open a pattern picker on insert, a placeholder UI with a
**Choose** button that surfaces a modal of named starter layouts. The picker is
powered by the reusable [`PatternPicker`](../../../src/components/PatternPicker/)
component and each consuming block exposes a JS filter so third parties can register
their own patterns without forking the block.

## RSVP Response: `gatherpress.rsvpResponsePatterns`

Filters the array of starter patterns shown in the RSVP Response block's
picker. Each entry is an object:

| Key | Type | Description |
|---|---|---|
| `name` | `string` | Stable identifier. Use a plugin namespace, e.g. `my-plugin/compact`. |
| `title` | `string` | Translated, human-readable label shown beneath the preview thumbnail. |
| `description` | `string` | Translated sentence-length summary. Surfaced for screen readers. |
| `template` | `Array` | `InnerBlocks` tuple tree (`[ blockName, attributes, innerBlocks ]`), used to seed the block when the pattern is picked. |

The bundled default (_Attendee Grid with Filter_) is the only entry registered
out of the box. Add your own:

```js
import { addFilter } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';

addFilter(
    'gatherpress.rsvpResponsePatterns',
    'my-plugin/extra-rsvp-pattern',
    ( patterns ) => [
        ...patterns,
        {
            name: 'my-plugin/compact',
            title: __( 'Compact', 'my-plugin' ),
            description: __(
                'Avatar grid only, no status filter.',
                'my-plugin'
            ),
            template: [
                [
                    'core/group',
                    { layout: { type: 'grid', columns: 3 } },
                    [ [ 'gatherpress/rsvp-template', {} ] ],
                ],
            ],
        },
    ]
);
```

### Auto-loaded RSVP Response instances

The RSVP Response block seeded into a new event post (via the
`gatherpress/event-with-rsvp` starter pattern surfaced in the new-event chooser
modal) carries `patternPicked: true` so the picker is suppressed and the block seeds
the default template directly. Authors can still swap layouts via the block toolbar's
**Choose pattern** action. That opens the same modal your filter contributes to.

### Swapping the auto-loaded template: `gatherpress.rsvpResponseDefaultTemplate`

To change what auto-loaded instances seed (without going through the picker
flow), filter the default template directly. The filter receives an
`InnerBlocks` tuple tree and must return one of the same shape:

```js
import { addFilter } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';

addFilter(
    'gatherpress.rsvpResponseDefaultTemplate',
    'my-plugin/swap-rsvp-default',
    () => [
        [
            'core/group',
            { layout: { type: 'grid', columns: 3 } },
            [ [ 'gatherpress/rsvp-template', {} ] ],
        ],
    ]
);
```

This only affects the auto-loaded path. Manual inserts still go through the
picker, which is filtered separately via `gatherpress.rsvpResponsePatterns`.

## RSVP Form: `gatherpress.rsvpFormPatterns`

Same shape as RSVP Response. Filters the array of starter patterns shown in
the RSVP Form block's picker. Each entry is `{ name, title, description, template }`.

The bundled default (_Standard RSVP Form_) is the only entry registered out
of the box. Add your own:

```js
import { addFilter } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';

addFilter(
    'gatherpress.rsvpFormPatterns',
    'my-plugin/extra-rsvp-form',
    ( patterns ) => [
        ...patterns,
        {
            name: 'my-plugin/minimal',
            title: __( 'Minimal', 'my-plugin' ),
            description: __(
                'Name + email + submit only.',
                'my-plugin'
            ),
            template: [
                /* ...InnerBlocks tuples... */
            ],
        },
    ]
);
```

### Swapping the RSVP Form auto-loaded template: `gatherpress.rsvpFormDefaultTemplate`

Parallel to `gatherpress.rsvpResponseDefaultTemplate`. Filters the template seeded
into auto-loaded RSVP Form blocks (currently a no-op since the block isn't
auto-included by the event post type's `template` arg, but kept for parity in case
future patterns add it).

## Venue: `gatherpress.venuePatterns`

Same shape as RSVP Response and RSVP Form. Filters the array of starter
patterns shown in the Venue block's picker. Each entry is
`{ name, title, description, template }`.

Two patterns ship by default, both always available in the chooser:

- **Venue Details with Title**: prepends a `core/post-title` to the
  address + phone + website + map. Default for event posts (the title
  names the event hosting the venue).
- **Venue Details**: the same address + phone + website + map without a
  title. Default for venue posts (the host post itself names the venue).

Authors can pick either regardless of host post type. The auto-load just picks the
context-appropriate one when the picker is suppressed.

The second callback argument is the **host post type**. The post type of the post
being edited (resolved from block context, falling back to the editor's current post
type). Branch on it to scope a pattern to a specific host (e.g. only on a companion
plugin's `production` post type) without affecting the standard event/venue picker.

```js
import { addFilter } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';

addFilter(
    'gatherpress.venuePatterns',
    'my-plugin/extra-venue-pattern',
    ( patterns, hostPostType ) => {
        if ( 'production' !== hostPostType ) {
            return patterns;
        }
        return [
            ...patterns,
            {
                name: 'my-plugin/map-only',
                title: __( 'Map only', 'my-plugin' ),
                description: __(
                    'Just the embedded venue map, no contact details.',
                    'my-plugin'
                ),
                template: [ [ 'gatherpress/map' ] ],
            },
        ];
    }
);
```

### Auto-loaded venue instances

Two paths seed the picker as already-picked:

- The `gatherpress/event-with-rsvp` starter pattern (surfaced in the new-event
  chooser modal) includes `gatherpress/venue` with `patternPicked: true`. Picking it
  from the modal pre-populates the with-title venue layout.
- The `gatherpress/venue-with-map` starter pattern (surfaced in the new-venue chooser
  modal) carries the same `patternPicked: true`. Picking it pre-populates the
  without-title layout.

Manual venue inserts on other post types still hit the picker.

### Swapping the venue auto-loaded template: `gatherpress.venueDefaultTemplate`

Parallel to the RSVP Response/Form variants. Filters the template seeded
into auto-loaded Venue blocks. Receives the context-resolved template
(with-title or without-title).

## RSVP: `gatherpress.rsvpPatterns`

The RSVP block carries an inner-block template for each RSVP status
(`no_status`, `attending`, `waiting_list`, `not_attending`, `past`, `canceled`,
`not_open_yet`, `closed`), that get serialized into the `serializedInnerBlocks` attribute. A pattern entry therefore has
a richer shape than the other blocks: alongside `template` (used for the modal's
`<BlockPreview>` thumbnail and as the initial active inner blocks), it exposes
`statusTemplates` (a map of status → template tuple tree), that the RSVP-specific
pick handler uses to seed every status at once. A status an entry leaves out
gets its default template.

The bundled default (_RSVP Button with Modal_) is the only entry registered
out of the box. Add your own:

```js
import { addFilter } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';

addFilter(
    'gatherpress.rsvpPatterns',
    'my-plugin/extra-rsvp-pattern',
    ( patterns ) => [
        ...patterns,
        {
            name: 'my-plugin/text-rsvp',
            title: __( 'Text-only RSVP', 'my-plugin' ),
            description: __(
                'Link-style RSVP per status, no button.',
                'my-plugin'
            ),
            // Used by the modal preview + active inner blocks on insert.
            template: [ /* no_status tree */ ],
            // Seeded into serializedInnerBlocks for every status.
            statusTemplates: {
                no_status: [ /* ... */ ],
                attending: [ /* ... */ ],
                waiting_list: [ /* ... */ ],
                not_attending: [ /* ... */ ],
                past: [ /* ... */ ],
                canceled: [ /* ... */ ],
                not_open_yet: [ /* ... */ ],
                closed: [ /* ... */ ],
            },
        },
    ]
);
```

### Auto-loaded RSVP instances

The RSVP block seeded into a new event post (via the
`gatherpress/event-with-rsvp` starter pattern surfaced in the new-event
chooser modal) carries `patternPicked: true` so the picker is suppressed
and the existing hydration `useEffect` seeds the default status templates
directly.

### Swapping the RSVP auto-loaded bundle: `gatherpress.rsvpDefaultStatusTemplates`

Parallel to the other auto-load filters, but receives the **per-status template map**
rather than a single template, the RSVP block's hydration logic loops over its keys
to populate `serializedInnerBlocks`.

## Occurrence Selector: `gatherpress.occurrenceSelectorPatterns`

Same shape as RSVP Response. Filters the array of starter patterns shown in the Occurrence
Selector block's picker. Each entry is `{ name, title, description, template }`.

Four patterns ship by default: _Scrolling cards_, _Wrapping row_, _List_ and _Grid_.
A pattern needs a `core/group` that holds a `gatherpress/occurrence-template`. The template
renders one element per occurrence without a wrapper, so the Group's layout arranges the occurrences:

```js
import { addFilter } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';

addFilter(
    'gatherpress.occurrenceSelectorPatterns',
    'my-plugin/two-columns',
    ( patterns ) => [
        ...patterns,
        {
            name: 'my-plugin/two-columns',
            title: __( 'Two columns', 'my-plugin' ),
            description: __( 'Dates in two columns.', 'my-plugin' ),
            template: [
                [
                    'core/group',
                    { layout: { type: 'grid', columnCount: 2 } },
                    [ [ 'gatherpress/occurrence-template', {} ] ],
                ],
            ],
        },
    ]
);
```

The picker shows whenever the block has no inner blocks, so it has no `patternPicked`
attribute.

## Adding a picker to a new block

The picker component lives at [`src/components/PatternPicker/`](../../../src/components/PatternPicker/)
and is exported as the default plus a named `PatternChooserModal` export for
toolbar-driven re-opens. See the RSVP Response wiring at
[`src/blocks/rsvp-response/edit.js`](../../../src/blocks/rsvp-response/edit.js)
for the canonical integration: a `patternPicked` boolean attribute on the
block, a `useSelect` for inner-block count, the picker render gated on
`! patternPicked && 0 === innerBlockCount`, and a `BlockControls` toolbar
entry that re-opens `<PatternChooserModal>` for already-populated blocks.
