# RSVP system

This section explains how RSVPs work from both the visitor and organizer perspectives.

## RSVP Mode

Site administrators can control how RSVP works across the entire site from **Events → Settings → RSVP**. Four modes are available:

- **All Events**: RSVP is enabled for every event. No per-event toggle is shown in the editor. This is the default behavior.
- **Per Event (default enabled)**: An **Enable RSVP** checkbox appears in the RSVP settings panel of the editor for each event. New events default to RSVP enabled; editors can disable it per event.
- **Per Event (default disabled)**: Same as above, but new events default to RSVP disabled. Editors must explicitly enable RSVP for each event.
- **Disabled**: RSVP is turned off sitewide. RSVP blocks are removed from the block inserter, the RSVPs admin menu is hidden, and the RSVP Settings panel no longer appears in the editor.

## RSVP functionality

RSVPs are configured per event when using a per-event mode.

What is known and visible in the UI:

- The presence of the RSVP block allows users to RSVP  
- Default RSVP behavior comes from GatherPress settings.  
- Event-level settings override global defaults when a per-event mode is active.

## RSVPs for recurring events

Each occurrence of a recurring event takes its own RSVPs, so someone can attend one occurrence and not another. An RSVP on an occurrence's page is for that occurrence; on the event's own page, it is for the next occurrence. The attendee limit and the waiting list apply to each occurrence separately, and the **RSVPs** admin screen can be narrowed to one occurrence. See [Recurring events](./recurring-events.md).

## Without JavaScript

If JavaScript is turned off or fails to load, for example because of a blocked script or a browser extension, the RSVP block still works:

- The **RSVP** or **Edit RSVP** button reloads the page with the RSVP modal open, at the spot where it was clicked.
- **Attend** and **Not Attending** save the RSVP, along with the guest count and the anonymous option, and bring the visitor back to the RSVP block.
- **Close**, or a click outside the modal, saves guest count and anonymous changes and closes it. A modal without a Close button gets a Close link in its corner, and the browser's Back button also closes it.

A few things work differently without JavaScript. The Escape key does not close the modal, and guest count and anonymous changes save when the modal closes rather than as they are made. If an RSVP could not be saved, for example because the page was left open too long, the block says so and the visitor can try again.

## Open RSVP (without an account)

Open RSVP is enabled by default. Site administrators can disable it sitewide from **Events → Settings → RSVP** by unchecking **Enable Open RSVP for Events**.

While it is enabled sitewide, it can also be switched off for an individual event with the **Enable Open RSVP** checkbox in the RSVP settings panel of the editor. Open RSVP itself shipped in 0.33.0, what 0.34.0 adds is this sitewide on/off control and the per-event override.

When enabled, visitors can RSVP using only their name and email address. An email with a confirmation link is sent to the visitor, and the RSVP is only confirmed after the visitor opens the link and presses **Confirm RSVP** on the page it opens, or an administrator approves it manually. Opening the link alone confirms nothing, so a mail scanner that opens links in emails cannot confirm an RSVP. Once the RSVP is confirmed, the same link opens the event directly.

The link works for 24 hours from when the email was sent. An RSVP that isn't confirmed by then is removed. If the event is canceled before that, the link says so and the RSVP isn't confirmed. Clicking the link also lets the visitor change their RSVP in that browser until the browser closes or those 24 hours are up, whichever comes first. Within the 24 hours, clicking the link in the email again starts a new session.

When disabled:

- The RSVP Form block is removed from the block inserter.
- Any RSVP Form blocks already placed on an event render nothing on the frontend.
- Direct form POST or REST API submissions return a 403 response.

## Managing RSVPs

Event organizers can manage RSVPs from the WordPress admin.

What is visible:

- A list of RSVPs per event.  
- Attendee status (yes / no / waiting list, if applicable).  
- Ability to approve, unapprove, delete or mark as spam manually when hovering, same as comments.
- if a red dot appears in the RSVP column, it means the RSVP is pending.

![Screenshot of the RSVPs admin page](./user-doc-media/20260110151948.png)

## Capacity and limits

Events can define attendance limits.

What is confirmed:

- Total number of people allowed at the event. A value of 0 indicates no limit.  
- A maximum number of guests per attendee can be set.  
- **RSVP window: Opens** sets how many hours, days or weeks before an event RSVPs open. Until then the RSVP block says when they open. When it's set in hours, that includes the time, with the time zone shown the same way as on the event's date. Empty means they open as soon as the event is published. People who already have a place can still change or cancel it, but someone who cancels can't RSVP again until RSVPs open. Each occurrence of a repeating event opens on its own; see [Recurring events](./recurring-events.md#rsvps-for-each-occurrence).  
- **RSVP window: Closes** sets how many hours, days or weeks before an event RSVPs close, such as when you need a final count. Days and weeks close at the end of that day. Empty means RSVPs are accepted until the event ends, and 0 closes them when it starts. Afterward, attendees can still cancel or bring fewer guests, but nobody new can RSVP. An RSVP sent with the RSVP Form counts only once its email link is confirmed, so that has to happen before RSVPs close too. When a spot opens up, people still move up from the waiting list. An organizer can still add someone from the RSVP Response block.  
- Defaults come from global settings.

To change what people see before RSVPs open or after they close, set **Opens** or **Closes** first. While one is empty its options below are hidden, and what you wrote is kept.

- **RSVP block**: choose **Not Open Yet** or **Closed** under **Edit Block Status** in the block's settings, and edit it like any other status.  
- **RSVP Form block**: select a block inside the form and set **Before RSVPs Open** or **After RSVPs Close**, under **Advanced**, to **Show** or **Hide**. While no block is set to **Show**, a message saying when RSVPs open or closed takes the form's place.  
- The date in brackets, such as `[F j, Y g:i a]`, becomes the opening or closing date of each event, or each occurrence of a repeating event. Write any text around it, or change how the date looks with [PHP date formats](https://wordpress.org/documentation/article/customize-date-and-time-format/). The editor shows the date itself while the paragraph isn't selected. The time shows only when RSVPs open or close a number of hours before. To put words between the date and the time, give each its own brackets, such as `[F j, Y] at [g:i a]`; the time then always shows, as 12:00 am when RSVPs open a number of days or weeks before, and 11:59 pm when they close.

What happens when an event is full:

- New RSVPs are prevented once the limit is reached.  
- A waiting list may be used if enabled. If enabled and someone is on a waiting list and a spot opens up, they are moved to attending. For now, no email is sent.

![Screenshot of the settings panel for guest and limit options](./user-doc-media/20260110152233.png)

## Anonymous RSVP

If checked, visitors will be able to select "List me as anonymous". Their name and avatar will then not be publicly displayed, but admin users will still know their name and email addresses.
