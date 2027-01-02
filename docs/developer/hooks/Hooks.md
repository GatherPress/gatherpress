
## class-admin-list.php

- [`gatherpress_event_datetime_label`](gatherpress_event_datetime_label.md) Filters the label used for the event-date admin list column.

## class-aliases.php

- [`gatherpress_event_occurrences_carry_result`](gatherpress_event_occurrences_carry_result.md) Filters whether what's bound to a repeating event's occurrences followed them over a schedule change.

## class-assets.php

- [`gatherpress_asset_critical`](gatherpress_asset_critical.md) Filters whether an asset file is considered critical.
- [`gatherpress_asset_utility_style_block_prefixes`](gatherpress_asset_utility_style_block_prefixes.md) Filters additional block-name prefixes whose blocks should

## class-autoloader.php

- [`gatherpress_autoloader`](gatherpress_autoloader.md) Filters the registered autoloaders for GatherPress.

## class-base.php

- [`gatherpress_rsvp_flag_added`](gatherpress_rsvp_flag_added.md) Fires after a flag is added to an RSVP that did not carry it.
- [`gatherpress_rsvp_flag_removed`](gatherpress_rsvp_flag_removed.md) Fires after a flag is removed from an RSVP that carried it.

## class-cache.php

- [`gatherpress_calendar_external_max_age`](gatherpress_calendar_external_max_age.md) Filters how long calendar responses may be reused by clients and caches.

## class-calendar-entries.php

- [`gatherpress_calendar_entry_render`](gatherpress_calendar_entry_render.md) Fires before the calendar renders the entry template of one event.

## class-change.php

- [`gatherpress_event_logistics_change_fields`](gatherpress_event_logistics_change_fields.md) Filters which changes to an event count.
- [`gatherpress_event_logistics_change_recipients`](gatherpress_event_logistics_change_recipients.md) Filters who gets the message about a change to an event.
- [`gatherpress_event_logistics_change_send`](gatherpress_event_logistics_change_send.md) Filters whether the message about a change goes out without the organizer.
- [`gatherpress_event_logistics_change_show_notice`](gatherpress_event_logistics_change_show_notice.md) Filters whether the editor offers to tell attendees about a change.
- [`gatherpress_event_logistics_changed`](gatherpress_event_logistics_changed.md) Fires after a save changes the date, venue, or status of a published or private event.

## class-check-in-registry.php

- [`gatherpress_register_rsvp_check_in_states`](gatherpress_register_rsvp_check_in_states.md) Fires so plugins can register check-in states.

## class-cleanup.php

- [`gatherpress_venue_map_cleanup_in_use_files`](gatherpress_venue_map_cleanup_in_use_files.md) Filters the list of in-use static-map image filenames before garbage collection.
- [`gatherpress_venue_map_cleanup_scan_batch_size`](gatherpress_venue_map_cleanup_scan_batch_size.md) Filters how many venues have their map data read per batch when finding the static maps in use.

## class-email.php

- [`gatherpress_email_strings`](gatherpress_email_strings.md) Filters the wording in event emails, for sites that use another word for "RSVP", such as "Attend".
- [`gatherpress_email_subject`](gatherpress_email_subject.md) Filters the subject of an event email.
- [`gatherpress_site_message_active_days`](gatherpress_site_message_active_days.md) Filters the choices for how far back an active user's last RSVP can be.
- [`gatherpress_site_message_subject`](gatherpress_site_message_subject.md) Filters the subject line of a site-wide message.

## class-event-query.php

- [`gatherpress_query_loop_vars`](gatherpress_query_loop_vars.md) This filter is documented in includes/core/classes/blocks/class-event-query.php

## class-event.php

- [`gatherpress_datetime_format`](gatherpress_datetime_format.md) This filter is documented in includes/core/classes/event/class-event.php
- [`gatherpress_event_datetimes_saved`](gatherpress_event_datetimes_saved.md) Fires after an event's datetimes are saved.
- [`gatherpress_force_online_event_link`](gatherpress_force_online_event_link.md) Filters whether to force the display of the online event link.
- [`gatherpress_timezone`](gatherpress_timezone.md) This filter is documented in includes/core/classes/event/class-event.php

## class-external.php

- [`gatherpress_calendar_external_url`](gatherpress_calendar_external_url.md) Filters the calendar URL for a single event.
- [`gatherpress_calendar_external_vevent_properties`](gatherpress_calendar_external_vevent_properties.md) Filters the property lines of an event's entry in iCal downloads and feeds.

## class-feed.php

- [`gatherpress_event_feed_content`](gatherpress_event_feed_content.md) Filters the event content in feeds.
- [`gatherpress_event_feed_excerpt`](gatherpress_event_feed_excerpt.md) Filters the event excerpt in feeds.

## class-form.php

- [`check_comment_flood`](check_comment_flood.md)
- [`comment_flood_filter`](comment_flood_filter.md)
- [`set_comment_cookies`](set_comment_cookies.md)
- [`wp_is_comment_flood`](wp_is_comment_flood.md)

## class-geocoding.php

- [`gatherpress_async_geocode_delay`](gatherpress_async_geocode_delay.md) Filters the delay between an address-change save and the cron firing.
- [`gatherpress_async_geocode_failed`](gatherpress_async_geocode_failed.md) Fires when the async geocode handler exits because Photon
- [`gatherpress_async_geocode_pre_enqueue_job`](gatherpress_async_geocode_pre_enqueue_job.md) Filter the geocode enqueue call to take over scheduling.
- [`gatherpress_formatted_address`](gatherpress_formatted_address.md) Filters the one-line address label minted from a geocoder result.
- [`gatherpress_geocode_languages`](gatherpress_geocode_languages.md) Filters the languages the geocoder is willing to be asked for.
- [`gatherpress_geocode_on_save_enabled`](gatherpress_geocode_on_save_enabled.md) Filters whether the async geocode should run on venue save.
- [`gatherpress_geocode_rate_limit_enabled`](gatherpress_geocode_rate_limit_enabled.md) Filter whether the geocode REST rate limit is enforced.
- [`gatherpress_geocode_rate_limit_per_minute`](gatherpress_geocode_rate_limit_per_minute.md) Filter the per-user requests-per-minute ceiling for the
- [`gatherpress_log_geocoding_errors`](gatherpress_log_geocoding_errors.md) Filters whether to write a PHP error-log line when Photon returns a body
- [`gatherpress_photon_api_url`](gatherpress_photon_api_url.md) Filters the Photon API base URL used for geocoding and address search.

## class-html-renderer.php

- [`gatherpress_datetime_separator`](gatherpress_datetime_separator.md) Filter the separator between start and end dates/times.

## class-import.php

- [`gatherpress_import`](gatherpress_import.md) Fires for every GatherPress data to be imported.

## class-index.php

- [`gatherpress_event_occurrence_index_horizon`](gatherpress_event_occurrence_index_horizon.md) Filters how many months ahead repeating events are indexed for queries.

## class-mailer.php

- [`gatherpress_email_batch_sent`](gatherpress_email_batch_sent.md) Lets a site track how many people a GatherPress email reached, one batch at a time.
- [`gatherpress_email_batch_size`](gatherpress_email_batch_size.md) Filters how many recipients one GatherPress mail job sends to.
- [`gatherpress_email_completed`](gatherpress_email_completed.md) Fires after the last batch of a GatherPress email is sent.
- [`gatherpress_email_delivery_failed`](gatherpress_email_delivery_failed.md) Lets a site record a notification that failed to reach one recipient, for example in a log.
- [`gatherpress_email_pre_enqueue_job`](gatherpress_email_pre_enqueue_job.md) Filters the mail enqueue call to take over scheduling.
- [`gatherpress_email_queued`](gatherpress_email_queued.md) Fires after a GatherPress email is queued.
- [`gatherpress_email_recipient_consent`](gatherpress_email_recipient_consent.md) Filters whether a recipient consents to a GatherPress email.
- [`gatherpress_email_recipients`](gatherpress_email_recipients.md) Filters one batch of recipients of a GatherPress email.

## class-manager.php

- [`gatherpress_register_static_map_providers`](gatherpress_register_static_map_providers.md) Fires when static map providers are being registered.

## class-map.php

- [`gatherpress_map_height`](gatherpress_map_height.md) Filter the height used when rendering the static venue map.
- [`gatherpress_map_zoom`](gatherpress_map_zoom.md) Filter the zoom level used when rendering the static venue map.
- [`gatherpress_static_map_descriptors`](gatherpress_static_map_descriptors.md) Filters the parsed descriptor map for a venue.
- [`gatherpress_static_map_generate_2x`](gatherpress_static_map_generate_2x.md) Filter whether to generate the retina (2×) static-map variant.
- [`gatherpress_static_map_generate_async`](gatherpress_static_map_generate_async.md) Filters whether venue-save-triggered static-map generation runs
- [`gatherpress_static_map_generate_pre_enqueue_job`](gatherpress_static_map_generate_pre_enqueue_job.md) Filter the async static-map generation enqueue call to take over

## class-migrate.php

- [`gatherpress_pseudo_post_metas`](gatherpress_pseudo_post_metas.md) Filters the list of data-names and their respective export- and import-callbacks.

## class-occurrences.php

- [`gatherpress_event_occurrence_by_recurrence_id`](gatherpress_event_occurrence_by_recurrence_id.md) Lets repeat rules supply the occurrence for a recurrence ID.
- [`gatherpress_event_occurrence_primary`](gatherpress_event_occurrence_primary.md) Lets repeat rules pick a series' primary occurrence.
- [`gatherpress_event_occurrences`](gatherpress_event_occurrences.md) Lets repeat rules supply an event's occurrences within a range.

## class-osm.php

- [`gatherpress_static_map_composite_time_budget`](gatherpress_static_map_composite_time_budget.md) Filter the wall-clock budget (in seconds) for a single OSM
- [`gatherpress_static_map_marker_colors`](gatherpress_static_map_marker_colors.md) Filter the colors of the marker drawn on static OpenStreetMap images.
- [`gatherpress_static_map_tile_url`](gatherpress_static_map_tile_url.md) Filter the tile URL template used by the OSM static map provider.

## class-prewarm.php

- [`gatherpress_static_map_prewarm_batch_size`](gatherpress_static_map_prewarm_batch_size.md) Filter the venue-map prewarm scan batch size.
- [`gatherpress_static_map_prewarm_content_batch_size`](gatherpress_static_map_prewarm_content_batch_size.md) Filter the venue-map prewarm content-scan batch size.
- [`gatherpress_static_map_prewarm_pre_enqueue_job`](gatherpress_static_map_prewarm_pre_enqueue_job.md) Filter the prewarm enqueue call to take over scheduling.

## class-projected-entry.php

- [`gatherpress_calendar_projection_action_blocks`](gatherpress_calendar_projection_action_blocks.md) Filters the blocks a calendar leaves out of a repeating event's date past the occurrence index's horizon.

## class-projection.php

- [`gatherpress_calendar_projection_months`](gatherpress_calendar_projection_months.md) Filters how many months ahead a calendar shows a repeating event's occurrences.

## class-provider-registry.php

- [`gatherpress_register_rsvp_types`](gatherpress_register_rsvp_types.md) Fires so plugins can register custom RSVP providers.

## class-query-builder.php

- [`gatherpress_calendar_posts_per_page`](gatherpress_calendar_posts_per_page.md) Filters how many entries one calendar view can show, to fit a site with more in one view.

## class-query.php

- [`gatherpress_event_query_vars`](gatherpress_event_query_vars.md) Filters the query vars of a query that lists upcoming or past events.
- [`gatherpress_geocode_query`](gatherpress_geocode_query.md) Filters the address sent to the geocoder.
- [`gatherpress_rsvp_comment_query_exclusion`](gatherpress_rsvp_comment_query_exclusion.md) Filters whether RSVP comments should be excluded from a comment query.

## class-reminder.php

- [`gatherpress_event_reminder_timings`](gatherpress_event_reminder_timings.md) Filters the timings an event reminder can go out at.

## class-rest-fields.php

- [`the_content`](the_content.md)

## class-roles.php

- [`gatherpress_roles`](gatherpress_roles.md) Filter the list of roles for GatherPress.

## class-rsvp-form.php

- [`gatherpress_rsvp_form_accepts_submission`](gatherpress_rsvp_form_accepts_submission.md) Filters whether an Open RSVP submission may go on.
- [`gatherpress_rsvp_form_schemas`](gatherpress_rsvp_form_schemas.md) Filters the RSVP form schemas about to be stored for a post.

## class-rsvp.php

- [`gatherpress_rsvp_waiting_list_promoted`](gatherpress_rsvp_waiting_list_promoted.md) Fires after an RSVP moves off the waiting list to attending.

## class-rule.php

- [`gatherpress_event_rule_max_times`](gatherpress_event_rule_max_times.md) Filters the most times of day a repeat rule accepts.

## class-rules.php

- [`gatherpress_event_rule_meta_write_allowed`](gatherpress_event_rule_meta_write_allowed.md) Filters whether rule meta may be written directly, outside the `Rules` write methods.
- [`gatherpress_event_rules_max_count`](gatherpress_event_rules_max_count.md) Filters the most repeat rules one event can have.
- [`gatherpress_event_rules_refusal`](gatherpress_event_rules_refusal.md) Filters why an event's repeat rules can't be saved, so what's bound to its occurrences can refuse to lose
- [`gatherpress_event_rules_write_result`](gatherpress_event_rules_write_result.md) Filters whether what's bound to an event's occurrences followed a write of its repeat rules.

## class-saved-image.php

- [`gatherpress_static_map_delete_unused_delay`](gatherpress_static_map_delete_unused_delay.md) Filters how long a replaced static map PNG stays on disk.

## class-schedule-change.php

- [`gatherpress_rsvp_schedule_changed`](gatherpress_rsvp_schedule_changed.md) Fires after a schedule change moved or canceled an RSVP, because it removed the RSVP's occurrence.

## class-scheduler.php

- [`gatherpress_event_end_cache_keys`](gatherpress_event_end_cache_keys.md) Filters cache keys to invalidate when an event ends.
- [`gatherpress_event_ended`](gatherpress_event_ended.md) Fires when an event reaches its end time.
- [`gatherpress_event_starting`](gatherpress_event_starting.md) Fires when an event starts, for code that acts on it then.
- [`gatherpress_event_upcoming_tracking_enabled`](gatherpress_event_upcoming_tracking_enabled.md) Filters whether the upcoming event IDs of every post type with event dates are tracked.

## class-settings.php

- [`gatherpress_interactive_map_tile_attribution`](gatherpress_interactive_map_tile_attribution.md) Filters the attribution HTML rendered with the venue map.
- [`gatherpress_interactive_map_tile_url`](gatherpress_interactive_map_tile_url.md) Filters the Leaflet tile layer URL used by the venue map.
- [`gatherpress_network_is_option_inherited`](gatherpress_network_is_option_inherited.md) Filters whether a specific GatherPress option is inherited from the network.
- [`gatherpress_sub_pages`](gatherpress_sub_pages.md) Filters the list of GatherPress sub pages.

## class-setup.php

- [`gatherpress_event_archive_mode`](gatherpress_event_archive_mode.md) Filters the resolved event archive mode.
- [`gatherpress_event_starter_patterns`](gatherpress_event_starter_patterns.md) Filters the array of event starter pattern definitions.
- [`gatherpress_is_alpha_active`](gatherpress_is_alpha_active.md) Filters whether GatherPress Alpha is considered active.
- [`gatherpress_network_activation_site_limit`](gatherpress_network_activation_site_limit.md) Filters the most sites a network activation sets up from the browser.
- [`gatherpress_venue_post_type`](gatherpress_venue_post_type.md) Filters the post type used as the venue.
- [`gatherpress_venue_starter_patterns`](gatherpress_venue_starter_patterns.md) Filters the array of venue starter pattern definitions.
- [`post_type_labels_%s`](post_type_labels_%s.md)

## class-shadow-source.php

- [`gatherpress_shadow_taxonomy_args`](gatherpress_shadow_taxonomy_args.md) Filters the taxonomy registration args for a shadow-source post type.
- [`gatherpress_shadow_taxonomy_object_types`](gatherpress_shadow_taxonomy_object_types.md) Filters which event post types the shadow taxonomy should be
- [`the_title`](the_title.md)

## class-status.php

- [`gatherpress_event_statuses`](gatherpress_event_statuses.md) Filters the operational statuses an event can be in.

## class-storage.php

- [`gatherpress_save_rsvp`](gatherpress_save_rsvp.md)

## class-time-grid.php

- [`gatherpress_calendar_time_slot_duration`](gatherpress_calendar_time_slot_duration.md) Filters the hours in each labeled row of the time grid, to make a long day take less height.

## class-topic.php

- [`taxonomy_labels_%s`](taxonomy_labels_%s.md)

## class-user.php

- [`gatherpress_event_reminders_default_opt_in`](gatherpress_event_reminders_default_opt_in.md) Filters the default state of the event reminders opt-in.
- [`gatherpress_event_updates_default_opt_in`](gatherpress_event_updates_default_opt_in.md) Filters the default state of the event updates opt-in.

## class-utility.php

- [`gatherpress_date_formats`](gatherpress_date_formats.md) Filters the date formats offered as examples in GatherPress.
- [`gatherpress_pre_get_http_input`](gatherpress_pre_get_http_input.md) Short-circuit filter for HTTP input retrieval during testing.
- [`gatherpress_pre_get_wp_referer`](gatherpress_pre_get_wp_referer.md) Short-circuit filter for wp_get_referer() during testing.
- [`gatherpress_template_path`](gatherpress_template_path.md) Filters the resolved template path returned by `Utility::locate_template()`.
- [`gatherpress_time_formats`](gatherpress_time_formats.md) Filters the time formats offered as examples in GatherPress.

## class-week.php

- [`gatherpress_calendar_weekend_days`](gatherpress_calendar_weekend_days.md) Filters which days of the week are weekend days, for a site in a region with a different weekend.

## class-window-offset.php

- [`gatherpress_rsvp_window_units`](gatherpress_rsvp_window_units.md) Filters the units of the RSVP window, for sites that plan in others, such as fortnights.

## class-window.php

- [`gatherpress_date_format`](gatherpress_date_format.md) This filter is documented in includes/core/classes/event/class-event.php
- [`gatherpress_time_format`](gatherpress_time_format.md) This filter is documented in includes/core/classes/event/class-event.php

## gatherpress.php

- [`gatherpress_loaded`](gatherpress_loaded.md) Fires once GatherPress has finished bootstrapping its core classes.

## index.php

- [`gatherpress_settings_section`](gatherpress_settings_section.md) Fires so tabs that render via the GatherPress settings section action
