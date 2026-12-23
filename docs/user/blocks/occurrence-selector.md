# Occurrence Selector block

Lists the occurrences of a [recurring event](../recurring-events.md), so viewers can move from one occurrence to another. Each occurrence links to its own page, and the occurrence being viewed is highlighted.

Add it to an event, or to the template of single events. It shows nothing on the site for an event that doesn't repeat, so it is safe to have in a template all events use.

## Choose a pattern

When you add the block, click **Choose** and pick how to show the occurrences:

* **Scrolling cards**: one row of cards that scrolls, with Previous and Next buttons over its ends. It opens at the occurrence being viewed.
* **Wrapping row**: occurrences side by side, on as many lines as they need.
* **List**: one occurrence on each line.
* **Grid**: cards in columns.

To start again from another pattern, click **Choose pattern** in the block's toolbar. This replaces the blocks inside.

## Settings

* **Number of occurrences** is how many occurrences to list, 10 by default and up to 50: the occurrence being viewed and the ones nearest to it, before and after.
* **Include past occurrences** also lists occurrences that have ended. It is off by default. The occurrence being viewed always shows, even when it has passed.
* **Post ID Override**, under **Advanced**, lists the occurrences of another event, for example on a page about it.

Occurrences more than a year ahead aren't listed, as in event lists, apart from the one being viewed.

## Edit the blocks inside

To edit what is in the block, double-click it to step inside, or expand it in the List view and select an inner block directly. See [Block Guard](README.md#block-guard).

## Change how each occurrence looks

The **Occurrence Template** block works like the template in a Query Loop: the blocks inside it are shown once for each occurrence. It starts with an [Event Date](./event-date.md) block that shows the start in a short format, such as "Dec 26 @ 7:00 PM", and links to the occurrence's page. Select that block to change its date format.

Style the Occurrence Template itself to change every occurrence's background, border and padding, or give it the **Card** style.

You can add other blocks to the template, such as a title. They show the details of each occurrence, including the ones you changed for [one occurrence](../recurring-events.md#edit-one-occurrence). Keep a link to the event in the template, since that link is how viewers move to an occurrence.

## Change how the occurrences are arranged

The Occurrence Template is in a Group, which arranges the occurrences. Select the Group and switch it between Group, Row, Stack, Grid and **Scrollable** in the block's settings. Your occurrence design stays the same.

The **Previous Occurrences** and **Next Occurrences** buttons scroll a Scrollable group. They show only when its occurrences don't all fit, and stay hidden with any other arrangement. Their **Overlay** style puts them over the ends of the row. With either button in the block, the row's scrollbar is hidden. Viewers can still swipe, or use a trackpad or the keyboard.

Each button starts out round, with a chevron. Select one to change its colors, padding, border, radius and shadow in the block's settings. To change the icon or its size, select the **Icon** block in the button. It is locked, so it can't be moved or deleted by accident.

## Scrollable groups elsewhere

GatherPress adds **Scrollable** to every Group block, next to Row, Stack and Grid. It is a row that scrolls sideways when its blocks don't fit, by swiping, with a trackpad or with the keyboard. The Previous and Next buttons are only for the Occurrence Selector. If you turn GatherPress off, a Scrollable group becomes a normal Row.

## In the editor

The block shows the event's saved dates. After changing the repeat schedule, save the event to see the new ones. In a template used by all events, it shows sample rows instead.
