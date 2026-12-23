# Date Selector block

Lists the dates of a [recurring event](../recurring-events.md) in a row, so viewers can move from one date to another. Each date links to its own page, and the date being viewed is highlighted.

Add it to an event, or to the template of single events. It shows nothing on the site for an event that doesn't repeat, so it is safe to have in a template all events use.

When the dates don't fit, the row scrolls, with Previous and Next buttons at its ends. It opens at the date being viewed.

## Settings

* **Number of dates** is how many dates to list, 10 by default and up to 50: the date being viewed and the ones nearest to it, before and after.
* **Include past dates** also lists dates that have ended. It is off by default. The date being viewed always shows, even when it has passed.
* **Post ID Override**, under **Advanced**, lists the dates of another event, for example on a page about it.

Dates more than a year ahead aren't listed, as in event lists.

## Change how each date looks

The block works like a Query Loop: the blocks inside it are a template, shown once for each date. It starts with an [Event Date](./event-date.md) block that shows the start in a short format, such as "Dec 26, 7:00 pm", and links to the date's page. Select that block to change its date format or styling.

You can add other blocks, such as a title. They show the details of each date, including the ones you changed for [one date](../recurring-events.md#edit-one-date). Keep a link to the event in the template, since that link is how viewers move to a date.

## In the editor

The block shows the event's saved dates. After changing the repeat schedule, save the event to see the new ones.
