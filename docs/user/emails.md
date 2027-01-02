# Emails

GatherPress includes an emailing system for event communication.

Emails are sent using WordPress’ mail system (so delivery depends on your hosting and/or an SMTP plugin).

It covers different needs:

* Organizer emails to participants
    * From the event admin UI, organizers can compose a message and email specific groups linked to the event.
    * Typical recipient groups include:
        * All Members: it will email every user of the website (unless they opt-out in their profile for such messages)
        * Attendees (people who RSVPed “yes”)
        * Non-attendees (people who RSVPed “no”)
        * Waiting list (when an event has a limit)
    * For a recurring event, choose the occurrence the message is about under **Occurrence**. Only that occurrence's attendees, non-attendees or waiting list get it. All Members needs no occurrence.
* Changes to an event
    * When you save a change to the date, the time, the time zone, the venue, or the status (Canceled, Postponed, Rescheduled, Moved online) of a published or private event that has not started, or a recurring event with an occurrence still to come, the editor shows a notice, for example "The venue changed. Tell 12 attendees?".
    * When you change the status of one occurrence of a recurring event, such as canceling a holiday week, the notice shows in that occurrence's editor, and the message goes only to the people attending it or on its waiting list.
    * When you change only when one occurrence ends, the notice shows there too. A new start is emailed without it, unless schedule change emails are turned off.
    * **Compose Message** opens the email with the old and the new value already written in. You can change the text before you send it.
    * The message about a private event has no RSVP button, because not everyone who gets it can open a private event.
    * The message goes to people who are attending or on the waiting list, even if they turned event updates off, because it is about their own RSVP.
    * On a recurring event, it goes to the people with an RSVP to any of its occurrences still to come, and each person gets it once. New dates are not part of it, since the people they affect are emailed without it.
    * If the event changes again while the message is open, sending it asks you to reload, so the message covers the newest change.
    * For a change to the date, the time, or the time zone, you can also send it to people who are not attending. Only those who get event updates receive it.
    * If you save more changes before you send the message, one message covers all of them, from the values attendees last heard about. The notice shows after each save until you send the message, or until you put the old values back.
    * The notice does not show when nothing on this list changed. You can still send a message at any time from the event settings panel of a published event.
    * When you change the start of a published event, the event settings panel offers to set the status to Rescheduled before you save.
* Site-wide messages to users
    * From **Events → Email** an administrator can message users without tying it to an event. The message can go to:
        * All users
        * Users with one or more chosen roles
        * Active users, who RSVP'd to any event in the past 30, 90, 180 or 365 days (offered while RSVPs are turned on)
    * Delivery runs on cron in batches, so a large user base is not sent in a single request and the page returns right away.
    * Users who turned event updates off in their profile are skipped.
* Waiting list promotions
    * When spots open up on a full event, people on the waiting list move to attending, and each one gets an email confirming their spot.
    * Because it is about their own RSVP, it goes out even if they turned event updates off.
    * It is on by default, and can be turned off under **Settings → RSVP → Notifications**.
* Schedule changes of a recurring event
    * When you change the schedule of a published or private recurring event and someone's date moves or is removed, they get an email with their old and new date, or that their date was removed. [Moving one occurrence](./recurring-events.md#move-one-occurrence) emails its attendees in the same way.
    * If a later change brings a removed date back, the people who were told it was removed get an email that it's back on and their RSVP still stands. Nobody is told about an RSVP that was moved or canceled meanwhile, or that they changed themselves.
    * It goes to people who are attending or on the waiting list, even if they turned event updates off, because it is about their own RSVP. Someone with several affected dates gets one email that lists them all.
    * The email about a private event has no links to the event or to add it to a calendar, because not everyone who gets it can open a private event. When a date moved or is back on, it points people to the organizer instead of asking them to change their RSVP.
    * It is sent about five minutes after your last change to the schedule, so a quick correction doesn't send a second email. If the dates are back where they were by then, or come back before the email goes out, nothing is sent.
    * Before you save, the schedule preview says if people will be emailed.
    * It is on by default, and can be turned off under **Settings → RSVP → Notifications**.
* RSVPs you move or cancel with a schedule change
    * When a schedule change to a recurring event removes occurrences and you choose to move or cancel their RSVPs, each person affected gets one email saying what happened to each of those RSVPs. It replaces the email above for them.
    * Because it is about their own RSVP, it goes out even if they turned event updates off. The setting above doesn't turn it off.
    * See [RSVPs to removed occurrences](./recurring-events.md#rsvps-to-removed-occurrences).
* Event reminders
    * Attendees get an email a day before an event starts by default, and can also get one an hour before. Reminders are on by default. The timings can be changed, or the reminders turned off, under **Settings → RSVP → Notifications**.
    * When more than one reminder is due at once, for example for an event published an hour before it starts, attendees get one email.
    * It goes to people who RSVPed "yes" only, not to the waiting list or people who declined.
    * A recurring event gets reminders before each occurrence, sent to that occurrence's attendees.
    * It shows the date and time, the venue or the online link, add to calendar links, and a link to change the RSVP.
    * Users can turn reminders off in the **Notifications** section of their profile, separate from event updates. People who RSVPed without an account follow their "email me updates" choice.
    * Reminders are checked every hour, so one can arrive up to an hour after the set time. An event published closer to its start than the reminder time still gets one, and an event whose start time changes gets one for the new time. Drafts and trashed events get none.
* RSVP confirmation without an account (email handshake)
  See more under the [RSVP system](./rsvp-system.md) section.

![Screenshot of the email sending](./user-doc-media/20260110151117.png)
