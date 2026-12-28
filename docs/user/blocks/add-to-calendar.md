# Add to Calendar block

Gives visitors a way to put the event into their own calendar. It renders as a dropdown labeled **Add to calendar** with these choices:

- **Google Calendar**, which opens Google Calendar with the event prefilled
- **iCal**, which downloads an `.ics` file
- **Outlook**, the same `.ics` file, named so Outlook picks it up
- **Yahoo Calendar**, which opens Yahoo Calendar with the event prefilled
- **Subscribe to all events**, shown only to logged-in viewers, which subscribes their calendar app to their own [private feed](../calendar-feeds.md#private-events): every event they can view, private events included

On a [recurring event](../recurring-events.md), each choice adds the occurrence being viewed, not the whole series. To offer every date in one download, link to the event's own address followed by `/ical/`, such as `/event/book-club/ical/`.

Google and Yahoo open in a new tab. iCal and Outlook download a file the visitor's calendar application opens. People without an account, and logged-out viewers, see the first four choices only.

If JavaScript is turned off or fails to load, the button still opens and closes the menu, by reloading the page at the same spot.

## Settings

There are none, and that is deliberate. The block reads the event's date, time, time zone, title, description and venue and builds each link itself, so there is nothing to keep in sync by hand. Move it, style it, or remove it.

## Editing it

The block is built from a dropdown with five items inside it, and those inner blocks are ordinary blocks. Double-click into the block and you can rename the button, reword an entry, reorder them, or delete a service your members do not use.

If you change the wording, only the visible text changes. The link behind each entry keeps working, because it is generated from the event rather than typed in.

## Where it appears

It is added to the event template automatically, so a new event usually has one already. You can also insert it yourself anywhere on an event, or inside an [Event Query](./event-query.md) block so every event in a list carries its own.

Blocks added before the **Subscribe to all events** item existed keep the items they were saved with. To offer it there, add an item and set its link to `#gatherpress-calendar-subscribe-private-url`. To stop offering it, delete the item.

The private feed address belongs to the viewer who sees it, so a page with this block should not be cached for logged-in viewers. Most page caches already skip them; see [Private events](../calendar-feeds.md#private-events).

## Downloading versus subscribing

This block is for **one event**. A visitor gets that event in their calendar, and if you later change the time, their copy does not update.

For a calendar that stays current, point people at a feed instead. A feed is subscribed to once and refreshes on its own, and there are feeds for the whole site, a single venue and a single topic. See [calendar feeds](../calendar-feeds.md).

Both are worth offering. People add one event they are going to; regulars subscribe to the feed.

To offer a feed right in this dropdown, add an item and set its link to a subscribe placeholder, such as `#gatherpress-calendar-subscribe-venue-url` for the event's venue or `#gatherpress-calendar-subscribe-site-url` for every event on the site. When the block is set to show another event, the item uses that event's venue. See [subscribe links](../calendar-feeds.md#subscribe-links) for the full list. This doesn't work when the dropdown's **Enable Select Mode** setting is on, because that turns every item into a button rather than a link.

## See also

- [Calendar feeds](../calendar-feeds.md)
- [Event Date block](./event-date.md)
- [Creating and managing events](../creating-and-managing-events.md)
