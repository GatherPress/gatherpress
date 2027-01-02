# Recurring events

A recurring event is one event with many occurrences, such as a user group that meets every other Thursday or a class every Monday and Wednesday. You write it once, and GatherPress lists, shows and takes RSVPs for each of its occurrences.

## Make an event recurring

1. Set the first date and time in **Event settings**, as for any event. The length of that first occurrence is the length of every occurrence.
2. Open the **Repeat schedule** panel in the event's sidebar.
3. Under **Repeats**, choose **Daily**, **Weekly**, **Monthly** or **Yearly**. **Does not repeat** turns it off.
4. Set how often it repeats, such as every 2 weeks.
5. For a weekly event, choose the days under **Repeats on**. For a monthly event, choose a day of the month, such as day 15, or a weekday, such as the second Friday.
6. Under **Ends**, choose **Never**, or **On a date** and set the last date: type its day, month and year, or pick it from the calendar. A repeating event's dates can't be after the year 9000.
7. Save the event.

The panel sums the schedule up in a sentence, such as "Every 2 weeks on Monday and Friday, until March 1, 2027."

All day events can recur too.

## Change a schedule that has started

Once the first occurrence has started, its date in **Event settings** can't change. A change to the schedule starts a new schedule from a later date, and the occurrences before that date stay as they were. A series that ends, or stops repeating, keeps the occurrences it already had.

The **Repeat schedule** panel shows the **Current schedule**. To change it:

1. Click **Change the schedule**.
2. Under **New schedule**, **Date & time start** is the first date the new schedule applies to, tomorrow by default, and the time its occurrences start. **Duration** is how long they last. Both work as in **Event settings**.
3. Change how the event repeats. To stop repeating from that date, choose **Does not repeat**.
4. To hold the event somewhere else from that date, choose a **Venue**. Leave it empty to follow the venue in the event's **Venue settings**. Occurrences before that date keep the venue they had. If the schedule's venue is deleted later, its occurrences show none until you change the schedule and choose another or clear it. When only the venue changes, every occurrence stays on its date with its RSVPs. Attendees aren't emailed about it automatically, so tell them yourself.
5. Check the list of what the change does, and save the event. To leave the schedule as it is, click **Keep the current schedule** instead.

* A new schedule set for a later date shows under the current one until that date. **Cancel this scheduled change** removes it.
* When the series has ended, the panel says so, with its last occurrence.
* **Earlier schedules** lists the schedules the event had before the current one, with their dates, the newest first. Click it to open the list. They can't be changed, and only people who can edit the event see them. A change applies from tomorrow at the earliest, so the schedule before it can still have an occurrence today. The dates are those of the schedule, also when you moved or canceled one of its occurrences.

When a schedule change moves an occurrence, its RSVPs and comments move with it, and a bookmarked link to it leads to its new occurrence.

A date that comes back after an earlier change removed it still has its comments and edits, and any RSVPs that weren't moved or canceled. Attendees who were told that it was removed get an [email](./emails.md) saying that it's back on. When it has any of these, no other occurrence moves to it. For example, an event repeats on Mondays and Thursdays, and you remove Thursdays. If you later change Mondays to Thursdays, a Thursday with RSVPs keeps its own, and that week's Monday is removed rather than moved. The list of what the change does shows this before you save, and you can still move the Monday's RSVPs, as described next.

### RSVPs to removed occurrences

When a change removes occurrences that people are attending, or on the waiting list of, choose what happens to those RSVPs under **RSVPs to removed occurrences**, below the list of what the change does. The choice covers every removed occurrence, and each one with RSVPs has its own select to choose differently for it:

* **Keep as they are** leaves the RSVPs with the removed occurrence. Attendees get the [schedule change email](./emails.md), which says that their date was removed, unless it's turned off. This is what happens until you choose something else.
* **Move within the same month** moves them to the nearest occurrence in the same month, which can be an earlier one.
* **Move to the next occurrence** moves them to the first occurrence after the removed one.
* **Cancel** cancels them.

Under each occurrence, the panel says where its RSVPs will go. Occurrences that are canceled or have RSVPs turned off are passed over. When there is no occurrence to move to, they are canceled. Choose before you save: RSVPs kept with a removed occurrence can't be moved or canceled this way later.

RSVPs move or are canceled when you save. When there are a lot of them, or the save is interrupted, the rest follow in the background, within minutes on a site that gets visits, and a notice in the editor says how many are left. Choose **Finish now** there if you don't want to wait. Each person gets one email about all of their RSVPs that changed, even if they turned event updates off. If some of someone's RSVPs change only when you try again, they get another email about those. Moved RSVPs follow the new occurrence's attendee limit, so when it's full they go on its waiting list, with people who were attending first. Someone who already has an RSVP to that occurrence keeps the one they have. An anonymous RSVP is canceled if the new occurrence doesn't allow anonymous RSVPs.

If some RSVPs can't be moved or canceled, such as when the database has a problem, the schedule is still saved, and a notice at the top of the editor says how many are left. They stay with the removed occurrence, and their attendees aren't told that they moved or were canceled. Click **Try again** to finish. The notice is there again whenever you open the event, until none are left or their dates have passed, and the next change to the schedule tries them again too. The notice also says when RSVPs were moved or canceled but the emails about them couldn't be sent, and **Try again** sends those.

RSVPs from people who aren't attending, and those waiting for approval, stay with the removed occurrence. Someone who then opens the link in their confirmation email is told that the date is no longer on the schedule, and their RSVP isn't confirmed. You can still approve one on the **RSVPs** admin screen, where its occurrence is marked "(removed)". Approving it doesn't bring the occurrence back or email the person, but their RSVP counts if the occurrence returns to the schedule. On the **RSVPs** admin screen, an RSVP that moved shows "Moved to another occurrence", and one that was canceled shows "Canceled with its occurrence".

## Rename a recurring event

Change the event's title and save. Upcoming occurrences get the new title, and so does one that's under way. Occurrences that have ended keep the title they had, on their pages, in lists and in the calendar.

When some do, a notice at the top of the editor says so, such as: Past occurrences keep the title "Book Club". To give them the new title too, for example after fixing a typo, click **Rename them too**. Occurrences from before an earlier rename keep the title they had then. If you closed the notice or left the editor, change the title back and save, then rename the event again. This works until another occurrence ends.

An occurrence with [its own title](#edit-one-occurrence) keeps it either way, and links don't change. Everything else you change on the event, such as its description, image or venue, shows on past occurrences too.

A rename in Quick Edit or another tool works the same way, without the notice. Once every occurrence has ended, or while the event is a draft, a rename gives past occurrences the new title too, without asking, except for those that kept a title from an earlier rename.

## Where each occurrence shows

* **A page for each occurrence.** Each occurrence has its own link, the event's link followed by its date, such as `/event/book-club/20270111T190000/`. The event's own link shows its next occurrence.
* **Event lists and the calendar.** The Event Query block lists each occurrence as its own entry, and the Event Calendar shows each occurrence on its day. To list a recurring event once, on its next occurrence, turn on **Show Repeating Events Once** in the Event Query block. **Exclude Current Event** hides all of a recurring event's occurrences on any of their pages, not only the one shown. See [Event Query block](./blocks/event-query.md).
* **Calendar apps.** A [calendar feed](./calendar-feeds.md) has the event as one repeating entry with all of its dates. The [Add to Calendar block](./blocks/add-to-calendar.md) adds the occurrence being viewed.
* **The Occurrence Selector block** lists the event's occurrences, each linking to its page, so viewers can move between them. See [Occurrence Selector block](./blocks/occurrence-selector.md).
* **The Event Date block** shows the repeat schedule under the occurrence. Turn off **Show repeat schedule** in the block's settings to hide it.
* **Embeds** show the occurrence whose link you paste into a post, here or on another site. On the same site, the event's own link always embeds its next occurrence. On another site, it embeds the occurrence that is next when you paste it, and stays on that occurrence. The title of an embedded occurrence's frame, which screen readers read out, names its date.
* **The events admin list** marks a recurring event "Repeating", shows its schedule under the occurrence, and has a **Repeating** view. Its row describes one occurrence, the next one unless you select it in the **Event date & time** column and search for another, past or upcoming. In a very long series, the search looks through the 2,500 occurrences nearest the one shown. The title, RSVPs, venue and topics shown are that occurrence's. **Edit** opens the whole event, and **Edit Occurrence** opens only the occurrence shown.

## Edit one occurrence

Give one occurrence its own title, description, excerpt, featured image, venue, online event link, RSVP settings, date or status, for example a guest speaker or another room one week. Everything you don't change stays the same as the event's. Fields another plugin adds to events can be changed for one occurrence too, if the plugin shows them in the occurrence's editor.

1. Open the occurrence in the editor. Either:
   * in the event's **Repeat schedule** panel, search for the occurrence under **Edit an occurrence**, choose it, and click **Edit** (**View** opens its page in a new tab); or
   * on the occurrence's page, click **Edit Occurrence** in the admin bar.
2. The editor opens with the event's title, description, excerpt and featured image, and its **Venue settings** and **RSVP settings** panels. Change what this occurrence needs.
3. Click **Preview** to see the occurrence's page with your changes, then **Publish**.

An occurrence's changes start as a draft. Until you publish them, the occurrence's page shows the event's details. To take an occurrence's changes down without losing them, click **Switch to draft**.

Only what you change is saved for the occurrence. Anything you leave as it is keeps following the event, so a later change to the event still reaches this occurrence. In the occurrence search, an occurrence with published changes is marked **(edited)**, one with a draft **(draft)**, and one with its own status shows that instead, such as **(Canceled)**.

To go back to the event's details, open the occurrence and, in the **Occurrence** panel, click **Use the details of the event**. If you removed only the featured image, click **Use the featured image of the event** under it to bring the event's back, then save. To change every occurrence, click **Edit all occurrences**.

If you stop an event from repeating, its page and lists show the event's own details, and **Edit Occurrence** is no longer offered. Changes you made to single occurrences are kept, and show again if the event repeats again.

An occurrence with no venue of its own shows the venue of its schedule, or the event's when the schedule has none, so removing an occurrence's venue brings that one back. In the same way, removing all of its topics brings back the event's. To make one occurrence online, turn on **This is an online event** in its **Venue settings** and add its link.

An occurrence's own venue and topics show on its page, in lists and in the calendar. The map of an event list has the occurrence at its own venue too. Venue and topic pages, and filtering events by venue or topic, still list the occurrence under the event's topics, and under the venue of its schedule or of the event.

## Move one occurrence

Move one occurrence to another date or time, such as a meeting pushed back a day. The schedule and the other occurrences don't change.

1. Open the occurrence in the editor, as in [Edit one occurrence](#edit-one-occurrence).
2. In the **Occurrence** panel, click the date under **Date & time start** and choose the new one. The end moves with it, so the occurrence lasts as long as before. To change how long it lasts, choose another **Date & time end**.
3. Click **Publish**, or **Save** if it already has published changes.

An event can't have two occurrences that start at the same time, even if one is canceled. If you choose a start another occurrence already has, the editor says so and nothing is saved until you choose another.

The occurrence keeps its RSVPs and its comments. Its link changes to the new date, and the old link redirects there, as does the link of any other date you moved it to before. Its page, event lists, the Occurrence Selector and the calendar show the new date, and its reminders and RSVP window follow it. If you move it to a date and time that another occurrence had before, it keeps its original link, so a link never leads to a different occurrence.

A few minutes after you save a new start, people attending or on the waiting list get an email with the old and new date. If you change only the end, nothing is sent on its own, and the editor offers to tell them instead. See [Emails](./emails.md).

The Event Date block shows the new date as soon as you choose it. **Preview** shows it before you publish an occurrence's first changes. After that, it shows the saved date until you save.

To put the occurrence back, click **Use the scheduled date** and save. If you change the event's schedule later, an occurrence you moved stays on the date you gave it, unless the change removes it.

## Change the status of one occurrence

An occurrence has the event's status until you give it its own, such as **Canceled** for a holiday week. Its own status always wins, so you can also cancel the whole event and keep one occurrence **Scheduled**. The schedule and the other occurrences don't change.

1. Open the occurrence in the editor, as in [Edit one occurrence](#edit-one-occurrence).
2. In the **Occurrence** panel, set **Occurrence status**.
3. Click **Publish**, or **Save** if it already has published changes.

Each status works as it does for an event that doesn't repeat. The occurrence keeps its page and stays in event lists, the Occurrence Selector and the calendar. The date of a canceled or postponed one is struck through.

A **Canceled** occurrence also takes no new RSVPs, and no reminder goes out for it. Someone who hasn't confirmed their RSVP yet and opens the link in their confirmation email is told that it's canceled. The event's own link passes it and shows the next one that goes ahead.

Use **Postponed** when you don't have a new date yet. Once you do, [move the occurrence](#move-one-occurrence) to it, and set its status to **Rescheduled** or back to **Same as the event**.

After a change that affects who can attend, the editor offers to tell the occurrence's attendees, for example "The status of January 12, 2027 7:00 pm changed to Canceled. Tell 12 attendees?". **Compose Message** opens the email, and nothing is sent until you send it. See [Emails](./emails.md).

To follow the event again, set **Occurrence status** to **Same as the event** and save.

## RSVPs for each occurrence

Each occurrence takes its own RSVPs, so someone can attend one occurrence and not another.

* An RSVP on an occurrence's page is for that occurrence. On the event's own page, it is for the next occurrence.
* The attendee limit and the waiting list apply to each occurrence separately.
* **RSVP window: Opens**, in the **RSVP settings** panel, sets how long before each occurrence it opens for RSVPs, in hours, days or weeks. With 2 weeks, each occurrence opens at the beginning of the day 2 weeks before it. Hours count back from the start time. Until then its RSVP block says when RSVPs open, and the occurrence still shows on its page, in lists and in the calendar. Leave it empty to open every occurrence as soon as the event is published. Someone who already has a place on an occurrence can still change or cancel it.
* **RSVP window: Closes** sets how long before each occurrence its RSVPs close, counted the same way, with days and weeks closing at the end of the day. Leave it empty to accept RSVPs until each occurrence ends.
* Confirmation and waiting list emails name the occurrence.
* The **RSVPs** admin screen has an **Occurrence** column. Once the list is filtered to a recurring event, you can narrow it to one occurrence.

## Comments for each occurrence

Each occurrence has its own comments, so a conversation about one week's event doesn't show on the others.

* A comment on an occurrence's page is for that occurrence, and a reply stays with the comment it answers. Pingbacks and comments from other sites go to the occurrence they link to, or the next occurrence if they link to the event itself.
* Comments made before the event had separate comments for each occurrence are on its first occurrence.
* The **Comments** admin screen has an **Occurrence** column. Once the list shows one recurring event's comments, you can narrow it to one occurrence.

## Emails

* **Reminders** go out before each occurrence, to that occurrence's attendees.
* **Emails to attendees** are about one occurrence. In the email dialog, choose the occurrence under **Occurrence**. A message to All Members needs no occurrence.
* **Schedule changes** that move or remove someone's date, and moving one occurrence, email them by themselves, a few minutes after you save. The email has their old and new date, or says that their date was removed. It is on by default, and can be turned off under **Settings → RSVP → Notifications**.
* **Other changes to the event**, such as a new venue, prompt a notice offering to tell attendees. With schedule change emails turned off, the notice covers a new date or time too. That message goes to the people with an RSVP to any occurrence still to come, each once.

See [Emails](./emails.md).

## Good to know

* A series with RSVPs on an occurrence after its first can't stop repeating. Otherwise all of its RSVPs would count for the one occurrence left.
* A copy of the event made by a duplicate post plugin doesn't repeat. It is a single event on the original's first occurrence.
