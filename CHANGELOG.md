# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

Pending entries for the next release live as individual files under
[`.github/changelog/`](.github/changelog/) and get rolled up into a new
version section by `composer changelog:write` at release time.

## [0.37.4] - 2026-12-28
### Security
- A magic-link RSVP session only changes the RSVP or shows the online link to someone who can view the event. It stops working once the event is set back to draft or trashed, on a private event the visitor may not read, and on a password-protected event until the password is entered. The emailed link to a password-protected event now says to enter the password and open the link again. [#3274](https://github.com/GatherPress/gatherpress/pull/3274)
- A member whose RSVP a moderator unapproved, marked as spam or trashed can no longer RSVP again by themselves. An organizer can still add them back, which brings back their RSVP rather than adding a second one. Removing a member in the attendee manager lets them RSVP again, and someone who moderates RSVPs can choose "Remove and block" instead. [#3274](https://github.com/GatherPress/gatherpress/pull/3274)
- A password-protected venue's calendar feed now needs the venue's password, like the venue's page. [#3274](https://github.com/GatherPress/gatherpress/pull/3274)

### Fixed
- The RSVP Response block's preview in the editor shows the attendee manager's changes without reloading. [#3274](https://github.com/GatherPress/gatherpress/pull/3274)
- Turning off anonymous RSVPs for an event no longer shows the names of attendees who are already anonymous when they change their RSVP. [#3177](https://github.com/GatherPress/gatherpress/pull/3177)

## [0.37.3] - 2026-12-21
### Fixed
- A block bound to an event's online link now shows the link only to people the Online Event block would show it to. [#2916](https://github.com/GatherPress/gatherpress/pull/2916)
- A duplicated event (for example with Yoast Duplicate Post) keeps its RSVP setting and can be saved: it no longer gets a second `gatherpress_enable_rsvp` row that made saving fail with a 500. [#2863](https://github.com/GatherPress/gatherpress/pull/2863)
- A link on another site can no longer change the RSVP of someone who confirmed it from their email. [#2916](https://github.com/GatherPress/gatherpress/pull/2916)
- An RSVP a moderator unapproved, marked as spam or trashed now stays that way until a moderator approves it again. [#2916](https://github.com/GatherPress/gatherpress/pull/2916)
- A venue that is not published (draft, pending, private, scheduled or in the trash) stays out of the events that still use it, as the Venue block already did. The Add to Calendar links and downloads and RSS feeds leave the venue out for everyone. The Venue Map block and the event's location fields leave it out for viewers who cannot open the venue. The event's calendar feed links, Post Terms blocks, post classes and REST data leave it out for viewers who cannot open the venue or edit the event. Event emails leave out its name. For viewers who cannot open the venue, its term page is not found, and venue lists (the venue terms in the REST API, term blocks, the tag cloud and the sitemap) leave it out. A venue restored from the trash after another venue took its slug gets a slug of its own, and saving a draft venue no longer clears the location of another venue's events. [#2916](https://github.com/GatherPress/gatherpress/pull/2916)
- Changing an RSVP through the comment editor or the comments REST route now takes the right to manage RSVPs. [#2916](https://github.com/GatherPress/gatherpress/pull/2916)
- Keep a venue on its events when a draft given its slug is trashed or deleted. [#2916](https://github.com/GatherPress/gatherpress/pull/2916)
- Only someone who can email all users can add another user to an event. Authors can still change or remove people who responded to their own events. [#2916](https://github.com/GatherPress/gatherpress/pull/2916)
- The Dropdown block shows the Label Text Color set in the editor instead of always showing a black label. [#2854](https://github.com/GatherPress/gatherpress/pull/2854)
- The Dropdown block still shows when its item padding setting is saved in an unexpected form, instead of failing with an error. [#2916](https://github.com/GatherPress/gatherpress/pull/2916)
- The Dropdown block uses its color settings only when they are colors, and its default colors otherwise. [#2916](https://github.com/GatherPress/gatherpress/pull/2916)
- The Event Calendar shows a Previous link on its first month. Its Previous and Next links now go by date, so each date range has its own address to bookmark or share, and links from earlier versions still work. [#2874](https://github.com/GatherPress/gatherpress/pull/2874)
- The Form Field block now renders only its supported field types. Any other value is treated as a text field. [#2916](https://github.com/GatherPress/gatherpress/pull/2916)
- The interactive map shows a custom map attribution as text. [#2916](https://github.com/GatherPress/gatherpress/pull/2916)
- The Open RSVP form now keeps the number of guests between zero and the event's limit, so an event that allows no guests stays that way and a full event stays full. [#2916](https://github.com/GatherPress/gatherpress/pull/2916)
- The Open RSVP form takes RSVPs, and sends confirmation emails, only from an RSVP Form shown for the event, in the event or on another page. A page cached from before this update must be refreshed before its form works again. [#2916](https://github.com/GatherPress/gatherpress/pull/2916)
- The RSVP list shows an Editor the real names of anonymous attendees only when the site's own page asks for it. GatherPress routes no longer answer as JSONP. [#2916](https://github.com/GatherPress/gatherpress/pull/2916)
- The Venue Detail block now shows a venue's details only to someone who could open the venue, wherever the block is placed. [#2916](https://github.com/GatherPress/gatherpress/pull/2916)

## [0.37.2] - 2026-12-12
### Changed
- The RSVP blocks ask for a fresh nonce with POST, so no cache stores a visitor's nonce.

### Fixed
- An event whose saved date data holds something other than dates, or a timezone PHP does not know, saves with its defaults and the site's timezone.
- GatherPress's block filters skip a saved `className` that is not text.
- Opening the emailed RSVP link no longer confirms the RSVP by itself: the link opens a page with a Confirm RSVP button, so mail scanners, link checkers and browser prefetches cannot confirm an RSVP for someone. A link for an RSVP already confirmed opens the event as before.
- The core comments REST route now answers an RSVP as it answers a comment that does not exist, unless the person sent the RSVP, manages RSVPs or can edit the event; anyone who cannot edit the event or manage RSVPs gets the attendee list from the RSVP routes without comment IDs, user IDs, times or identity details; and the RSVP status, provider and flag taxonomies are no longer in the REST API.
- The RSVP form now gives the same answer for every submission: a second RSVP from an address that already has one saves nothing new and, when that RSVP's link has expired, sends the address a new link, form submissions have the same 15-second limit as the comment form, and an RSVP keeps the typed name unless the logged-in user sends their own email address.
- The venue map's popup shows the venue address as plain text, on the site and in the editor.
- With the RSVP mode "Per Event (default disabled)", an event saved without its own RSVP setting, such as by an import or WP-CLI, no longer has RSVPs turned on. [#2779](https://github.com/GatherPress/gatherpress/pull/2779)

## [0.37.1] - 2026-12-05
### Fixed
- The Online Event Link block keeps only the text, line breaks and tooltips of its link text, including when an RSVP switches it between a link and plain text. [#2753](https://github.com/GatherPress/gatherpress/pull/2753)
- The RSVP list puts updated responses in place after an RSVP change. [#2754](https://github.com/GatherPress/gatherpress/pull/2754)

## [0.37.0] - 2026-11-27
### Added
- Added a viewer local time tooltip to the Event Date block and an administrative setting under Events > Date & Time. When enabled and the event date displays a timezone, viewers in a different timezone see the converted event time in their local timezone via an accessible tooltip. [#2065](https://github.com/GatherPress/gatherpress/pull/2065)
- Added subscribe link placeholders for calendar feeds. Set any link or button to a placeholder such as `#gatherpress-calendar-subscribe-venue-url` or `#gatherpress-calendar-feed-topic-workshops-url`, and it links to the matching feed for the page, the whole site, the events archive, a venue or a topic, as a `webcal://` or `https://` address. A placeholder with no feed loses its address, so it is no longer a link that goes nowhere. In an Add to Calendar dropdown, a placeholder uses the event the block is set to. [#2574](https://github.com/GatherPress/gatherpress/pull/2574)
- Added the ability to filter a Query Loop of shadow-source posts (venues, productions, seasons) by whether those sources have upcoming or past events attached. A "Filter by event activity" toggle in the GatherPress query panel turns it on, and an Upcoming / Past choice (Upcoming by default) limits the list to sources with at least one upcoming event, or at least one past event. Supported over the REST API for editor previews. [#2205](https://github.com/GatherPress/gatherpress/pull/2205)
- Add event-end scheduler and cache invalidation. Schedules a single WP-Cron job at the event end timestamp to fire the `gatherpress_event_ended` action and invalidate post and query caches when an event concludes. [#2412](https://github.com/GatherPress/gatherpress/pull/2412)
- A new Email page in the Events menu lets an administrator email users without going through an event: all users, users with chosen roles, or, while RSVPs are turned on, users who RSVP'd to any event in the past 30, 90, 180 or 365 days. Users who turned event updates off are skipped, and the message goes out from cron in batches. `gatherpress_site_message_active_days` changes the active windows on offer, and `gatherpress_site_message_subject` the subject. [#2334](https://github.com/GatherPress/gatherpress/pull/2334)
- A shared `Mailer` class now queues and sends event update emails and Email page messages from cron, in batches of 50 recipients, so a large send never holds up the request that started it. Code registers a mail type with `register()` and queues it with `queue()`. `gatherpress_email_recipient_consent` decides per recipient whether a message goes out (it defaults to the event updates opt-in, except for emails about a user's own RSVP), `gatherpress_email_recipients` and `gatherpress_email_batch_size` adjust each batch, and `gatherpress_email_pre_enqueue_job` lets a companion plugin take over scheduling. [#2334](https://github.com/GatherPress/gatherpress/pull/2334)
- Attendees now get an email reminder before an event starts, a day ahead by default, and an hour ahead as well if chosen. Change the timing or turn reminders off under Settings > RSVP > Notifications, where waiting list emails can now be turned off too. Users can opt out of reminders in their profile, and the new `gatherpress_event_starting` action lets other code run when an event starts. [#2554](https://github.com/GatherPress/gatherpress/pull/2554)
- Attendees who move off the waiting list now get an email confirming their spot. Because it is about their own RSVP, it goes out even when they turned event updates off. [#2323](https://github.com/GatherPress/gatherpress/pull/2323)
- Close RSVPs for events that have been canceled. New RSVPs and status changes are refused, and reminder emails are not sent. The RSVP block gets an editable Canceled template, a disabled "Canceled" button by default, and the RSVP Form gets a "When Event Is Canceled" visibility setting with a canceled notice in its default template. Blocks saved before this show a default canceled button or notice. [#2410](https://github.com/GatherPress/gatherpress/pull/2410)
- Events can say they are canceled, postponed, rescheduled, moved or tentative, rather than leaving people to guess from a note in the description. The status is set from the event's Date & Time settings and reaches calendar apps as a real cancellation. Companion plugins and site owners can add statuses of their own with the gatherpress_event_statuses filter, and choose whether each one crosses out the date the way canceled and postponed do. [#2229](https://github.com/GatherPress/gatherpress/pull/2229)
- Four calendar blocks and an "Event Calendar" variation of the Query Loop block show events, or other posts, in a month, week or day calendar, with Previous and Next links, a popover for each event and an optional time grid of hours. The blocks come from the GatherPress Calendar plugin and keep its block names, so content made with the plugin continues to work. [#2503](https://github.com/GatherPress/gatherpress/pull/2503)
- Modals and RSVPs work without JavaScript. A modal opens and closes by reloading the page where it was clicked, and the RSVP block saves an RSVP, guest count and anonymity through the RSVP REST endpoint, then returns to the block. [#2513](https://github.com/GatherPress/gatherpress/pull/2513)
- On the Events > RSVPs screen, an RSVP can now be marked as a no-show as well as checked in. RSVPs that were never marked show as "Not recorded", and a new filter lists the RSVPs in each check-in state, so the remaining ones can be marked as no-shows together. Companion plugins can add their own check-in states, such as a check-in for people who joined online. [#2550](https://github.com/GatherPress/gatherpress/pull/2550)
- Show upcoming and past events, published venues, and attending and waiting list RSVPs in the dashboard At a Glance widget. [#2397](https://github.com/GatherPress/gatherpress/pull/2397)
- The event list query, `Event\Query::get_events_list()`, now takes an arguments array instead of positional parameters, so code calling it with positional arguments needs to pass an array. A new `gatherpress_event_query_vars` filter runs on every query that lists upcoming or past events, including the Event Query block, event archives and feeds, and the iCal feed. A plugin can use it to add meta constraints, taxonomies or its own ordering, for example to filter events by location, and GatherPress still applies the upcoming or past date range. [#2339](https://github.com/GatherPress/gatherpress/pull/2339)

### Changed
- Clicking the confirmation link in an RSVP email now remembers the RSVP in that browser until it closes, and takes the token off the address bar, so it no longer ends up in browser history or a copied link. The RSVP block and REST API read this session cookie instead of the `gatherpress_rsvp_token` URL parameter, and the RSVP REST route no longer takes an `rsvp_token` parameter. [#2454](https://github.com/GatherPress/gatherpress/pull/2454)
- Confirm compatibility with WordPress 7.2. [#2659](https://github.com/GatherPress/gatherpress/pull/2659)
- Events and venues are left out of the random post address that WordPress 7.2 adds, such as `/random/event/`. [#2659](https://github.com/GatherPress/gatherpress/pull/2659)
- Modals now open as the browser's own dialog, so the browser keeps keyboard focus inside an open modal, hides the page behind it from assistive technology, and closes it on Escape. [#2535](https://github.com/GatherPress/gatherpress/pull/2535)
- Settings import and export on the Tools tab now go through the `gatherpress/v1/settings/export` and `gatherpress/v1/settings/import` REST routes, replacing the `gatherpress_export_settings` and `gatherpress_import_settings` admin-ajax actions. Results and errors show on the page instead of in an alert, and the import preview shows the file's contents as text rather than HTML. [#2456](https://github.com/GatherPress/gatherpress/pull/2456)
- The add-to-calendar links and iCalendar feeds moved from the `GatherPress\Core\Calendar` namespace to `GatherPress\Core\Calendar\External`, and their filters are now `gatherpress_calendar_external_url` and `gatherpress_calendar_external_max_age`. Code that uses the old class names or filter names needs updating. Feed and download URLs do not change. [#2536](https://github.com/GatherPress/gatherpress/pull/2536)
- The confirmation email for an RSVP without an account now goes out from cron through the shared Mailer, so submitting the RSVP no longer waits on the mail server. Its link works for 24 hours from when the email is sent, rather than from when the RSVP was made, and an unconfirmed RSVP is removed 24 hours after its email went out. [#2454](https://github.com/GatherPress/gatherpress/pull/2454)
- The profile opt-in names the post types that take RSVPs, for example "Events and Sessions", instead of always saying "events". A site can change the wording through the post types' own labels. [#2334](https://github.com/GatherPress/gatherpress/pull/2334)
- The `gatherpress_query_vars` filter is now `gatherpress_query_loop_vars`. Code that hooks the old name needs to use the new one. [#2205](https://github.com/GatherPress/gatherpress/pull/2205)
- The `read_post` and `edit_post` capability constants move from `Event` to a new `GatherPress\Core\Capability` class. A new `Has_Capabilities` trait gives `Event` and `Venue` `read_capability()` and `edit_capability()` methods that default to those constants, so either class can use its own capability later without changing the shared default. `Event::READ_CAPABILITY` and `Event::EDIT_CAPABILITY` are removed, so code using them should switch to `Event::read_capability()` and `Event::edit_capability()`. [#2417](https://github.com/GatherPress/gatherpress/pull/2417)

### Removed
- Remove the fallbacks that let the pre-0.36.0 setting and event meta names keep answering. A site that has not re-saved its settings since 0.36.0, or an event whose meta was never rewritten, should run GatherPress Alpha's migration before updating. The former meta names are also no longer registered, so a REST consumer still reading `gatherpress_max_attendance_limit` or `gatherpress_max_guest_limit` needs to move to `gatherpress_capacity` and `gatherpress_guest_limit`. [#2358](https://github.com/GatherPress/gatherpress/pull/2358)

### Fixed
- A Dropdown block set to open on hover now has a working button for keyboard and screen reader users. Enter or Space opens it, it announces whether it is expanded, and focus alone no longer opens it. Escape or a second click hides a menu shown by hover until the pointer leaves. [#2628](https://github.com/GatherPress/gatherpress/pull/2628)
- After an RSVP is submitted without JavaScript, the page now scrolls to the RSVP Form's success message instead of staying at the top. [#2532](https://github.com/GatherPress/gatherpress/pull/2532)
- An Add to Calendar menu item that links to a calendar feed with no feed is no longer a button that does nothing. The keyboard skips it, and screen readers do not announce it as a button. [#2629](https://github.com/GatherPress/gatherpress/pull/2629)
- An inherited Event Query block saved without a sort order or per-page count keeps the main query's instead of logging warnings. [#2648](https://github.com/GatherPress/gatherpress/pull/2648)
- An RSVP that waits for approval, such as one from someone without an account who confirms by email, now goes on the waiting list when the event is already full by the time it is approved, the same as an RSVP from someone with an account. [#2665](https://github.com/GatherPress/gatherpress/pull/2665)
- A static venue map image that is replaced now stays on disk for a week before it is deleted, so a page cache or CDN that still serves the old page keeps showing the map. Before, the old image was deleted at once, and a cached page showed a blank map until the cache expired. The new `gatherpress_static_map_delete_unused_delay` filter changes the delay, and 0 deletes at once. [#2630](https://github.com/GatherPress/gatherpress/pull/2630)
- A venue can set its latitude and longitude by hand again, for a place without a street address like a park entrance or a trailhead. Turn on Set coordinates manually in the venue settings, and the address no longer moves the map pin. [#2542](https://github.com/GatherPress/gatherpress/pull/2542)
- Calendar links now work at the addresses GatherPress links to. The event archive feed follows an archive slug set through `has_archive`, and the archive feed, single-event calendar links and term feeds of custom post types and taxonomies follow the permalink front (such as `/blog/`). Before, those links returned a 404. [#2647](https://github.com/GatherPress/gatherpress/pull/2647)
- Changing "Number of guests?" in the RSVP block now saves and announces the RSVP once, a moment after the last change, instead of once for every step of the arrow keys. [#2633](https://github.com/GatherPress/gatherpress/pull/2633)
- For an attendee who can open the online event link, the link no longer shows or announces "Link available for attendees only." People who cannot open the link still see the note. Events saved before this change get the fix too. [#2634](https://github.com/GatherPress/gatherpress/pull/2634)
- Hide the Layout panel and alignment toolbar buttons when a Calendar Day block uses the Ribbon style, while keeping layout controls available for Classic calendar days. [#2576](https://github.com/GatherPress/gatherpress/pull/2576)
- Improve color contrast in the Bold, Gradient, Circular and Minimal calendar styles, and keep an event's bar joined up and on the same row across its days, including in the Colored Dots style. [#2549](https://github.com/GatherPress/gatherpress/pull/2549)
- Keep backslashes in RSVP names and other form input instead of stripping them. [#2557](https://github.com/GatherPress/gatherpress/pull/2557)
- On the RSVPs screen, approving, unapproving, marking as spam, deleting or setting the check-in of an RSVP now shows a notice that says what happened, and returns to a clean address, so reloading the page no longer repeats the action. The IP address and email links next to each attendee are now large enough to tap easily. [#2640](https://github.com/GatherPress/gatherpress/pull/2640)
- Opening a template whose Query Loop shows the page's own events, such as an events archive, no longer turns it into an upcoming events list or marks the template as changed. [#2660](https://github.com/GatherPress/gatherpress/pull/2660)
- Opening a venue in the editor no longer geocodes its saved address again. When a geocode request fails, the venue keeps its saved map location and a notice says so, so a failed lookup no longer empties the coordinates and replaces the map with "Map is being prepared". [#2669](https://github.com/GatherPress/gatherpress/pull/2669)
- RSVP lists filtered by response no longer show the results of a different filter on sites with a persistent object cache. [#2550](https://github.com/GatherPress/gatherpress/pull/2550)
- Screen readers now announce the pin on an interactive venue map by the venue name, or by the address when the venue has no title, instead of "Marker". [#2631](https://github.com/GatherPress/gatherpress/pull/2631)
- Screen readers now name the RSVP form "RSVP", so people can tell it apart from the theme's comment form, which also asks for a name and email. A name set on the form in the editor is kept. [#2635](https://github.com/GatherPress/gatherpress/pull/2635)
- Settings fields have room between their labels and inputs, matching the rest of the settings table, and the Date Format and Time Format fields work like the ones on Settings > General: the Custom field and the preview show whichever format is picked, so the preview is never empty. [#2458](https://github.com/GatherPress/gatherpress/pull/2458)
- Settings fields print their locked state through WordPress's own escaping helpers instead of unescaped output. [#2561](https://github.com/GatherPress/gatherpress/pull/2561)
- The "Past Event" and "Canceled" buttons in the RSVP block are now skipped by the Tab key and announced by screen readers as unavailable, instead of acting like buttons that do nothing. [#2632](https://github.com/GatherPress/gatherpress/pull/2632)
- The event's Compose Message dialog now opens on the Subject field, groups the recipient checkboxes under a "Recipients" heading that screen readers announce, and keeps the Send Email button reachable by keyboard with a note that says to choose at least one group first. [#2637](https://github.com/GatherPress/gatherpress/pull/2637)
- The lines of an event in a calendar download or feed are now folded at 75 octets, as RFC 5545 asks. Folding used to count characters instead of octets and leave out the property name, so a long title, location or link could run past 75 octets, and text in a script such as Japanese could run to three times that. [#2540](https://github.com/GatherPress/gatherpress/pull/2540)
- The list that opens from a Dropdown block, such as Add to Calendar, no longer traps keyboard focus: Tab moves through the items and then on to the rest of the page, and the list closes when focus leaves it. Escape still closes it and returns to the button. Screen readers also no longer announce the list as a region without a name. [#2636](https://github.com/GatherPress/gatherpress/pull/2636)
- The network settings page now loads the GatherPress settings scripts and styles, so fields that need them, such as autocomplete, the date and URL previews and fields shown only for certain values, work there too. [#2456](https://github.com/GatherPress/gatherpress/pull/2456)
- The RSVP settings tab and the RSVP block placeholder now have their own translation contexts, so languages that use different words for them, such as French ("Réservations" for the tab, "Réserver" for the action), can translate each one correctly. The RSVP list table in the admin keeps its styles in every language. [#2584](https://github.com/GatherPress/gatherpress/pull/2584)
- The site name in a calendar download or feed is now escaped and folded at 75 octets, like the event lines, so a long name or one with a comma, a semicolon or an ampersand comes through intact. [#2604](https://github.com/GatherPress/gatherpress/pull/2604)
- The venue address field no longer drops the first characters you type or paste right after you click or tab into it. The field still keeps the browser from offering saved addresses when it gets focus. [#2638](https://github.com/GatherPress/gatherpress/pull/2638)
- The Venue Map block no longer shows the address or location of a venue hidden by its own password or its event's. [#2406](https://github.com/GatherPress/gatherpress/pull/2406)
- When an RSVP Form is submitted without JavaScript and an answer is refused, or the email address has already responded, the page now reloads with the form showing what was typed and the same messages the form shows with JavaScript, instead of an error page. [#2531](https://github.com/GatherPress/gatherpress/pull/2531)
- When the RSVP Form cannot get a security token from the site, it now submits the RSVP the regular way without first showing an error message. [#2639](https://github.com/GatherPress/gatherpress/pull/2639)

## [0.36.2] - 2026-11-07
### Fixed
- A venue deleted while its static map renders, for example while a background prewarm job runs, no longer leaves a saved map or its PNG files behind. [#2581](https://github.com/GatherPress/gatherpress/pull/2581)
- Static venue maps no longer turn gray when a CARTO API key is set. Static maps now load tiles from the same CARTO host as interactive maps, and send the site's address with each tile request, so a key restricted to the site's domain is accepted. Maps already saved gray render again, and a map that gets no tiles is no longer saved, so it is retried instead of staying gray. Static maps on CARTO zoomed in past 18 use zoom 18 tiles, the highest CARTO serves, as interactive maps do. Changing the CARTO key renders saved maps again. A map that renders again gets a new file name, so a browser or CDN does not keep showing the gray image. A saved map whose file is missing renders again, and when a render fails, a saved map is kept only if it shows the venue's current location, without a missing retina image. A Regenerate Map that renders nothing reports the failure again. Old map images that no venue uses are deleted when a map renders again or a venue is deleted. Google maps saved before this update are not rendered again. [#2569](https://github.com/GatherPress/gatherpress/pull/2569)

## [0.36.1] - 2026-10-24
### Changed
- Compare RSVP tokens with hash_equals(). [#2475](https://github.com/GatherPress/gatherpress/pull/2475)
- Updated the configuration, settings and RSVP docs for the current setting names and RSVP Mode values, and the installation page for the WordPress 7.0 minimum. [#2506](https://github.com/GatherPress/gatherpress/pull/2506)

### Fixed
- A password-protected event's RSVP and RSVP Form blocks stay hidden until the viewer enters its password, as its date and venue already do, including when they sit in a block template rather than the event's content. The RSVP form no longer accepts a response for a password-protected event without its password. [#2520](https://github.com/GatherPress/gatherpress/pull/2520)
- A password-protected event no longer gives its venue away: the REST API, the venue terms endpoint, the post classes and the head feed links leave it out, and lists filtered by a venue leave out password-protected events for anyone who cannot edit others' events. [#2500](https://github.com/GatherPress/gatherpress/pull/2500)
- A password-protected venue's details, and its link to the events held there, stay private for viewers without its password, as the Venue block already did: the venue's REST record, calendars, RSS feeds, and its events' location fields, REST records and feed links leave them out. The venue's name stays public, as for any password-protected post. New venue terms no longer start with "Protected: "; the GatherPress Alpha 0.36.1 migration renames existing ones. [#2501](https://github.com/GatherPress/gatherpress/pull/2501)
- Calendar feeds are cached separately for viewers who can see private events, so a feed loaded by an administrator is never served to other viewers, and only feeds that list public events alone are sent with public cache headers. [#2473](https://github.com/GatherPress/gatherpress/pull/2473)
- Event RSS feeds no longer add a password-protected event's date and venue to its excerpt and content. [#2499](https://github.com/GatherPress/gatherpress/pull/2499)
- Fix a second RSVP Form with the same layout as an earlier one on the same event using the first form's fields, which rejected its submissions for a field it does not have or dropped its answers. [#2450](https://github.com/GatherPress/gatherpress/pull/2450)
- Fix the event date in the Post Date block losing its first digit, and its time element, when the date format starts with a number, such as d/m/Y. [#2478](https://github.com/GatherPress/gatherpress/pull/2478)
- Keyboard focus no longer drops to the page after an RSVP change. Attend on a full event now opens the waiting list dialog instead of losing focus, and Attend or Not Attending moves focus only once the new RSVP state is on screen. [#2447](https://github.com/GatherPress/gatherpress/pull/2447)
- Make strings that stayed in English in translated sites translatable: the Venue block placeholders, the required field marker, the Dropdown block title, the Modal Content width settings, the RSVP list date, the separators in the Credits list, and the screen reader text of the Venues column. [#2479](https://github.com/GatherPress/gatherpress/pull/2479)
- Only users who can edit other people's events, such as Editors and Administrators, can send an event update to All Members. Anyone who can edit an event can still email its attendees, and the email dialog only offers All Members to users who can use it. [#2472](https://github.com/GatherPress/gatherpress/pull/2472)
- Opening the editor no longer changes the order, the upcoming or past setting, or the name of an Event Query Loop, and no longer shows unsaved changes for it. A loop without a name still gets a name, such as "Upcoming Events". A name that the author gives the loop now stays when the loop's settings change. [#2496](https://github.com/GatherPress/gatherpress/pull/2496)
- Password-protected events no longer appear in calendar feeds, their Add to Calendar links (iCal, Outlook, Google and Yahoo) only work for visitors who have entered the event's password, and the REST API leaves out their date, time and location for those visitors. Before, all three showed the event's date, time and location to anyone. [#2481](https://github.com/GatherPress/gatherpress/pull/2481)
- Remove the RSVP block's Login dialog for logged-in viewers. The dialog's class in the RSVP block template did not match the one checked when removing it, so it stayed in the page, hidden and unused. [#2465](https://github.com/GatherPress/gatherpress/pull/2465)
- Saving an event now marks its location as not public when the event is password-protected, unpublished, or at a venue that isn't public, past events included. Before, a past event's `geo_public` stayed as it was, since only viewing an upcoming event refreshed it. [#2519](https://github.com/GatherPress/gatherpress/pull/2519)
- Screen readers now name the RSVP and Login dialogs after their visible title, for example "RSVP to this event" or "Login Required", and read the instructions below the title when the dialog opens. Before, they said "RSVP Modal" or "Login Modal". Existing events get the change without an edit. [#2463](https://github.com/GatherPress/gatherpress/pull/2463)
- Screen readers now read the date on the start and end date buttons in the event settings, for example "Date & time start October 21, 2026 6:00 pm". Before, they read only the label, "Date & time start". [#2467](https://github.com/GatherPress/gatherpress/pull/2467)
- Stop a fatal error on calendar endpoint URLs when the requested calendar slug does not belong to the endpoint handling the request, such as an event's /outlook/ URL with page and feed query parameters. [#2489](https://github.com/GatherPress/gatherpress/pull/2489)
- Stop calling the private WordPress function apply_block_hooks_to_content() when a new venue is seeded from the venue template. The pattern registry already applies hooked blocks to that content. [#2444](https://github.com/GatherPress/gatherpress/pull/2444)
- The Event Date, Add to Calendar and Venue blocks keep a password-protected event's date, calendar links and venue hidden until the viewer enters the password, including in a Query Loop on another page. [#2498](https://github.com/GatherPress/gatherpress/pull/2498)
- The event email dialog no longer mentions "All Members" to users who can't send to all members, since the option is hidden for them. [#2510](https://github.com/GatherPress/gatherpress/pull/2510)
- The events calendar feed, the upcoming events ability, and `get_upcoming_events()` and `get_past_events()` list events by their date again, instead of by when they were published. With a limit, they now keep the soonest upcoming events, or the most recent past ones, rather than the ones published first. [#2521](https://github.com/GatherPress/gatherpress/pull/2521)
- The public Get upcoming events ability leaves out password-protected events, so it no longer lists their date and time. [#2497](https://github.com/GatherPress/gatherpress/pull/2497)
- The RSVP Response, RSVP Template and RSVP Count blocks now respect an event's post password, the same way the attendee list in the REST API does. [#2474](https://github.com/GatherPress/gatherpress/pull/2474)
- The RSVP Template block no longer fails to render its list when it loads before the other RSVP blocks, as seen on an events archive in iOS Safari. [#2509](https://github.com/GatherPress/gatherpress/pull/2509)
- The venue address search no longer makes the first suggestion active before an arrow key is pressed. ArrowDown then Enter now chooses the first suggestion, not the second, and Enter with no suggestion chosen keeps the typed address. Suggestions with the same address are shown once. [#2461](https://github.com/GatherPress/gatherpress/pull/2461)

## [0.36.0] - 2026-10-16
### Added
- A CARTO API key setting for OpenStreetMap venue maps. Without a key, map tiles are watermarked. [#2259](https://github.com/GatherPress/gatherpress/pull/2259)
- Add an all day toggle to events, which stores a real full-day span and renders the date without a time. [#2224](https://github.com/GatherPress/gatherpress/pull/2224)
- Add an Uninstall settings screen that controls what deleting the plugin removes. Every option is off by default, so deleting GatherPress keeps your data unless you ask for it to go. You can opt in separately to removing events, RSVPs, topics, venues, generated files, scheduled jobs, per-user preferences, and the plugin settings. The choices never travel in a settings export and an import will not set them. The Plugins screen says so in the GatherPress row when anything is selected, so the consequence is beside the Delete link that triggers it. On multisite a network administrator can answer once for every site or leave each site to answer for its own data. [#2279](https://github.com/GatherPress/gatherpress/pull/2279)
- Add comprehensive unit test suite and isolated fixtures for Autoloader class. [#2337](https://github.com/GatherPress/gatherpress/pull/2337)
- Added an INNER_JOIN for the typical adjacent queries made by WP core, and add an ORDERBY for the event-date. So the normal core/post-navigation-link blocks follow the event-date, instead of the publication date. [#2168](https://github.com/GatherPress/gatherpress/pull/2168)
- Added an opt-in `gatherpress_static_map_generate_async` filter that defers venue-save-triggered static-map generation to a WP-Cron job instead of rendering inline, so bulk venue imports and REST integrations that save many venues in a tight loop no longer block on tile-fetch-and-composite time. [#2048](https://github.com/GatherPress/gatherpress/pull/2048)
- Added an RSVP flag API: a flag is a class extending `Rsvp\Flag\Base` that declares its slug and wraps one RSVP, so GatherPress and companion plugins can store yes/no markers such as check-in in one shared taxonomy without overwriting each other, with `gatherpress_rsvp_flag_added` and `gatherpress_rsvp_flag_removed` actions. [#2302](https://github.com/GatherPress/gatherpress/pull/2302)
- Added caching to the iCalendar responses. Feeds and single-event .ics files now send `Cache-Control`, `ETag` and `Last-Modified`, answer conditional requests with `304 Not Modified`, and keep their rendered body in a transient. Subscribed calendar clients poll several times an hour, so a poll that finds nothing changed now costs a validator instead of a full rebuild. A change to any event, venue, GatherPress meta or event term moves every cached calendar to a fresh key, and `gatherpress_calendar_max_age` controls the window (0 disables caching). [#2067](https://github.com/GatherPress/gatherpress/pull/2067)
- Added check-in for RSVPs. Check-in status is tracked per RSVP, shown in a Checked in column on the RSVPs screen, with Mark as Checked In and Not Checked In bulk actions, so organizers can record who actually turned up rather than only who said they would. [#2064](https://github.com/GatherPress/gatherpress/pull/2064)
- Add RSS feed support for topic archives with upcoming event ordering and date and venue details. [#2329](https://github.com/GatherPress/gatherpress/pull/2329)
- Add searchable event and response filters to the RSVP admin screen, and use the event picker for the Post ID Override on blocks instead of a raw number field. [#2218](https://github.com/GatherPress/gatherpress/pull/2218)
- Add `Event::is_online()` and `Event::set_online()` for owning the online-event term plus `gatherpress_online_event_link` meta as a single coordinated write, plus `Venue\Setup::is_online_event_term_slug()` and `Venue\Setup::get_online_event_term_id()` for direct access. Editor JS now reads the pre-resolved sentinel term id from `gatherpress.config.onlineEventTermIds` instead of issuing a taxonomy REST lookup on every render. [#2049](https://github.com/GatherPress/gatherpress/pull/2049)
- Admin settings for the geocoding service and map tile source: a configurable Photon-compatible geocoding API URL, a country-code filter for geocoding results, and a custom tile layer URL/attribution for self-hosted or third-party OpenStreetMap tiles. [#2275](https://github.com/GatherPress/gatherpress/pull/2275)
- Documentation for the Form Field block: what each field type is for, what every setting does, and what happens when an answer is refused. [#2349](https://github.com/GatherPress/gatherpress/pull/2349)
- Event organizers can now set a custom subject line when sending the event-update email; the existing `📅 {title}` default stays in place when the field is left untouched, and a new `gatherpress_email_subject` filter lets developers customize the default template. [#2042](https://github.com/GatherPress/gatherpress/pull/2042)
- Event queries now filter by event date. A date query on a query of event post types resolves against when events happen rather than when their posts were published. [#2266](https://github.com/GatherPress/gatherpress/pull/2266)
- Expose upcoming events and RSVP counts through the WordPress Abilities API, so REST clients, WP-CLI, and AI tooling can read a site's schedule without hard-coding GatherPress post types, meta keys, or RSVP comment storage. Both abilities are read-only. The upcoming events listing is public, matching the event archive it mirrors, and the RSVP counts follow the same access rule as the roster, for any post type that supports RSVPs. [#2128](https://github.com/GatherPress/gatherpress/pull/2128)
- Filters for the event date and the topic on the events admin list, alongside a relabeled filter for the post date. [#2263](https://github.com/GatherPress/gatherpress/pull/2263)
- Form Field blocks accept an optional Input ID. Set one to pin a fixed id on the field instead of the generated one, which is what makes the markup stable for caching, testing, or wiring up a label elsewhere. [#2346](https://github.com/GatherPress/gatherpress/pull/2346)
- Links that open in a new tab now say so to screen-reader users. One filter covers every GatherPress block, so blocks added later are announced without doing anything. The documentation links in the block sidebar say so too. [#2258](https://github.com/GatherPress/gatherpress/pull/2258)
- New `gatherpress_rsvp_form_schemas` filter, so RSVP custom-field schemas can come from somewhere other than the block editor. Saving a post no longer deletes a schema it did not create, which previously made externally-stored registration questions disappear on the next save. [#2344](https://github.com/GatherPress/gatherpress/pull/2344)
- Read-only venue and event geo data (`geo_latitude`, `geo_longitude`, `geo_address`, `geo_public`) for Geodata-aware plugins like Simple Location, kept current without eager updates when a venue's address changes. [#2322](https://github.com/GatherPress/gatherpress/pull/2322)
- Settings can now declare that they do not travel. An option marked `exportable => false` is left out of a settings export, and is refused by an import, so a value that describes one site cannot be carried to another by a settings file. An option can also opt out of import alone with `importable => false`, for a value worth reading in a file but never applying. Imports report anything they refused instead of counting it as an unknown key. [#2279](https://github.com/GatherPress/gatherpress/pull/2279)
- Support HTTP Accept: text/calendar content-negotiation for event URLs and calendar feeds. [#2230](https://github.com/GatherPress/gatherpress/pull/2230)
- The Event Query Loop's controls can now be filtered rather than only added to. `gatherpress.eventQueryControls` and `gatherpress.eventInheritedQueryControls` hand you the list of controls the panel is about to render, as `{ name, Component, props }` entries, so a companion plugin can drop the ones its own layout has no use for, reorder them or insert its own. The control components are also published on `window.gatherpress.queryControls`, reached through the `gatherpress-query-controls` script handle or by importing `@gatherpress/query-controls`, for plugins that would rather compose a panel of their own. [#2362](https://github.com/GatherPress/gatherpress/pull/2362)
- Topics are now registered for every post type that declares `gatherpress-event-date` support, rather than for the built-in event post type alone, so a custom event post type is taggable with Topics the way it already gets datetimes and calendar feeds. [#2350](https://github.com/GatherPress/gatherpress/pull/2350)
- Welcome someone who has just activated GatherPress with a card on the plugins and GatherPress screens, pointing them at creating their first event. [#2221](https://github.com/GatherPress/gatherpress/pull/2221)
- `Form_Field` can now return its markup as a string with `get_html()`, alongside the existing `render()` that echoes it, and its attribute array is documented as a supported way to render a single field outside the block editor. [#2346](https://github.com/GatherPress/gatherpress/pull/2346)

### Changed
- A rejected RSVP now reports itself in the form rather than in a browser alert. Each field at fault gets its own message, marked up so screen readers announce it with the field, focus moves to the first one, and correcting a field clears its message. Failures that do not belong to a field, such as a duplicate RSVP, still show a single message at the top of the form. Themes can recolor both through the new `--gatherpress--rsvp-form--error-color` custom property. [#2349](https://github.com/GatherPress/gatherpress/pull/2349)
- Clarify terminology for people across the codebase and document the rules in AGENTS.md. "Viewer" is the general term for anyone looking at a page, "visitor" is reserved for contexts where being without an account is the specific point, and "reader" is reserved for screen readers. [#2378](https://github.com/GatherPress/gatherpress/pull/2378)
- Date and time formats are now chosen from a list of rendered examples, in Events settings and on the Event Date block alike, with a Custom field for raw PHP format codes. [#2353](https://github.com/GatherPress/gatherpress/pull/2353)
- Define class constants for post type supports across Event, Rsvp, Venue, and Shadow_Source, replacing string literals across internal call sites. [#2270](https://github.com/GatherPress/gatherpress/pull/2270)
- Enhance the venue admin list with a Physical details column and drop the author column. [#2204](https://github.com/GatherPress/gatherpress/pull/2204)
- Establish the uninstall task pattern: an abstract base owning the multisite fan-out, one class per cleanup concern, and a registry uninstall.php runs, with the transient wipe as the first task. [#2210](https://github.com/GatherPress/gatherpress/pull/2210)
- Expose GatherPress abilities to Model Context Protocol (MCP) clients by setting public and mcp.public in ability metadata. AI agents connecting via MCP Adapter can now discover and call gatherpress/get-upcoming-events and gatherpress/get-rsvp-counts as tools. [#2398](https://github.com/GatherPress/gatherpress/pull/2398)
- GatherPress now honors the operating system's reduced-motion preference: the modal no longer scales open and the loading indicator no longer pulses, while both keep the state they were communicating through a cross-fade and a static dim. [#2170](https://github.com/GatherPress/gatherpress/pull/2170)
- Import the five aliased core classes by their short GatherPress\Core names, and register the missing Calendar alias with PHPStan. [#2192](https://github.com/GatherPress/gatherpress/pull/2192)
- Interactive OpenStreetMap venue maps now let themes customize Leaflet marker filters and attribution link colors without replacing map assets. [#2083](https://github.com/GatherPress/gatherpress/pull/2083)
- Let a lead queue a noteworthy-group promotion in credits/unreleased.json when they decide it, instead of having to remember it at the next version bump. [#2136](https://github.com/GatherPress/gatherpress/pull/2136)
- Narrow the venue map provider contract to GdImage, now that the PHP 7.4 floor that required accepting a resource is gone. [#2184](https://github.com/GatherPress/gatherpress/pull/2184)
- Node 24.20.0, every in-range package update, and a trimmed set of npm overrides. Jest now handles the ESM-only packages @wordpress/core-data pulls in. The unreachable 400 branch in the RSVP comment preprocessor is gone: is_enabled() already answers 403 for any post type without RSVP support. [#2257](https://github.com/GatherPress/gatherpress/pull/2257)
- Raise PHPStan to level 6 and document the shape of every array the plugin passes around. [#2175](https://github.com/GatherPress/gatherpress/pull/2175)
- Remove Event::$rsvp in favor of direct Rsvp instantiation, and gate Rsvp::is_enabled() on the gatherpress-rsvp post type support. [#2191](https://github.com/GatherPress/gatherpress/pull/2191)
- Rename the WP_Post property on Event and Rsvp from $event to $post, so a chained read says what it holds. [#2187](https://github.com/GatherPress/gatherpress/pull/2187)
- Replace hand-rolled RSVP comment type checks with the Rsvp::is_comment_type() helper across ten call sites. [#2280](https://github.com/GatherPress/gatherpress/pull/2280)
- Several settings and event meta keys were renamed to say what they mean: `max_attendance_limit` is now `capacity`, `max_guest_limit` is `guest_limit`, `rsvp_cleanup_switch` is `enable_rsvp_cleanup`, `rsvp_cleanup_interval` is `rsvp_cleanup_multiplier`, `post_or_event_date` is `use_event_date_for_publish`, the two custom map tile settings lead with `custom_` rather than trailing it, and the six `venue_map_default_*` settings drop the redundant `default`. The former names still answer for a release, including on multisite networks that opted an option into inheritance, so nothing needs changing before 0.37.0. [#2357](https://github.com/GatherPress/gatherpress/pull/2357)
- The tooltip's screen-reader text now carries its own class, so it is never confused with another feature's hidden text inside the same element. [#2258](https://github.com/GatherPress/gatherpress/pull/2258)
- Update @wordpress/blocks so the unpatched showdown dependency leaves the tree. Development-only; showdown was never shipped or executed. [#2139](https://github.com/GatherPress/gatherpress/pull/2139)

### Fixed
- Add a new radio or select option directly below the one you pressed Enter in, instead of at the end of the list. [#2118](https://github.com/GatherPress/gatherpress/pull/2118)
- Add translator comments and contexts for all translatable strings in the inline tooltip format component. [#2231](https://github.com/GatherPress/gatherpress/pull/2231)
- An RSVP form placed after a block that contains other blocks, or inside a block such as a Group, now sends the same form ID that was saved for it. Before, the IDs did not match: answers to custom fields on these forms were dropped without a message, and with the new custom field validation every submission was rejected with "This form could not be verified." [#2391](https://github.com/GatherPress/gatherpress/pull/2391)
- A percent sign in an RSVP Response dropdown label no longer breaks the block. The label was read as a format string, so a stray `%` could crash the page or silently corrupt the text, turning "50% of seats taken" into "503f seats taken". [#2335](https://github.com/GatherPress/gatherpress/pull/2335)
- Convey the disabled state of the RSVP response filter to assistive technology, so a collapsed single-option dropdown is no longer announced as an operable button. [#2113](https://github.com/GatherPress/gatherpress/pull/2113)
- Dismiss the welcome notice for good: the dismiss link was relative, so the browser resolved it against the current directory and the dismissal never ran. The notice icon and headline now follow the admin color scheme instead of a hardcoded blue. [#2256](https://github.com/GatherPress/gatherpress/pull/2256)
- Editor controls are all one height again. WordPress moved its components from 36px to 40px and asked plugins to opt in; only some of ours had, so panels mixed both sizes, most visibly in Form Field settings where a 40px dropdown sat above 36px text inputs. Every control now opts in, which also clears the deprecation warnings WordPress logs for the old size. [#2278](https://github.com/GatherPress/gatherpress/pull/2278)
- Ensure the date/time range separator defaults to the translatable string rather than hardcoded English "to", and add the `gatherpress_datetime_separator` filter for site-level customization. [#2351](https://github.com/GatherPress/gatherpress/pull/2351)
- Event notification emails now embed a bounded, email-safe featured image instead of the full-size original. [#2287](https://github.com/GatherPress/gatherpress/pull/2287)
- Exclude RSVPs from comment queries through `type__not_in` instead of an allow-list built from the stored comment types, so a site whose only comments are RSVPs no longer shows them as blank entries in the Discussion section, `type => 'all'` queries stay RSVP-free, and queries that only set `type__in` are no longer widened to every comment type. [#2291](https://github.com/GatherPress/gatherpress/pull/2291)
- Export all-day events as floating dates in iCal, Google, and Yahoo calendar feeds. [#2228](https://github.com/GatherPress/gatherpress/pull/2228)
- Expose the `gatherpress_datetime_separator` filter to the block editor, so the Event Date block's preview and separator control placeholder reflect the filtered separator when unset. [#2380](https://github.com/GatherPress/gatherpress/pull/2380)
- Fixed event update emails ignoring each recipient's language. The send modal pre-filled the subject with the sender's rendering of the default template and posted it on every send, so the server-side default, which is composed inside each recipient's locale, never ran. The field now starts empty and shows that default as a placeholder instead.
  
  Also fixed the `message` and `subject` parameters of the email endpoint declaring `sanitize_text_field` as a `validate_callback`. In that slot it never sanitizes, since the REST server only treats an exact `false` return as invalid. They now use `sanitize_callback`, with `sanitize_textarea_field` for the message so line breaks survive to the `nl2br()` in the email template. [#2179](https://github.com/GatherPress/gatherpress/pull/2179)
- Fix editor accessibility: associate help text with controls, restore visible focus indicators, and guard RSVP template key handler to Enter and Space only. [#2182](https://github.com/GatherPress/gatherpress/pull/2182)
- Fixed the RSVP modal-switch tests failing on a loaded machine. They waited a flat 30ms for a flow that has to finish two fetches and a 10ms timer, which leaves about 3ms of slack on an idle machine and none on a busy one. They now wait on the flow completing instead of on the clock. [#2181](https://github.com/GatherPress/gatherpress/pull/2181)
- Fixed the Select field type rendering an invalid `<input type="select">` instead of a `<select>`. Added a `select.php` render template, a `select` case in the input attributes builder, and Select to the editor field type dropdown with its own editor component and options panel. Also fixed option extraction for select and radio so editor-authored options are no longer dropped and valid selections like `0` are accepted. [#2118](https://github.com/GatherPress/gatherpress/pull/2118)
- Fixed waiting-list promotion counting off free spots instead of walking the queue. An event with an attendance limit raised a fatal `TypeError` the moment its waiting list was shorter than the number of open spots, which is any event where someone is waiting and a seat frees up. The same loop also stopped before a longer queue had filled the room, leaving seats empty with people still waiting. [#2173](https://github.com/GatherPress/gatherpress/pull/2173)
- Fix modal keyboard and screen reader support: Space opens and closes a modal from a link trigger, a trigger link without a URL can take keyboard focus, focus returns to the trigger after the modal closes, Escape closes only the top-most of nested modals, and a modal without a custom name is announced by its visible heading instead of "Modal". [#2366](https://github.com/GatherPress/gatherpress/pull/2366)
- Fix tooltip accessibility: keyboard focus, touch toggle, screen reader text and client navigation. [#2227](https://github.com/GatherPress/gatherpress/pull/2227)
- Give radio form fields real fieldset group semantics, infer specific autocomplete tokens from the field type, and render the form-field help text with screen-reader association. [#2112](https://github.com/GatherPress/gatherpress/pull/2112)
- Giving a Modal block a gradient background no longer causes a fatal error on save. The block's own styles were being read as a format string, so the `%` in a gradient stop crashed the render. [#2335](https://github.com/GatherPress/gatherpress/pull/2335)
- Japanese, Chinese and Korean venue addresses now geocode. Written without spaces, they reached the geocoder as one word and matched nothing, or matched the wrong continent; they are split at their administrative boundaries before being sent. [#2262](https://github.com/GatherPress/gatherpress/pull/2262)
- Keep a radio field's default selection pointing at the right option after its label is edited, and share one implementation of option editing between the canvas and the inspector for both radio and select. Remove the Option Styles controls from the Select field, which a rendered <option> never applied, and drop the free-text Default Value control from Select, whose default is set on the option itself. [#2118](https://github.com/GatherPress/gatherpress/pull/2118)
- Make event dates machine-readable by adding time elements with datetime attributes to the Event Date block. The timezone now also displays when the block overrides the global setting to yes. [#2189](https://github.com/GatherPress/gatherpress/pull/2189)
- Omit the RSVP Now call to action from event update emails when registration is closed. [#2075](https://github.com/GatherPress/gatherpress/pull/2075)
- People who RSVP with the RSVP form, without an account, can change or cancel their RSVP again from the confirmation link. Before, the request was refused with a 401 error, and the page showed "Sorry, there was an issue processing your RSVP." When such a person changes back to attending an online event, the join link now shows again without a page reload. [#2395](https://github.com/GatherPress/gatherpress/pull/2395)
- Raise static analysis to PHPStan level 8 and fix the nullability defects it surfaced, including calendar feed links for deleted venue terms, RSVP admin rows for deleted events, and several paths that could fatal on an unresolvable event. [#2178](https://github.com/GatherPress/gatherpress/pull/2178)
- Raise the color contrast of the RSVP buttons in event notification and token confirmation emails to pass WCAG AA, and let the success heading in the standard RSVP form inherit the theme's heading color instead of a hardcoded green that failed contrast on white backgrounds. [#2202](https://github.com/GatherPress/gatherpress/pull/2202)
- Read the plugin Version and Requires PHP headers by name, so another plugin that adds its own plugin headers can no longer leave GatherPress with an empty version. [#2420](https://github.com/GatherPress/gatherpress/pull/2420)
- Remove a static analysis guard that became redundant when the map provider contract was narrowed to GdImage. [#2186](https://github.com/GatherPress/gatherpress/pull/2186)
- Resolve event posts by post type support instead of the hardcoded `gatherpress_event` slug in the editor event helpers, the RSVP REST handlers, and the WXR importer, so blocks and endpoints pointed at a companion plugin's event post type read its settings instead of quietly falling back to defaults. [#2290](https://github.com/GatherPress/gatherpress/pull/2290)
- RSVP custom fields are now validated before the RSVP is created. A required field left blank, or an answer that fails validation such as a malformed email or an option not in the list, is rejected with a message naming the field, instead of the RSVP being accepted and confirmed by email with the answer quietly missing. [#2340](https://github.com/GatherPress/gatherpress/pull/2340)
- Send timed events to Yahoo! Calendar in the event's own local time with an explicit end, instead of a GMT start with a Z suffix Yahoo ignores and a duration that broke on fractional hours. [#2228](https://github.com/GatherPress/gatherpress/pull/2228)
- Show the resolved response count in the editor for RSVP Response filter labels, instead of the raw %d placeholder. [#2207](https://github.com/GatherPress/gatherpress/pull/2207)
- Stop pre-selecting the site timezone in the user profile, which saved it as the user's timezone the next time they updated their profile and showed every event in it. [#2383](https://github.com/GatherPress/gatherpress/pull/2383)
- Submitting an array or object for an RSVP custom field no longer causes a fatal error. A JSON request body can carry one, and it reached the sanitizers, which only accept strings. [#2344](https://github.com/GatherPress/gatherpress/pull/2344)
- Support escaped literal text (such as German "Uhr" or Spanish "de") in custom date/time formats without token stripping or corruption. [#2364](https://github.com/GatherPress/gatherpress/pull/2364)
- The Link to event toggle in the Event Date block now explains what it does. Testers could not tell from the label alone that it turns the displayed date into a link to the event page. [#2286](https://github.com/GatherPress/gatherpress/pull/2286)
- The RSVP button in event notification emails no longer overlaps the excerpt beneath it. [#2298](https://github.com/GatherPress/gatherpress/pull/2298)
- The RSVP Template block no longer raises an "Undefined array key" warning when it renders with no post to render for, such as on an archive, search or 404 template. [#2363](https://github.com/GatherPress/gatherpress/pull/2363)
- The `--guests` and `--anonymous` options on `wp gatherpress event rsvp` were missing from the command's synopsis, so WP-CLI rejected them as unknown parameters and the command could never record a guest count or an anonymous response. [#2332](https://github.com/GatherPress/gatherpress/pull/2332)
- Venue address autocomplete and save-time geocoding no longer fail on sites whose language the geocoder does not serve, such as Japanese, Chinese and Korean. [#2259](https://github.com/GatherPress/gatherpress/pull/2259)
- When the RSVP form sends an RSVP without a page reload, focus now moves to the success message, so screen readers read it. Before, the submit button was hidden with the form, focus fell to the page, and the message that asks people to check their email for a confirmation link was not announced. [#2393](https://github.com/GatherPress/gatherpress/pull/2393)
- Wrap modal-manager store actions in withSyncEvent to prevent WordPress 6.8+ Interactivity API deprecation warning when accessing synchronous event.preventDefault(). [#2396](https://github.com/GatherPress/gatherpress/pull/2396)

## [0.35.4] - 2026-09-17
### Security
- Tighten request and rendering checks. The nonce endpoint only answers requests from the site's own origin, RSVP template signatures only verify for the site and event they were emitted for, the venue and RSVP count blocks only show a post the viewer could open directly, and an event's online link is carried in its own meta key only for a viewer who could edit the event. [#2305](https://github.com/GatherPress/gatherpress/pull/2305)

### Fixed
- Fixed several PHP `Array to string conversion` warnings (and one latent TypeError) triggered when a value that WordPress or a malformed request can legitimately deliver as an array reached an unguarded `(string)` cast: the event archive redirect handler's `post_type` query var, the venue map REST endpoint's `aspect_ratio`/`map_type` params, the settings page sanitizer's scalar fields, and the venue map prewarm job's `aspectRatio` block attribute. Each now guards with `is_string()`/`is_scalar()` before casting, consistent with the existing pattern already used elsewhere in the codebase (`Admin_List::handle_column_sorting()`, `Geocoding`'s Photon property extraction). [#2169](https://github.com/GatherPress/gatherpress/pull/2169)

## [0.35.3] - 2026-09-04
### Security
- Fix an information disclosure in the RSVP status endpoint. A request could supply its own block tree and, through the venue and online-event blocks, read private, draft, trashed, and revision content without logging in. The endpoint now renders only the template the server emitted, and both blocks resolve a selected or overridden post on the same terms as a direct visit. [#2243](https://github.com/GatherPress/gatherpress/pull/2243)

## [0.35.2] - 2026-08-16
### Security
- Reject open RSVP submissions to events that are not publicly published or that have RSVP disabled. [#2155](https://github.com/GatherPress/gatherpress/pull/2155)
- Stop an email address standing in for a responder's name. A provider that can only identify a responder reported that identifier as the display name, so a response saved against an address published the address to every reader. Providers without a name now report none, callers show a neutral label in its place, and responses already stored that way are withheld from readers who do not manage RSVPs. [#2152](https://github.com/GatherPress/gatherpress/pull/2152)

### Changed
- Confirm compatibility with WordPress 7.1. [#2157](https://github.com/GatherPress/gatherpress/pull/2157)

### Fixed
- Create the venue detail block's cursor-position range from the editor canvas document instead of the admin document. [#2163](https://github.com/GatherPress/gatherpress/pull/2163)
- Keep the caret in the right place when adding or removing radio options in the editor. The option lookup now starts from the field being edited rather than the whole page, so it works in the iframed editor WordPress 7.1 makes unconditional, and a second radio field on the same post no longer steals the focus. [#2124](https://github.com/GatherPress/gatherpress/pull/2124)

## [0.35.1] - 2026-08-13
### Security
- Complete the redaction of RSVP responses marked anonymous. The responder's identity remained recoverable to unauthenticated visitors through the avatar URL's email hash, the raw identifier and site role in the REST response, the alt text the avatar block builds from the comment author, and the comments REST route. Anonymity now yields only to the capability that manages RSVPs, so contributors and authors no longer see through it. [#2148](https://github.com/GatherPress/gatherpress/pull/2148)
- Gate the RSVP update route on access to the event. It returned the full attendee list, recorded an RSVP into events the caller could not read, and disclosed the online-event link to whoever it had just joined. Magic-link tokens now authorize only the event they were issued for. [#2148](https://github.com/GatherPress/gatherpress/pull/2148)
- Keep capability-dependent RSVP records out of the shared response cache. Records are redacted according to who is reading them, but the cache was keyed on the event alone, so responses cached while an organizer viewed their own event were then served to unauthenticated visitors for the lifetime of the entry. [#2148](https://github.com/GatherPress/gatherpress/pull/2148)
- Keep email addresses out of public RSVP records. A response saved against an email address published that address as both the display name and the identifier, because reading a response did not carry the name it was saved with. Responses now report that name, and the address is limited to those who manage RSVPs. [#2148](https://github.com/GatherPress/gatherpress/pull/2148)
- Require read access to an event before serving its RSVP responses. The response endpoints validated that the post was an event but never that the caller could see it, so attendee lists for draft, pending, private, trashed and password-protected events were readable by anyone, and the event blocks made the same assumption from a preview flag that is a property of the request rather than of a post. [#2148](https://github.com/GatherPress/gatherpress/pull/2148)

### Fixed
- Link the display name in RSVP responses to the responder's profile, except when they are anonymous. [#2148](https://github.com/GatherPress/gatherpress/pull/2148)
- Show RSVP responses on draft and private events to viewers allowed to read them. [#2148](https://github.com/GatherPress/gatherpress/pull/2148)

## [0.35.0] - 2026-08-10
### Added
- Added an "Add New Venue" entry to the editor command palette, matching the "Add New Event" one core provides. [#1357](https://github.com/GatherPress/gatherpress/pull/1357)
- Container blocks (Add to Calendar, Modal Content, Online Event, RSVP, RSVP Form, RSVP Response, RSVP Template, Venue) now declare the WordPress 7.0 List View block support, and Block Guard extends to the new inspector List View tab so guarded blocks stay protected there. [#1934](https://github.com/GatherPress/gatherpress/pull/1934)
- Form Field blocks gain a prefill toggle for Text and Email field types: when enabled, a logged-in visitor sees the field pre-populated with their display name or account email. The RSVP form's Name and Email fields enable it by default, so logged-in users no longer retype their own details. [#1960](https://github.com/GatherPress/gatherpress/pull/1960)
- GatherPress blocks now identify user-editable content and content containers for WordPress content-only editing, including dynamic venue details that source their content from post meta. [#1953](https://github.com/GatherPress/gatherpress/pull/1953)
- Interactive Google maps now use the Maps JavaScript API when an API key is configured, unlocking hybrid and terrain map types. [#2003](https://github.com/GatherPress/gatherpress/pull/2003)
- Starter pattern definitions passed through the `gatherpress_event_starter_patterns` and `gatherpress_venue_starter_patterns` filters may now include a `postTypes` key to register a single pattern against specific post types instead of every post type sharing the support. [#1958](https://github.com/GatherPress/gatherpress/pull/1958)
- The Event Date block supports a new isLink attribute, matching the core Post Date block: toggle "Link to event" in the block settings to render the date as a link to the event. [#1935](https://github.com/GatherPress/gatherpress/pull/1935)

### Changed
- Clarified the RSVP Cleanup Interval setting description to explain that it multiplies the Cleanup Frequency. [#2043](https://github.com/GatherPress/gatherpress/pull/2043)
- Declare native return types on methods that only described them in a docblock, so static analysis verifies them instead of trusting the comment. No behavior change. [#1977](https://github.com/GatherPress/gatherpress/pull/1977)
- Document how companion plugins boot on the gatherpress_loaded lifecycle action. [#1987](https://github.com/GatherPress/gatherpress/pull/1987)
- Geocoded address labels are now composed through translatable format strings, so each locale's translators control component ordering (e.g. German "Hauptstraße 42, 10115 Berlin") in the editor's address suggestions and the saved address alike. The narrow `gatherpress_geocode_street_line` filter from 0.34.0 is replaced by `gatherpress_formatted_address`, which receives the full label plus every raw address component. [#1956](https://github.com/GatherPress/gatherpress/pull/1956)
- Mark classes that are not extension points as final, and drop return types that only existed for PHP 7.4. No behavior change; extending GatherPress continues to work through hooks, post type supports, and the abstract provider base classes. [#1975](https://github.com/GatherPress/gatherpress/pull/1975)
- Mark write-once properties readonly so immutability is enforced by the type system. No behavior change. [#1979](https://github.com/GatherPress/gatherpress/pull/1979)
- Mount the venue map through the Interactivity API so it works with Query Loop enhanced pagination, and drop React from the frontend map path. [#2010](https://github.com/GatherPress/gatherpress/pull/2010)
- Raised the minimum required PHP version from 7.4 to 8.1. [#1929](https://github.com/GatherPress/gatherpress/pull/1929)
- Rename the "team" credits group to "noteworthy", matching how WordPress presents its own release credits, and add the 0.35.0 credits file. [#2129](https://github.com/GatherPress/gatherpress/pull/2129)
- Resolved SonarCloud findings in the venue map block and closed two branch-coverage gaps in its helpers. [#2030](https://github.com/GatherPress/gatherpress/pull/2030)
- Rework Block Guard so it is far less obtrusive. The on/off toggle is gone: a guarded block is simply protected in the editor, so clicking it selects the whole block instead of grabbing an inner piece and pulling it out of place. Click the selected block again (or press Enter or Space) to edit inside it, and click away or select the block again to put the guard back on. Guarded blocks show a soft tint while selected, and the List View is never restricted, so inner blocks remain available there whenever you need them. [#1973](https://github.com/GatherPress/gatherpress/pull/1973)
- The admin RSVP badge hover and pending-count states now follow the selected WordPress admin color scheme, with the existing colors as fallbacks. [#1943](https://github.com/GatherPress/gatherpress/pull/1943)
- The GatherPress Icon block was removed in favor of the WordPress core Icon block (block templates now use core/icon), and the minimum required WordPress version was raised to 7.0. Run the GatherPress Alpha compatibility updates to migrate existing content. [#1931](https://github.com/GatherPress/gatherpress/pull/1931)
- The RSVP settings page now hides options that don't apply: the Open RSVP, Maximum Attendance Limit, Maximum Number of Guests, and Anonymous RSVP fields disappear when RSVP Mode is set to Disabled, and the Cleanup Frequency and Cleanup Interval fields disappear when RSVP cleanup is off. Powered by a new negation form for the settings `show_if` feature (`array( 'not' => … )`).
  
  Every GatherPress settings page slug is now suffixed with `_settings` for consistency — Events, Venues, Roles, Tools, Credits, and RSVP. Saved settings are unaffected; only the admin page URLs change (e.g. `…page=gatherpress_rsvp_settings`).
  
  The RSVP settings values now speak one vocabulary: RSVP Mode's on/off variants become `enabled`, `per_event_enabled`, `per_event_disabled` (Disabled unchanged), and the Cleanup toggle moves from `off`/`on` to `disabled`/`enabled`. A GatherPress Alpha migration rewrites saved values. [#1970](https://github.com/GatherPress/gatherpress/pull/1970)
- The RSVP system is rebuilt on a generic provider architecture: responses flow through identity providers (user account and email) registered in a provider registry, so plugins can add their own RSVP identity types. A new `gatherpress_loaded` action fires once GatherPress finishes bootstrapping — the hook where such providers register. [#1509](https://github.com/GatherPress/gatherpress/pull/1509)
- The Venue Map block now uses WordPress core's dimensions support: the map always fills its container (use alignments for wider layouts), and height is the only stored dimension — resized with the bottom drag handle or the core Dimensions panel, stored as a CSS value. The Default Width setting under Settings → Venues is removed; running the GatherPress Alpha migration is required for content saved with the old numeric attributes. [#1941](https://github.com/GatherPress/gatherpress/pull/1941)
- Use match expressions for the three switch statements that existed only to pick a value. No behavior change. [#1978](https://github.com/GatherPress/gatherpress/pull/1978)
- `Assets::get_asset_data()` is now public, so block templates and companion plugins can resolve a build asset's version and dependencies through the same memoized reader core uses. [#2030](https://github.com/GatherPress/gatherpress/pull/2030)

### Removed
- Removed the upcoming PHP 8.1 and WordPress 7.0 requirement notices, which are obsolete now that 0.35.0 requires both. [#2044](https://github.com/GatherPress/gatherpress/pull/2044)

### Fixed
- Activate dropdown and RSVP-response-toggle triggers with the Space key, honoring their announced button role. [#2070](https://github.com/GatherPress/gatherpress/pull/2070)
- Added `SEQUENCE` and `LAST-MODIFIED` to every VEVENT in the iCal feeds, so calendar clients recognize an edited event as a revision of the entry they already hold instead of keeping the original date. [#2059](https://github.com/GatherPress/gatherpress/pull/2059)
- Announce RSVP status changes, attendee counts, and online event link availability to screen readers. [#2015](https://github.com/GatherPress/gatherpress/pull/2015)
- Announce the active settings tab and RSVP status view to assistive technology, fix the profile date-time table's broken description reference, and give the RSVP count links accessible names. [#2093](https://github.com/GatherPress/gatherpress/pull/2093)
- Declare Interactivity API support on every block so Query Loops with enhanced pagination no longer flag GatherPress blocks as incompatible (the Leaflet-based venue map remains genuinely incompatible). [#2008](https://github.com/GatherPress/gatherpress/pull/2008)
- Editing a Form Field block's default value in the sidebar now updates the block's preview in the editor canvas immediately; previously the preview kept showing the old value until the editor was reloaded. [#1960](https://github.com/GatherPress/gatherpress/pull/1960)
- Fire registered_taxonomy_for_object_type for the topic/event pairing by wiring the taxonomy explicitly, so extenders can hook the connection. [#2006](https://github.com/GatherPress/gatherpress/pull/2006)
- Fixed a brand new event being marked as having unsaved changes before the author edits anything, which made the browser warn about leaving the page and enabled Save draft immediately. [#2074](https://github.com/GatherPress/gatherpress/pull/2074)
- Fixed bulk actions on the RSVPs screen doing nothing when used from a browser. The list table emitted its own nonce under the same `_wpnonce` name WordPress uses for the bulk form, so the value that reached the handler was the one it did not accept and every Approve, Unapprove, Spam or Delete was silently refused. [#2063](https://github.com/GatherPress/gatherpress/pull/2063)
- Fixed keyboard navigation on non-anchor modal triggers, where pressing Enter or Space did not open or close the modal. [#1985](https://github.com/GatherPress/gatherpress/pull/1985)
- Fixed the RSVP and nonce REST endpoints returning a 404 when pretty permalinks are disabled, by building the event REST API URL with rest_url() instead of a hardcoded /wp-json/ path. [#1945](https://github.com/GatherPress/gatherpress/pull/1945)
- Fixed the venue creation Save button not disabling while the request is in flight, which allowed repeated clicks to create multiple duplicate venue posts. [#1947](https://github.com/GatherPress/gatherpress/pull/1947)
- Give the interactive venue map an accessible name and region role, matching the static map variant's labeling. [#2090](https://github.com/GatherPress/gatherpress/pull/2090)
- Give the permalink-base and RSVP settings fields their accessible labels, which previously rendered empty. [#2072](https://github.com/GatherPress/gatherpress/pull/2072)
- Label each RSVP list-table row checkbox with the attendee it selects, matching core's list-table pattern. [#2080](https://github.com/GatherPress/gatherpress/pull/2080)
- Stop a duplicated or imported event losing its date. The default seeded for an event saved without one is now decided at shutdown rather than mid-insert, so dates that arrive after the post is created win over it. [#2116](https://github.com/GatherPress/gatherpress/pull/2116)
- Stop generating rewrite rules for the private RSVP status and provider comment taxonomies; their terms are never reachable through a URL. [#2005](https://github.com/GatherPress/gatherpress/pull/2005)
- Stop loading wp-date and moment.js on every front-end page; the timezone shim now only applies when something else already enqueued wp-date. [#1944](https://github.com/GatherPress/gatherpress/pull/1944)
- Venue blocks set to wide or full width now let their inner content expand with them: the block's inner layout no longer defaults to content-width constraint, and the frontend wrapper keeps the layout and block-supports classes WordPress generates instead of rebuilding a bare div. [#1941](https://github.com/GatherPress/gatherpress/pull/1941)

## [0.34.1] - 2026-07-22
### Added
- Warn sites running PHP below 8.1 or WordPress below 7.0 that GatherPress 0.35.0 raises those requirements. [#1983](https://github.com/GatherPress/gatherpress/pull/1983)

### Fixed
- Add the gatherpress_loaded action so companion plugins boot only after the requirements check passes, fixing a site-wide fatal when GatherPress Alpha is active and requirements fail. [#1983](https://github.com/GatherPress/gatherpress/pull/1983)
- Exclude .wp-env.test.json from the WordPress.org distribution package. [#1983](https://github.com/GatherPress/gatherpress/pull/1983)

## [0.34.0] - 2026-07-10
### Security
- Enforce per-post edit capability on venue / event meta and post-specific REST routes so unauthenticated or under-privileged callers cannot modify another user's events or venues. [#1520](https://github.com/GatherPress/gatherpress/pull/1520) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Lock down `GITHUB_TOKEN` permissions across CI workflows to least-privilege scopes, reducing the blast radius of a compromised workflow. [#1650](https://github.com/GatherPress/gatherpress/pull/1650) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Override vulnerable transitive npm dependencies (`qs`, `uuid`, `webpack-dev-server`) via npm overrides. [#1651](https://github.com/GatherPress/gatherpress/pull/1651) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Rate-limit the geocoding REST endpoints to prevent abuse-by-loop. [#1546](https://github.com/GatherPress/gatherpress/pull/1546) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Require the `promote_users` capability (not just per-event `edit_post`) before adding another user to the site when RSVPing them into an event, so editors and authors cannot enroll arbitrary users as subscribers — most impactful on multisite. Self-RSVP auto-join is unchanged. [#1839](https://github.com/GatherPress/gatherpress/pull/1839) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Split privileged PR workflows to remove the untrusted-checkout / cache-poisoning exposure that pull-request-target workflows otherwise inherit. [#1652](https://github.com/GatherPress/gatherpress/pull/1652) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)

### Added
- Add a block transform from `core/post-date` to `gatherpress/event-date`, re-implemented via the WordPress Block Transforms API. [#1565](https://github.com/GatherPress/gatherpress/pull/1565) [#1664](https://github.com/GatherPress/gatherpress/pull/1664) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Add a configurable RSVP mode with a sitewide disable switch and per-event control, plus an Open RSVP setting that lets non-logged-in users RSVP via magic-link comments. [#1468](https://github.com/GatherPress/gatherpress/pull/1468) [#1469](https://github.com/GatherPress/gatherpress/pull/1469) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Add a default template for the Event Query Loop block so it has a sensible starting point on themes that don't ship one. [#1399](https://github.com/GatherPress/gatherpress/pull/1399) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Add a setting for the Google Maps API key, so sites that prefer Google over OpenStreetMap can wire credentials in through the UI. [#1568](https://github.com/GatherPress/gatherpress/pull/1568) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Add a site health test that flags installs running on plain permalinks, since several GatherPress features (notably RSVP magic links and .ics downloads) require pretty permalinks. [#1660](https://github.com/GatherPress/gatherpress/pull/1660) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Add a `gatherpress.durationDefault` JavaScript filter to override the default event duration (in hours). The value is honored when it matches one of the available `durationOptions`, otherwise it falls back to the first available duration. [#1706](https://github.com/GatherPress/gatherpress/pull/1706) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Add a `gatherpress_geocode_street_line` filter to reorder the house number and street in geocoded address suggestion labels (e.g. `Hauptstraße 42` instead of `42 Hauptstraße`), so sites can match locale address conventions. [#1836](https://github.com/GatherPress/gatherpress/pull/1836) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Add a `show_if` field key to the Settings API so settings fields can be conditionally hidden based on the value of other fields. [#1634](https://github.com/GatherPress/gatherpress/pull/1634) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Added user documentation for the subscribable iCal calendar feeds. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Add network-wide GatherPress settings with per-option inheritance so multisite installs can share or override individual settings at the site level. [#1500](https://github.com/GatherPress/gatherpress/pull/1500) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Add server-rendered static maps to the venue-map block, with a regenerate button, prewarming, retina (2×) srcset rendering, a scale attribute, and Inspector polish. Editor previews now poll for async-arriving map descriptors so the block reflects geocode-on-save state in real time. [#1480](https://github.com/GatherPress/gatherpress/pull/1480) [#1483](https://github.com/GatherPress/gatherpress/pull/1483) [#1485](https://github.com/GatherPress/gatherpress/pull/1485) [#1489](https://github.com/GatherPress/gatherpress/pull/1489) [#1491](https://github.com/GatherPress/gatherpress/pull/1491) [#1492](https://github.com/GatherPress/gatherpress/pull/1492) [#1497](https://github.com/GatherPress/gatherpress/pull/1497) [#1498](https://github.com/GatherPress/gatherpress/pull/1498) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Add starter pattern pickers to the Event, Venue, RSVP Form, RSVP Response, and RSVP blocks, plus an Event Query Loop starter pattern with a Start blank event scaffold. Patterns are hookable so themes can register their own. [#1571](https://github.com/GatherPress/gatherpress/pull/1571) [#1578](https://github.com/GatherPress/gatherpress/pull/1578) [#1579](https://github.com/GatherPress/gatherpress/pull/1579) [#1580](https://github.com/GatherPress/gatherpress/pull/1580) [#1581](https://github.com/GatherPress/gatherpress/pull/1581) [#1582](https://github.com/GatherPress/gatherpress/pull/1582) [#1584](https://github.com/GatherPress/gatherpress/pull/1584) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Add tag-driven release automation. Pushing a stable tag now triggers a workflow that builds a versioned distro zip, rolls up `.github/changelog/*` into a new `CHANGELOG.md` section (auto-PR'd back to develop), creates a GitHub Release with the zip attached, and deploys to wordpress.org. Pre-release tags (alpha/beta/rc) produce a GitHub Pre-Release with the `[Unreleased]` changelog snapshot and skip the wp.org deploy. See `docs/developer/release-process.md`. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Add the Event Archive setting so site organizers can choose whether the post-type archive defaults to upcoming, past, or is disabled. [#1587](https://github.com/GatherPress/gatherpress/pull/1587) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Add the `gatherpress-event-date` post type support so any post type can opt into event datetime storage, the `gatherpress_events` DB table, date-based query ordering, and the Event Date / Add to Calendar blocks. [#1440](https://github.com/GatherPress/gatherpress/pull/1440) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Add the `gatherpress-rsvp` post type support so any post type can opt into the comment-based RSVP system, attendee management, waiting lists, and the RSVP block family. [#1444](https://github.com/GatherPress/gatherpress/pull/1444) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Add the `gatherpress-venue` and `gatherpress-online-event` post type supports so venue association and online-event link handling can be enabled on any custom event post type. [#1453](https://github.com/GatherPress/gatherpress/pull/1453) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Add venue address autocomplete search powered by the Photon geocoder, with a rate-limited REST endpoint and graceful fallback to manual entry. [#1451](https://github.com/GatherPress/gatherpress/pull/1451) [#1546](https://github.com/GatherPress/gatherpress/pull/1546) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Adopt the Jetpack changelogger workflow with a per-PR `.github/changelog/*` file format and a rolled-up `CHANGELOG.md`. Backfills history from 0.27.0. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Documented the GDPR opt-in steps for event update emails in the privacy docs. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Expose the `gatherpress_venue_map_prewarm_pre_enqueue_job` filter so extensions can short-circuit individual venue-map prewarm jobs (useful for sites with hundreds of venues where a `switch_theme` would otherwise flood WP-Cron with warm jobs). [#1504](https://github.com/GatherPress/gatherpress/pull/1504) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Expose WordPress Geodata standard meta on venue post types so third-party themes and plugins that consume `geo_latitude` / `geo_longitude` / `geo_address` work out of the box. [#1471](https://github.com/GatherPress/gatherpress/pull/1471) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Extract the `gatherpress-shadow-source` primitive. Hidden `_<post_type>` taxonomies with post-name-derived terms can now be enabled on any post type, providing the foundation for the venue ⇄ event tagging mechanism and letting companion plugins register their own source-style CPTs (productions, organizers, etc.). [#1569](https://github.com/GatherPress/gatherpress/pull/1569) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Integrate with the Advanced Query Loop plugin, including a Venue facet in the taxonomy filter. [#1411](https://github.com/GatherPress/gatherpress/pull/1411) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- New documentation about customizable Playground previews per pull-request [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Persist structured venue address fields (house number, street, city, county, state, postcode, country, country code) via an async geocode-on-save cron handler. Exposed via individual meta keys for block bindings. [#1517](https://github.com/GatherPress/gatherpress/pull/1517) [#1530](https://github.com/GatherPress/gatherpress/pull/1530) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Refactor the Settings API with flat storage, a config-driven architecture, import / export, and reorganized tabs. [#1434](https://github.com/GatherPress/gatherpress/pull/1434) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Support the Interactivity API's `clientNavigation` flag for the venue block so navigation between venue pages stays SPA-style on themes that opt in. [#1464](https://github.com/GatherPress/gatherpress/pull/1464) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)

### Changed
- Apply the GatherPress hook naming convention across the codebase. New `shadow_*` subsystem row added to the hooks-naming-convention doc. [#1550](https://github.com/GatherPress/gatherpress/pull/1550) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Apply the WordPress 6.8 `__next40pxDefaultSize` opt-in to every `SelectControl` instance so admin form controls match the upcoming default sizing. [#1661](https://github.com/GatherPress/gatherpress/pull/1661) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Bump 'Tested up to' to WordPress 7.0. [#1649](https://github.com/GatherPress/gatherpress/pull/1649) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Calendar endpoint registration is now an explicit `(new Foo(...))->init()` chain instead of a side effect of `new Foo(...)`. The `Calendar\\Endpoint` constructor only stores validated args; `init()` performs rewrite-rule registration and hook wiring, and returns `$this` for chaining. Fixes five SonarCloud `php:S1848` bugs flagged on `Calendar\\Setup` and makes the registration side effect surface at the call site. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Each post type supporting RSVPs now gets its own RSVPs admin page, scoped to that post type. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Enforce per-post edit capability on venue / event meta and post-specific REST routes. [#1520](https://github.com/GatherPress/gatherpress/pull/1520) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Extend the admin list-table columns, sorting, and views to every event-supporting post type — not just the built-in `gatherpress_event`. [#1467](https://github.com/GatherPress/gatherpress/pull/1467) [#1619](https://github.com/GatherPress/gatherpress/pull/1619) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Extract `Event\Meta` and `Venue\Meta` from their respective `Setup` classes so meta registration lives in a dedicated, testable component. [#1542](https://github.com/GatherPress/gatherpress/pull/1542) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Flatten `Event_*` classes into the `GatherPress\Core\Event` subnamespace. `Event_Admin_List` is extracted into its own class. [#1450](https://github.com/GatherPress/gatherpress/pull/1450) [#1508](https://github.com/GatherPress/gatherpress/pull/1508) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Flatten `Rsvp_*` classes into the `GatherPress\Core\Rsvp` subnamespace. [#1524](https://github.com/GatherPress/gatherpress/pull/1524) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Flatten `Venue_*` classes into the `GatherPress\Core\Venue` subnamespace. [#1522](https://github.com/GatherPress/gatherpress/pull/1522) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- GatherPress UI strings now pull from each post type's registered labels rather than hardcoding 'Event' / 'Venue'. Custom event-supporting post types see their own labels everywhere in the settings sub-menus, admin list, sidebar panels, and Query block UI. [#1627](https://github.com/GatherPress/gatherpress/pull/1627) [#1629](https://github.com/GatherPress/gatherpress/pull/1629) [#1631](https://github.com/GatherPress/gatherpress/pull/1631) [#1647](https://github.com/GatherPress/gatherpress/pull/1647) [#1659](https://github.com/GatherPress/gatherpress/pull/1659) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Generalize the `gatherpress/venue` block and the `gatherpress/event-query` block's contextual toggle to work with any `gatherpress-shadow-source` post type (productions, tours, organizers, etc.), not just venues. Adds a new `gatherpress_shadow_taxonomy_object_types` filter so extensions declaratively wire their shadow taxonomy to event CPTs, plus two reusable `Shadow_Source` helpers (`resolve_post_from_query_context`, `build_tax_query_clause`) for custom Query Loops. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Honor the WordPress comment privacy filters when inserting RSVP comments. [#1470](https://github.com/GatherPress/gatherpress/pull/1470) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Include `SECURITY.md` in the distributed plugin zip. `wp-scripts plugin-zip` ignores `.distignore` and builds from a fixed allowlist, so a `package.json` `files` list now pins the shipped fileset and adds the security policy. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Lowered the default Venue Map zoom level from 18 to 16 so new venue maps show more neighborhood context. Sites that already set a custom Default Zoom Level are unaffected. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Make `postIdOverride` work for the event and venue blocks, with the dim-gate suppressed on non-event hosts when the override resolves. [#1552](https://github.com/GatherPress/gatherpress/pull/1552) [#1554](https://github.com/GatherPress/gatherpress/pull/1554) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Move RSVP-related settings to a dedicated RSVP settings panel and relocate the online event link to Venue settings for better organization. [#1394](https://github.com/GatherPress/gatherpress/pull/1394) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Move the gatherpress-utility-style enqueue onto `enqueue_block_assets` so it reaches the editor iframe in FSE themes. [#1655](https://github.com/GatherPress/gatherpress/pull/1655) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Re-implement block-unregistration handling and clean up legacy unregister flow. [#1409](https://github.com/GatherPress/gatherpress/pull/1409) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Re-implement the calendar .ics download endpoint with proper rewrites and feed handling, replacing the legacy Event ICS code. [#1669](https://github.com/GatherPress/gatherpress/pull/1669) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Read `isEditorPanelOpened` from `core/editor` instead of `core/edit-post`, silencing a WordPress 6.5 deprecation warning. [#1653](https://github.com/GatherPress/gatherpress/pull/1653) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Refactor the venue-detail block architecture and fix context handling so it composes cleanly inside Query Loops and FSE templates. [#1391](https://github.com/GatherPress/gatherpress/pull/1391) [#1405](https://github.com/GatherPress/gatherpress/pull/1405) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Refactor the venue map block into a swappable provider strategy so Google Maps and OpenStreetMap (and future providers) share a common interface. [#1534](https://github.com/GatherPress/gatherpress/pull/1534) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Rename the `safeHTML` helper to `stripScriptsAndEventHandlers` and document its narrow scope (it strips `<script>` tags and `on*=` event handlers — it is not a full HTML sanitizer). [#1545](https://github.com/GatherPress/gatherpress/pull/1545) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Rename `OnlineEventLink` to `OnlineEvent` and remove the legacy Listener / Broadcaster code that was no longer used. [#1420](https://github.com/GatherPress/gatherpress/pull/1420) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Replace the original RSVP / RSVP Response / RSVP Template / Venue blocks with their V2 equivalents that shipped in 0.32.0. The V2 naming is dropped now that the new blocks are canonical. [#1407](https://github.com/GatherPress/gatherpress/pull/1407) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Restructure settings tabs — Date & Time moves under Events, Maps moves under a new Venues tab. `Venue` splits into an instance class plus a `Venue_Setup` singleton. [#1477](https://github.com/GatherPress/gatherpress/pull/1477) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Separate `README.md` (GitHub-facing) and `readme.txt` (wp.org-facing) so each surface gets content tailored to its audience. [#1423](https://github.com/GatherPress/gatherpress/pull/1423) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Stop dimming GatherPress blocks inside Query Loop contexts when valid event context is present. [#1549](https://github.com/GatherPress/gatherpress/pull/1549) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Support arbitrarily deep namespaces in the GatherPress class autoloader. [#1526](https://github.com/GatherPress/gatherpress/pull/1526) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- The Default Map Type venue setting now only appears when the Google Maps platform is selected. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- The editor's "already passed" notice now uses the post type's own singular label, so a custom event-supporting post type (e.g. a `production`) reads "Production has already passed." instead of the hardcoded "event". [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Updated Settings screens and Editor UI to better reflect the registered post type & taxonomy labels. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Updated the configuration guide for the 0.34.0 settings screens. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Updated the features list and static-map docs for 0.34.0. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Use the WordPress-native taxonomy column for venues in the events admin list, replacing the custom column. [#1544](https://github.com/GatherPress/gatherpress/pull/1544) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Verified and updated the RSVP system docs for the shipped 0.34.0 behavior. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- WordPress conventions sweep across the codebase (blank line after class openings per WP core style, JS docblock dependency-header normalization, `str_contains` / `str_starts_with` migration from `strpos`), plus two small settings panel fixes. [#1589](https://github.com/GatherPress/gatherpress/pull/1589) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)

### Removed
- Remove the unused public `event/events-list` REST endpoint (and its `events_list`/`max_number` handlers). The route had no callers in the plugin or build output and exposed event RSVP data on a public, unauthenticated GET; the same data is already rendered on public event pages, so nothing relied on it. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Remove the `window.GatherPress` global in favor of editor settings, interactivity state, and per-block data stores. [#1465](https://github.com/GatherPress/gatherpress/pull/1465) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)

### Fixed
- Add the `gatherpress_exclude_rsvp_from_comment_query` filter so integrations (like comment moderation plugins) can opt back into seeing RSVP comments in the comment query. [#1640](https://github.com/GatherPress/gatherpress/pull/1640) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Center the RSVP Response display name again on WordPress versions where the comment author name block moved text alignment to the typography block support. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Deduplicate admin column sorting in `Event_Setup` and fix SQL identifier quoting on the sort query. [#1449](https://github.com/GatherPress/gatherpress/pull/1449) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Editor no longer forces the events admin list back to the Upcoming filter when the user explicitly selects All — the previously-saved filter sticks. [#1515](https://github.com/GatherPress/gatherpress/pull/1515) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Event Query block no longer lists past events on the front end when its saved query omits the event type; it now defaults to upcoming, matching the editor. [#1806](https://github.com/GatherPress/gatherpress/pull/1806) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Event Query blocks placed in a Single Event block template now filter by the viewed event's season/venue and can exclude the current event on the frontend, instead of rendering every event unfiltered. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Event Query blocks placed inside a block template no longer leave the editor preview spinning indefinitely. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Fix a datetime-picker stack overflow when pressing the down-arrow on the year field in relative mode. [#1621](https://github.com/GatherPress/gatherpress/pull/1621) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Fix anonymous RSVP deletion breaking magic-link tokens. [#1424](https://github.com/GatherPress/gatherpress/pull/1424) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Fix Dropdown block not resetting the trigger label or selected index when the default selected item is deleted in Select Mode. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Fixed the event-date block incorrectly showing the edited event's dates for all events inside a query loop on an event post. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Fixed the Event Query block hanging on an endless spinner when its post type is switched to one that does not support event dates. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Fix ICS export escaping of lowercase `n` characters in event titles and descriptions. [#1416](https://github.com/GatherPress/gatherpress/pull/1416) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Fix initial context for event date supporting types inside venue block [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Fix misleading single-event iCal URL in calendar test fixtures. [#1730](https://github.com/GatherPress/gatherpress/pull/1730) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Fix the default archive temporal handling (upcoming / past / none) for event-supporting custom post types. The `gatherpress_event_archive_mode` filter receives the queried post type as its second argument. [#1624](https://github.com/GatherPress/gatherpress/pull/1624) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Fix the Event Query Settings panel and REST collection params so they work for any event-supporting post type. [#1622](https://github.com/GatherPress/gatherpress/pull/1622) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Fix the orderby behavior of the default Past events filter. [#1442](https://github.com/GatherPress/gatherpress/pull/1442) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Fix the Post Date block to display the event date when the 'use event date for post date' setting is enabled. [#1430](https://github.com/GatherPress/gatherpress/pull/1430) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Fix timezone parsing so option values can no longer leak HTML attributes into rendered markup. [#1558](https://github.com/GatherPress/gatherpress/pull/1558) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Fix venue sorting in the admin venues list. [#1448](https://github.com/GatherPress/gatherpress/pull/1448) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Follow-up to the 0.33.3 protected-meta hardening. Additional GatherPress meta keys are now protected from the Custom Fields panel to prevent stale data overwrites on event save. [#1387](https://github.com/GatherPress/gatherpress/pull/1387) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Gate the 'Send Updates' email notice so it only appears on event-supporting post types, and surface post-type-aware label / pattern filters for related UI. [#1598](https://github.com/GatherPress/gatherpress/pull/1598) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Guard the RSVP block against a malformed `serializedInnerBlocks` attribute so a bad stored value degrades gracefully instead of crashing the editor with "RSVP block has encountered an error and cannot be previewed". [#1704](https://github.com/GatherPress/gatherpress/pull/1704) [#1713](https://github.com/GatherPress/gatherpress/pull/1713) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Harden asset metadata loading so build dependency/version data is read correctly even if the asset file was already loaded in the request. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Hide the Filter by Current Venue toggle when the host post type doesn't support venues, and gate the Event Query Settings panel by context. [#1566](https://github.com/GatherPress/gatherpress/pull/1566) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Hide the RSVPs admin menu when no post type supports the RSVP feature. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Invalidate caches on RSVP token redemption and bypass page cache for magic-link URLs so the user sees the result of their RSVP immediately. [#1636](https://github.com/GatherPress/gatherpress/pull/1636) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Link PR numbers in CHANGELOG.md to their pull requests. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Make the Online Event Link field a URL input and add spacing between the toggle and the field [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Multiple JS fixes for blocks inside FSE templates. [#1459](https://github.com/GatherPress/gatherpress/pull/1459) [#1461](https://github.com/GatherPress/gatherpress/pull/1461) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Only show "Venue Settings" panel for post types supporting `gatherpress-venue-information` [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Open RSVP attendees are now correctly promoted from the waiting list when a spot opens up. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Pre-release tags (alpha / beta / rc) now produce a release body containing the rolled-up changelog of every queued entry, computed in an ephemeral checkout so the entry files stay in place for the eventual stable release. Previously the body only showed CHANGELOG.md's `[Unreleased]` section, which is empty until the stable rollup happens, so testers downloading pre-release zips never saw what they were testing. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Prevent a fatal error when the event REST response is prepared without an id field (e.g. a _fields= request that excludes it). [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Prevent a successful RSVP from showing a false "RSVP API request failed" alert and a broken modal when the block's state markup is malformed or incomplete. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Read SVGs from the filesystem instead of issuing an HTTP self-request, fixing icon-block rendering on hosts behind authenticating reverse proxies. [#1455](https://github.com/GatherPress/gatherpress/pull/1455) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Refuse activation when duplicate GatherPress folders are on disk to prevent silent class collisions. [#1560](https://github.com/GatherPress/gatherpress/pull/1560) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Remove the dead `RichText` `onSplit` prop on the dropdown-item block, silencing a WordPress 6.4 deprecation warning. [#1663](https://github.com/GatherPress/gatherpress/pull/1663) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Render the Duration select with whatever duration options are provided, defaulting to the first available option when the built-in 2-hour default is filtered out via `gatherpress.durationOptions`, instead of dropping straight to the end-time picker. [#1706](https://github.com/GatherPress/gatherpress/pull/1706) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Replace custom-made "Start blank" logic with registerBlockVariation() calls, like it is intended by WP core. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Return 404 for the event archive URL when no matching page exists, instead of rendering an empty archive. [#1381](https://github.com/GatherPress/gatherpress/pull/1381) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- RSVP requests no longer throw and leave the UI inconsistent when the server returns a success response with a missing or partial responses object. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- RSVP status changes now save correctly from event archive and Query Loop pages, not only from individual event pages. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Scope the RSVP UI to the `gatherpress-rsvp` support so non-RSVP event post types don't see RSVP fields. [#1594](https://github.com/GatherPress/gatherpress/pull/1594) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Set `referrerPolicy: 'no-referrer-when-downgrade'` on OpenStreetMap tile requests so tile providers that gate access on the `Referer` header (e.g. CARTO basemaps) receive the request correctly. [#1433](https://github.com/GatherPress/gatherpress/pull/1433) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Several improvements and bug fixes to the Event Query Loop block surface (template handling, attribute migration, pattern selection). [#1396](https://github.com/GatherPress/gatherpress/pull/1396) [#1398](https://github.com/GatherPress/gatherpress/pull/1398) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Show "Exclude current event" toggle only when queried post type matches the currently edited post type. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Show a clear "Map could not be loaded" state instead of a blank gray box when the interactive map's tile provider fails to serve tiles (e.g. CartoDB returning 502s for uncached high-zoom tiles). A failed tile fetch no longer leaves the map silently empty. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Stopped the RSVP attendance modal from flickering when the Number of Guests field was changed. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Stop the front-end RSVP button from vanishing when a request fails or the block markup is incomplete. The status switcher now falls back to the no_status state when no inner block matches, the request handler guards against missing/non-JSON responses and surfaces an error instead of failing silently, and the post-RSVP modal logic no longer throws on malformed markup. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- Stop the venue map from breaking out of the body on narrow viewports. With an auto width, the inline `height` + `aspect-ratio` pair resolved to a fixed pixel width (300px tall at 2/1 → 600px wide) that overflowed mobile screens; the wrapper is now capped to its container width. [#1703](https://github.com/GatherPress/gatherpress/pull/1703) [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- The event-date block inside a venue block with a source post type (e.g. productions/seasons) now shows the related source post's date instead of the host event's date in the editor. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- The events list REST endpoint now always returns an array for the current_user field instead of an empty string when no RSVP exists. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- The RSVP manager in the editor now shows an error notice instead of silently clearing the attendee list when an RSVP request fails. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)
- The venue-map block returned new empty-object references from its useSelect selector on every render, triggering Gutenberg's "Non-equal value keys" warning and causing unnecessary re-renders when no venue address was set. [#1917](https://github.com/GatherPress/gatherpress/pull/1917)

## [0.33.3] - 2026-02-16
### Fixed
- Protect GatherPress meta from the Custom Fields panel to prevent stale data overwrites on event save. [#1383](https://github.com/GatherPress/gatherpress/pull/1383)

## [0.33.2] - 2026-02-08
### Fixed
- Fix "not allowed to edit custom field" error when publishing events. [#1375](https://github.com/GatherPress/gatherpress/pull/1375)

## [0.33.1] - 2026-01-30
### Fixed
- Fix `.ics` downloads on sites with custom permalinks, auto-flush rewrite rules on plugin update, and resolve add-to-calendar block context inside Query Loops. [#1356](https://github.com/GatherPress/gatherpress/pull/1356)

## [0.33.0] - 2026-01-10
### Added
- New `gatherpress/event-query` block variation of `core/query` so theme authors can build event-aware loops from any template. [#962](https://github.com/GatherPress/gatherpress/pull/962)
- New `gatherpress/rsvp-form` block with token-based authentication, anonymous submissions, guest counts, and configurable form-field blocks. [#1106](https://github.com/GatherPress/gatherpress/pull/1106) [#1116](https://github.com/GatherPress/gatherpress/pull/1116) [#1168](https://github.com/GatherPress/gatherpress/pull/1168) [#1179](https://github.com/GatherPress/gatherpress/pull/1179)
- New `gatherpress/add-to-calendar` block with cleaner architecture, replacing the legacy attendee-list-only Add to Calendar markup. [#1068](https://github.com/GatherPress/gatherpress/pull/1068)
- Block Guard feature for query-loop integration so editor previews stay interactive without breaking save flow. [#1159](https://github.com/GatherPress/gatherpress/pull/1159)
- Auto-generated developer hook docs under `docs/developer/hooks/`, regenerated by CI on every push to `develop`. [#1135](https://github.com/GatherPress/gatherpress/pull/1135)
- Display options for the Event Date block (date format, time format, separator). [#1155](https://github.com/GatherPress/gatherpress/pull/1155)
- Filter `gatherpress_default_duration_options` to customize the duration dropdown options. [#882](https://github.com/GatherPress/gatherpress/pull/882)
- RSS feed for past events. [#1189](https://github.com/GatherPress/gatherpress/pull/1189)
- Loading animation while the RSVP API is in flight. [#1208](https://github.com/GatherPress/gatherpress/pull/1208)
- GDPR-compliant opt-in filter for event notifications. [#1225](https://github.com/GatherPress/gatherpress/pull/1225)
- Improved security policy with detailed reporting guidelines. [#1321](https://github.com/GatherPress/gatherpress/pull/1321)

### Changed
- Refactor RSVP form processing into a centralized helper class; UI polish across the RSVP block family. [#1224](https://github.com/GatherPress/gatherpress/pull/1224)
- Refactor CSS class naming across blocks to a consistent component pattern. [#1183](https://github.com/GatherPress/gatherpress/pull/1183)
- Improve autoloader flexibility by removing hardcoded directory mappings. [#1199](https://github.com/GatherPress/gatherpress/pull/1199)
- Tie submitted RSVP emails to existing users when possible; fix comment approval flow. [#1213](https://github.com/GatherPress/gatherpress/pull/1213)
- Add support for WordPress 6.9. [#1236](https://github.com/GatherPress/gatherpress/pull/1236)
- Add support for PHP 8.4 in the test matrix. [#1147](https://github.com/GatherPress/gatherpress/pull/1147)
- Move build directory out of the repository in favor of release artifacts. [#1066](https://github.com/GatherPress/gatherpress/pull/1066)
- Update `register_setting` calls to use sanitize callbacks. [#1074](https://github.com/GatherPress/gatherpress/pull/1074)
- Replace deprecated WordPress admin notice markup with `wp_admin_notice()`. [#1080](https://github.com/GatherPress/gatherpress/pull/1080)
- Simplify rewrite rules flushing by leveraging WordPress core's mechanism. [#1231](https://github.com/GatherPress/gatherpress/pull/1231)
- Add gesture-handling library so Leaflet maps don't hijack page scroll. [#1089](https://github.com/GatherPress/gatherpress/pull/1089)
- Update RSVP column on the admin events list. [#1237](https://github.com/GatherPress/gatherpress/pull/1237)
- Add post-type-aware event validation and past-event handling for the RSVP form visibility system. [#1239](https://github.com/GatherPress/gatherpress/pull/1239)
- Multisite test coverage added to the suite. [#1291](https://github.com/GatherPress/gatherpress/pull/1291)

### Fixed
- Resolve translation-loading error by moving GP core function to the `init` hook. [#1055](https://github.com/GatherPress/gatherpress/pull/1055)
- Allow multiple `gatherpress/venue` blocks per event. [#1095](https://github.com/GatherPress/gatherpress/pull/1095)
- Fix critical error when WPForms Pro is also installed. [#1118](https://github.com/GatherPress/gatherpress/pull/1118)
- Fix Block Guard behavior in FSE templates. [#1119](https://github.com/GatherPress/gatherpress/pull/1119)
- Fix Block Guard inside query-loop blocks. [#1159](https://github.com/GatherPress/gatherpress/pull/1159)
- Fix RSVP block dimming, focus trap, and button-block targeting. [#1244](https://github.com/GatherPress/gatherpress/pull/1244) [#1256](https://github.com/GatherPress/gatherpress/pull/1256) [#1269](https://github.com/GatherPress/gatherpress/pull/1269)
- Restrict the RSVP "view" filter to RSVP comment types so counts and the "Mine" filter are correct. [#1133](https://github.com/GatherPress/gatherpress/pull/1133)
- Prevent generic comment notifications from being sent to event authors when an RSVP comment is left. [#1218](https://github.com/GatherPress/gatherpress/pull/1218)
- Honor WordPress comment privacy filters on RSVP inserts. [#1470](https://github.com/GatherPress/gatherpress/pull/1470)
- Fix date-picker relative-mode behavior so duration offset is maintained when the start date changes. [#1219](https://github.com/GatherPress/gatherpress/pull/1219)
- Fix Event Query block toggle on hosts where `array_filter` was stripping `0` values. [#1235](https://github.com/GatherPress/gatherpress/pull/1235)
- Fix Moment Timezone error for sites configured with a Manual UTC Offset. [#1336](https://github.com/GatherPress/gatherpress/pull/1336)
- Fix UI/UX bug where dropdown children were not auto-expanding on parent select. [#1333](https://github.com/GatherPress/gatherpress/pull/1333)
- Fix hardcoded comment-type assumptions so third-party comment plugins keep working. [#1226](https://github.com/GatherPress/gatherpress/pull/1226)
- Fix `extract-wp-hooks` action when no new hooks are present. [#1230](https://github.com/GatherPress/gatherpress/pull/1230)
- Don't ship the `.wordpress-org` directory in plugin releases. [#1104](https://github.com/GatherPress/gatherpress/pull/1104)

### Removed
- Remove `window.GatherPress` global in favor of editor settings, interactivity state, and data stores. [#1465](https://github.com/GatherPress/gatherpress/pull/1465)

## [0.32.3] - 2025-07-09
### Fixed
- Maintenance release with PHP / WordPress compatibility fixes and translation updates carried forward from `develop`. [#1117](https://github.com/GatherPress/gatherpress/pull/1117)

## [0.32.2] - 2025-05-01
### Fixed
- Maintenance release rolling up post-0.32.1 fixes. [#1072](https://github.com/GatherPress/gatherpress/pull/1072)

## [0.32.1] - 2025-04-23
### Added
- `author` support for the event and venue post types so post author appears in block bindings and admin UI. [#1050](https://github.com/GatherPress/gatherpress/pull/1050) [#1052](https://github.com/GatherPress/gatherpress/pull/1052)

### Changed
- Composer dependency refresh. [#1058](https://github.com/GatherPress/gatherpress/pull/1058)

## [0.32.0] - 2025-04-12
### Added
- V2 of the RSVP and RSVP Response blocks with a templating system for attending / not-attending / waiting-list / past / no-status states. [#959](https://github.com/GatherPress/gatherpress/pull/959)
- RSVP Anonymous Checkbox block with per-event opt-in. [#979](https://github.com/GatherPress/gatherpress/pull/979)
- RSVP guest feature with configurable per-event guest count. [#975](https://github.com/GatherPress/gatherpress/pull/975)
- Save RSVP commenter IP address. [#1008](https://github.com/GatherPress/gatherpress/pull/1008)
- Block Guard primitive that lets RSVP and RSVP Response blocks integrate cleanly with the Query Loop block. [#1023](https://github.com/GatherPress/gatherpress/pull/1023)
- Dynamic login and registration links so the RSVP login prompt respects WordPress core settings. [#1027](https://github.com/GatherPress/gatherpress/pull/1027)
- New "Add to calendar" block variation. [#954](https://github.com/GatherPress/gatherpress/pull/954)
- New calendar REST endpoints with documentation and unit tests. [#927](https://github.com/GatherPress/gatherpress/pull/927) [#928](https://github.com/GatherPress/gatherpress/pull/928) [#929](https://github.com/GatherPress/gatherpress/pull/929)
- Hookable patterns infrastructure with slot fills and developer docs. [#888](https://github.com/GatherPress/gatherpress/pull/888)
- New block variation loading mechanism. [#898](https://github.com/GatherPress/gatherpress/pull/898)
- Toggle for showing/hiding latitude and longitude on the Venue block. [#877](https://github.com/GatherPress/gatherpress/pull/877)
- Portuguese (Brazil) locale added to the screenshot generator. [#963](https://github.com/GatherPress/gatherpress/pull/963)
- Block context now propagates to the Event Date block. [#990](https://github.com/GatherPress/gatherpress/pull/990)

### Changed
- RSVP storage migrates from the custom `gp_rsvps` table to the WordPress `comments` table, simplifying queries and aligning with WP conventions. [#692](https://github.com/GatherPress/gatherpress/pull/692)
- Make event query respect `orderBy`, `order`, and "unfinished events". [#889](https://github.com/GatherPress/gatherpress/pull/889)
- Rename "responses" to "records" so the word isn't repeated in data structures. [#997](https://github.com/GatherPress/gatherpress/pull/997)
- Unit test coverage increased substantially across Event, RSVP, Block Guard, Dropdown_Item, Validate, General_Block, Modal, Settings, Event Query, RSVP Query, and global JS helpers. [#1002](https://github.com/GatherPress/gatherpress/pull/1002) [#1003](https://github.com/GatherPress/gatherpress/pull/1003) [#1007](https://github.com/GatherPress/gatherpress/pull/1007) [#1010](https://github.com/GatherPress/gatherpress/pull/1010) [#1012](https://github.com/GatherPress/gatherpress/pull/1012) [#1013](https://github.com/GatherPress/gatherpress/pull/1013) [#1014](https://github.com/GatherPress/gatherpress/pull/1014) [#1015](https://github.com/GatherPress/gatherpress/pull/1015) [#1017](https://github.com/GatherPress/gatherpress/pull/1017) [#1018](https://github.com/GatherPress/gatherpress/pull/1018) [#1031](https://github.com/GatherPress/gatherpress/pull/1031)
- Use focus-trap helper on the RSVP modal so keyboard navigation stays inside the dialog. [#985](https://github.com/GatherPress/gatherpress/pull/985)
- Update Add to Calendar icon styling. [#1004](https://github.com/GatherPress/gatherpress/pull/1004)
- Remove global JS file and rework into per-block helpers. [#986](https://github.com/GatherPress/gatherpress/pull/986)
- Make the login / registration links dynamic. [#1027](https://github.com/GatherPress/gatherpress/pull/1027)
- Node version + package updates. [#1029](https://github.com/GatherPress/gatherpress/pull/1029)

### Removed
- Remove `initialDecline` functionality. [#1019](https://github.com/GatherPress/gatherpress/pull/1019)
- Comment out legacy Add to Calendar code (replaced by new block, see 0.33.0). [#987](https://github.com/GatherPress/gatherpress/pull/987)

### Fixed
- Fix the waiting-list check when max attendance is `0` (interpreted as unlimited). [#999](https://github.com/GatherPress/gatherpress/pull/999)
- Fix dropdown bug in the RSVP Response block. [#1034](https://github.com/GatherPress/gatherpress/pull/1034)
- Fix focusable elements inside Block Guard overlay. [#1035](https://github.com/GatherPress/gatherpress/pull/1035)
- Fix event panels not loading on truly-new events. [#1028](https://github.com/GatherPress/gatherpress/pull/1028)
- Fix regex potentially vulnerable to super-linear runtime due to backtracking. [#1032](https://github.com/GatherPress/gatherpress/pull/1032)
- Many a11y improvements (modal aria, focus traps, color contrast). [#972](https://github.com/GatherPress/gatherpress/pull/972)

## [0.31.0] - 2024-10-04
### Added
- Customizable rewrite bases for post types and taxonomies. [#812](https://github.com/GatherPress/gatherpress/pull/812)
- New `gatherpress/event-date` block UI with refactored controls and renamed files for consistency. [#820](https://github.com/GatherPress/gatherpress/pull/820) [#873](https://github.com/GatherPress/gatherpress/pull/873)
- Customizable `Event->get_formatted_datetime()` (now public). [#878](https://github.com/GatherPress/gatherpress/pull/878)
- New developer docs section for running PHPUnit via `wp-env`. [#879](https://github.com/GatherPress/gatherpress/pull/879)
- Refactor REST API validation into its own class. [#883](https://github.com/GatherPress/gatherpress/pull/883)
- PHPStan static analysis with 36 small bug fixes uncovered by the new gate. [#931](https://github.com/GatherPress/gatherpress/pull/931) [#938](https://github.com/GatherPress/gatherpress/pull/938)
- 100% unit-test coverage for the `Topic` class. [#932](https://github.com/GatherPress/gatherpress/pull/932)
- New WordPress.org README validation workflow. [#811](https://github.com/GatherPress/gatherpress/pull/811)
- New typo-checking workflow. [#824](https://github.com/GatherPress/gatherpress/pull/824)
- New automated image-compression workflow for screenshots. [#837](https://github.com/GatherPress/gatherpress/pull/837) [#914](https://github.com/GatherPress/gatherpress/pull/914)
- Migrate the screenshot workflow to playground/cli with multi-locale support. [#838](https://github.com/GatherPress/gatherpress/pull/838) [#892](https://github.com/GatherPress/gatherpress/pull/892)
- Conditionally render the featured image in event-notification emails. [#918](https://github.com/GatherPress/gatherpress/pull/918)
- Set `html` language attributes correctly on outbound emails. [#919](https://github.com/GatherPress/gatherpress/pull/919)
- Respect the user's locale and custom date/time formats in sent emails. [#922](https://github.com/GatherPress/gatherpress/pull/922)
- Allow escaped characters in user-defined date/time format strings. [#920](https://github.com/GatherPress/gatherpress/pull/920) [#637](https://github.com/GatherPress/gatherpress/pull/637)

### Changed
- Rename "REST API" class to "Event REST API" for clarity. [#864](https://github.com/GatherPress/gatherpress/pull/864)
- Replace "Open Street Maps" with "OpenStreetMap" throughout (typo prevention). [#881](https://github.com/GatherPress/gatherpress/pull/881) [#890](https://github.com/GatherPress/gatherpress/pull/890)
- Use the latest stable plugin version when generating screenshots (not `dev`). [#847](https://github.com/GatherPress/gatherpress/pull/847)
- Updated PHPCS rules and applied fixes. [#897](https://github.com/GatherPress/gatherpress/pull/897)
- Hide alpha-plugin admin notice when installed via the branch-named zip. [#808](https://github.com/GatherPress/gatherpress/pull/808)
- Cleanup and remove outdated code. [#925](https://github.com/GatherPress/gatherpress/pull/925)

### Fixed
- Resolve race condition between Playground setup and Playwright start. [#905](https://github.com/GatherPress/gatherpress/pull/905)
- Fix Sidebar / Event / Venue panels opening behavior by default. [#935](https://github.com/GatherPress/gatherpress/pull/935)
- Fix focus on the message textarea after pressing the "Compose message" button. [#829](https://github.com/GatherPress/gatherpress/pull/829)
- Various GitHub Actions workflow fixes. [#813](https://github.com/GatherPress/gatherpress/pull/813) [#814](https://github.com/GatherPress/gatherpress/pull/814) [#817](https://github.com/GatherPress/gatherpress/pull/817) [#840](https://github.com/GatherPress/gatherpress/pull/840) [#843](https://github.com/GatherPress/gatherpress/pull/843)

## [0.30.0] - 2024-08-15
### Added
- OpenStreetMap support as an alternative to Google Maps. [#643](https://github.com/GatherPress/gatherpress/pull/643)
- Export & Import functionality. [#655](https://github.com/GatherPress/gatherpress/pull/655)
- WordPress Playground preview for the plugin (with pull-request preview support). [#664](https://github.com/GatherPress/gatherpress/pull/664) [#666](https://github.com/GatherPress/gatherpress/pull/666)
- "GatherPress Alpha" admin notice for users running pre-release builds. [#739](https://github.com/GatherPress/gatherpress/pull/739)
- New filter to filter events in the admin list table by venue. [#695](https://github.com/GatherPress/gatherpress/pull/695)
- URL encoding on "Add to calendar" links so titles with special characters survive. [#725](https://github.com/GatherPress/gatherpress/pull/725)
- Site-administrator notifications appear in multisite admin too. [#785](https://github.com/GatherPress/gatherpress/pull/785)
- Membership check includes a timezone check. [#672](https://github.com/GatherPress/gatherpress/pull/672)
- Test scripts for event scenarios. [#713](https://github.com/GatherPress/gatherpress/pull/713) [#721](https://github.com/GatherPress/gatherpress/pull/721)
- Multilingual screenshot generation via Playwright. [#783](https://github.com/GatherPress/gatherpress/pull/783)

### Changed
- Use the WordPress `comments` table for RSVPs instead of the custom RSVP table (foundation for later RSVP work). [#692](https://github.com/GatherPress/gatherpress/pull/692)
- Reflect changes to the venue term when a venue post gets deleted. [#731](https://github.com/GatherPress/gatherpress/pull/731)
- Update autoloader. [#733](https://github.com/GatherPress/gatherpress/pull/733)
- User documentation expanded. [#780](https://github.com/GatherPress/gatherpress/pull/780) [#781](https://github.com/GatherPress/gatherpress/pull/781) [#782](https://github.com/GatherPress/gatherpress/pull/782)
- Cleanup of language files / methods (handled via WordPress core mechanisms). [#718](https://github.com/GatherPress/gatherpress/pull/718)
- Don't load admin CSS/JS on every wp-admin request. [#654](https://github.com/GatherPress/gatherpress/pull/654)
- Limit when `admin_notices` render (skip REST requests). [#745](https://github.com/GatherPress/gatherpress/pull/745)
- Show admin notices in relevant spots and in multisite admin. [#785](https://github.com/GatherPress/gatherpress/pull/785)

### Fixed
- Fix multisite activation. [#685](https://github.com/GatherPress/gatherpress/pull/685)
- Fix max attendance edge cases. [#701](https://github.com/GatherPress/gatherpress/pull/701)
- Fix public requests of the shadow venue taxonomy. [#677](https://github.com/GatherPress/gatherpress/pull/677)
- Switch from `rewrite => false` to `publicly_queryable => false` on the venue taxonomy. [#678](https://github.com/GatherPress/gatherpress/pull/678)
- Fix venues label. [#788](https://github.com/GatherPress/gatherpress/pull/788)
- Fix venue context resolution. [#791](https://github.com/GatherPress/gatherpress/pull/791)
- Plugin preview is configured to use modern Admin UI. [#823](https://github.com/GatherPress/gatherpress/pull/823)

## [0.29.3] - 2024-06-27
### Fixed
- Fix render-file paths for wp.org review. [#706](https://github.com/GatherPress/gatherpress/pull/706)
- Update CLI to align with wp.org plugin guidelines. [#707](https://github.com/GatherPress/gatherpress/pull/707)
- Fix last render issue. [#710](https://github.com/GatherPress/gatherpress/pull/710)

## [0.29.2] - 2024-06-21
### Fixed
- Fix the max-attendance setting (it was not honored correctly). [#698](https://github.com/GatherPress/gatherpress/pull/698)

## [0.29.1] - 2024-06-11
### Fixed
- Fix table creation issue on multisite installs. [#679](https://github.com/GatherPress/gatherpress/pull/679)

## [0.29.0] - 2024-06-04
### Added
- RSVP guest feature returns (with configurable guest count). [#570](https://github.com/GatherPress/gatherpress/pull/570)
- Maximum attending limit at the event level. [#581](https://github.com/GatherPress/gatherpress/pull/581)
- User-format and timezone defaults pulled from WordPress core options. [#556](https://github.com/GatherPress/gatherpress/pull/556) [#617](https://github.com/GatherPress/gatherpress/pull/617)
- Decline-attendance flow that allows users to decline immediately. [#567](https://github.com/GatherPress/gatherpress/pull/567)
- Plugin banner images. [#580](https://github.com/GatherPress/gatherpress/pull/580)
- Allow the date- and time-format strings to contain escaped characters. [#637](https://github.com/GatherPress/gatherpress/pull/637)
- WP-CLI i18n tooling for translators. [#585](https://github.com/GatherPress/gatherpress/pull/585)
- WordPress.org plugin-guidelines check action. [#616](https://github.com/GatherPress/gatherpress/pull/616)
- Sanitize nonce checks. [#644](https://github.com/GatherPress/gatherpress/pull/644)
- Respect user locale across the UI. [#747](https://github.com/GatherPress/gatherpress/pull/747)
- Spanish translation update for v0.28 follow-up. [#594](https://github.com/GatherPress/gatherpress/pull/594)

### Changed
- Decouple and add user filters across the plugin so themes can override behavior. [#579](https://github.com/GatherPress/gatherpress/pull/579)
- Improve translations across multiple languages. [#588](https://github.com/GatherPress/gatherpress/pull/588)
- Updated `gatherpress_` prefix consistency. [#645](https://github.com/GatherPress/gatherpress/pull/645)
- Update "past" wording to "passed" where appropriate. [#642](https://github.com/GatherPress/gatherpress/pull/642)
- Bump blocks to bust admin cache on gatherpress.org. [#648](https://github.com/GatherPress/gatherpress/pull/648)
- Updated documentation re: publicly documenting filters. [#647](https://github.com/GatherPress/gatherpress/pull/647)

### Fixed
- Make online-link available after a user RSVPs attending. [#597](https://github.com/GatherPress/gatherpress/pull/597)
- Fix bug with guest settings. [#575](https://github.com/GatherPress/gatherpress/pull/575)
- Fix issue with default user-datetime fallback. [#576](https://github.com/GatherPress/gatherpress/pull/576)
- Fix RSVP Response block in FSE. [#578](https://github.com/GatherPress/gatherpress/pull/578)
- Fix SQL calls to use the `%i` placeholder. [#622](https://github.com/GatherPress/gatherpress/pull/622)
- Fix markup issue with a self-closing `<div>` tag. [#619](https://github.com/GatherPress/gatherpress/pull/619)
- Change default venue address; do not display the default address on the frontend. [#591](https://github.com/GatherPress/gatherpress/pull/591)
- Fix event-in-the-past link issue. [#661](https://github.com/GatherPress/gatherpress/pull/661)
- Fix language inconsistencies. [#590](https://github.com/GatherPress/gatherpress/pull/590)

### Security
- Disallow direct file access across all plugin PHP files. [#624](https://github.com/GatherPress/gatherpress/pull/624)

## [0.28.0] - 2024-02-19
### Added
- Anonymous RSVP option so attendees can opt out of being listed publicly. [#513](https://github.com/GatherPress/gatherpress/pull/513)
- Datetime caching for performance. [#518](https://github.com/GatherPress/gatherpress/pull/518)
- Datetime formatting on the Events List block. [#517](https://github.com/GatherPress/gatherpress/pull/517)
- RSVP form token field. [#522](https://github.com/GatherPress/gatherpress/pull/522)
- User-profile checkbox to opt in or out of event email notifications. [#531](https://github.com/GatherPress/gatherpress/pull/531)
- FSE compatibility for all blocks. [#529](https://github.com/GatherPress/gatherpress/pull/529)
- Repository docs: Code of Conduct, license declarations, repo templates, dependency review, WordPress version checker. [#500](https://github.com/GatherPress/gatherpress/pull/500) [#501](https://github.com/GatherPress/gatherpress/pull/501) [#502](https://github.com/GatherPress/gatherpress/pull/502) [#503](https://github.com/GatherPress/gatherpress/pull/503) [#504](https://github.com/GatherPress/gatherpress/pull/504) [#505](https://github.com/GatherPress/gatherpress/pull/505)
- WordPress.org deploy workflow. [#512](https://github.com/GatherPress/gatherpress/pull/512)
- E2E test login-flow assertion. [#509](https://github.com/GatherPress/gatherpress/pull/509)
- German (`de_*`) translations. [#543](https://github.com/GatherPress/gatherpress/pull/543)

### Changed
- Refactor localized data delivery. [#530](https://github.com/GatherPress/gatherpress/pull/530)
- Set anonymous RSVP to `false` by default. [#532](https://github.com/GatherPress/gatherpress/pull/532)
- Rename "attend" to "no_status" to better reflect default state. [#525](https://github.com/GatherPress/gatherpress/pull/525)
- Surface `settings_errors()` on the GatherPress settings template. [#520](https://github.com/GatherPress/gatherpress/pull/520)
- Spanish (v0.28) translation refresh. [#552](https://github.com/GatherPress/gatherpress/pull/552)
- French translation context for "not attending". [#541](https://github.com/GatherPress/gatherpress/pull/541) [#546](https://github.com/GatherPress/gatherpress/pull/546)
- Add Carsten Bach to project credits. [#553](https://github.com/GatherPress/gatherpress/pull/553)
- Remove leading underscores from event and venue meta keys (visibility cleanup). [#554](https://github.com/GatherPress/gatherpress/pull/554)

### Fixed
- Fix RSVP modal when the user is not logged in. [#533](https://github.com/GatherPress/gatherpress/pull/533)
- Make sure `textdomain` is loaded before registering post types. [#584](https://github.com/GatherPress/gatherpress/pull/584)

### Removed
- Revert PR #507's `get_formatted_datetime` optimization due to caching interaction. [#516](https://github.com/GatherPress/gatherpress/pull/516)

## [0.27.0] - 2024-01-22

Initial public release. Represents 18+ months of pre-1.0 development and ships the core feature set:

### Added
- Custom post types `gatherpress_event` and `gatherpress_venue` with REST API support.
- Event datetime handling with timezone support and a dedicated `gatherpress_events` database table.
- RSVP system with attending / not-attending / waiting-list states, max-attendance limits, and an attendees list.
- Venue management with name, address, phone, website, and embedded map.
- Online-event link handling (gated on RSVP state).
- "Add to calendar" links covering Google, iCal, Outlook, and Yahoo.
- Email functionality for site organizers to message attendees.
- Block library: Event Date, Venue, Online Event, Add to Calendar, Event List, Attendance Selector, Attendees, Modal, Dropdown.
- Event archive pages for upcoming and past events with configurable archive page assignments.
- Topic taxonomy for events.
- Settings UI under the Events admin menu, including roles and credits.
- WP-CLI integration.
- PHP 8.0 / 8.1 / 8.2 / 8.3 compatibility matrix.
- Initial unit test suite with code coverage via SonarCloud.
- Multilingual screenshots and i18n scaffolding.

[0.37.4]: https://github.com/GatherPress/gatherpress/compare/0.37.3...0.37.4
[0.37.3]: https://github.com/GatherPress/gatherpress/compare/0.37.2...0.37.3
[0.37.2]: https://github.com/GatherPress/gatherpress/compare/0.37.1...0.37.2
[0.37.1]: https://github.com/GatherPress/gatherpress/compare/0.37.0...0.37.1
[0.37.0]: https://github.com/GatherPress/gatherpress/compare/0.36.2...0.37.0
[0.36.2]: https://github.com/GatherPress/gatherpress/compare/0.36.1...0.36.2
[0.36.1]: https://github.com/GatherPress/gatherpress/compare/0.36.0...0.36.1
[0.36.0]: https://github.com/GatherPress/gatherpress/compare/0.35.4...0.36.0
[0.35.4]: https://github.com/GatherPress/gatherpress/compare/0.35.3...0.35.4
[0.35.3]: https://github.com/GatherPress/gatherpress/compare/0.35.2...0.35.3
[0.35.2]: https://github.com/GatherPress/gatherpress/compare/0.35.1...0.35.2
[0.35.1]: https://github.com/GatherPress/gatherpress/compare/0.35.0...0.35.1
[0.35.0]: https://github.com/GatherPress/gatherpress/compare/0.34.1...0.35.0
[0.34.1]: https://github.com/GatherPress/gatherpress/compare/0.34.0...0.34.1
[0.34.0]: https://github.com/GatherPress/gatherpress/compare/0.33.3...0.34.0
[0.33.3]: https://github.com/GatherPress/gatherpress/compare/0.33.2...0.33.3
[0.33.2]: https://github.com/GatherPress/gatherpress/compare/0.33.1...0.33.2
[0.33.1]: https://github.com/GatherPress/gatherpress/compare/0.33.0...0.33.1
[0.33.0]: https://github.com/GatherPress/gatherpress/compare/0.32.3...0.33.0
[0.32.3]: https://github.com/GatherPress/gatherpress/compare/0.32.2...0.32.3
[0.32.2]: https://github.com/GatherPress/gatherpress/compare/0.32.1...0.32.2
[0.32.1]: https://github.com/GatherPress/gatherpress/compare/0.32.0...0.32.1
[0.32.0]: https://github.com/GatherPress/gatherpress/compare/0.31.0...0.32.0
[0.31.0]: https://github.com/GatherPress/gatherpress/compare/0.30.0...0.31.0
[0.30.0]: https://github.com/GatherPress/gatherpress/compare/0.29.3...0.30.0
[0.29.3]: https://github.com/GatherPress/gatherpress/compare/0.29.2...0.29.3
[0.29.2]: https://github.com/GatherPress/gatherpress/compare/0.29.1...0.29.2
[0.29.1]: https://github.com/GatherPress/gatherpress/compare/0.29.0...0.29.1
[0.29.0]: https://github.com/GatherPress/gatherpress/compare/0.28.0...0.29.0
[0.28.0]: https://github.com/GatherPress/gatherpress/compare/0.27.0...0.28.0
[0.27.0]: https://github.com/GatherPress/gatherpress/releases/tag/0.27.0
