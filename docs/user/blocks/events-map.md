# Events Map block

The **Events Map** block shows upcoming events with a public location on one map, with a list of the same events below it.

1. Add the block to any page or template.
2. Optionally set a **default latitude and longitude**. With a default location the nearest events come first. Without one, the soonest events come first.
3. Choose how many events to show (1 to 100) and how tall the map is.

Notes:

- Only upcoming events whose venue is public are shown. Events without coordinates, and events with a password, are left out.
- The map uses OpenStreetMap tiles through Leaflet, whatever the map platform setting says. Visitors without JavaScript get the list only.
- The block looks at the next 500 upcoming events. Developers can change this with the `gatherpress_events_map_max_events` filter.
- A button for the visitor's own position is not part of this block yet.
