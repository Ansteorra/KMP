# Public kingdom calendar

The calendar is a tenant-host public surface backed by the tenant's gatherings. It is
unauthenticated, but it is not global: `TenantResolutionMiddleware` must resolve the request
host before `GatheringsController` can query data.

## Signed-in gathering reader

The signed-in `/gatherings/view/<public_id>` page uses `Gatherings/reader.php`, a native
application layout with an Overview first: when/where, the member's RSVP, description,
schedule, activity badges and shared contacts. It does not embed the
public landing-page element, styles or fonts. Directions, registration, calendar and
sharing links are next to the event summary. Overview anchors provide quick section access.

`view.php` supplies authorized organization tools to that layout; `view_public.php`
supplies the limited member view. Metadata lives under Record details. Plugin tabs and
details still come from the view-cell registry, using the integer record ID. Keep
existing tab IDs and modal/controller targets stable for deep links and delegated activity
permissions. The overview includes only staff flagged for public sharing; private
staffing remains in the authorized Staff tab. RSVP eligibility matches the attendance
endpoints, including existing RSVPs on cancelled events and events ending today.
The unauthenticated landing page remains a separate presentation.

For local browser acceptance without a database reset, run
`node tests/ui/support/gathering-reader-browser-check.cjs` from `app/`. Set
`KMP_READER_EVIDENCE_DIR` to keep desktop/mobile screenshots outside Git. The check
creates and cleans up synthetic members and a gathering, and exercises reader privacy,
RSVP save/reopen, organization tools, keyboard tabs, cancellation and responsive layout.

## Society dates and public RSVP

`App\KMP\AnnoSocietatis` converts already localized dates to Society years and displays
Roman numerals. A.S. I starts May 1, 1966; January–April use the preceding Society year.
Dates before that epoch have no AS label. The source of this convention is the
[SCA calendar reference](https://www.sca.org/sca-calendar-reckoning-dates-in-the-society/).
Public calendar month headings include a compact year label, such as **November 2026 (AS-LXI)**;
individual calendar rows and expanded details do not repeat it. Public landing pages and
signed-in gathering views append the label to the first Gregorian year in the event's
date range. Gregorian dates, times, day-range selection, and AS labels all use the same resolved event/member timezone.
The end date repeats an AS label only when the Society year changes,
including events spanning April 30–May 1. They do not render a second copy of the date range.

Password and passkey login both preserve the accepted same-origin return fragment. Restored
calendar focus is visible horizontally and below sticky filters, even in tall mobile rows.
Date-filter help collapses with its controls.

Calendar RSVP actions appear in each expanded event beside **Add to calendar**, using
the same button styling. Signed-in visitors can RSVP through the existing attendance modal,
with one modal per event even when it repeats across weekends. Existing RSVPs open in edit
mode. Anonymous visitors see **Log in to RSVP**, returning to the same expanded
calendar row after login with their filters preserved and the signed-in RSVP action available.
Ended events do not invite new RSVPs; cancelled events only allow existing attendees to
edit. Public landing pages place **Ready to Join Us?** immediately below the event summary,
with a stable `#rsvp` anchor. Existing attendance endpoints, privacy choices, authorization,
and CSRF protection remain responsible for saves.

## Publication and public links

`GatheringsController::publish()` is the only normal write path for the guarded publication
fields:

- `published` controls the `/events` listing and `/gatherings/feed` subscription.
- `published_by` and `published_on` record the publisher and time.
- `public_page_enabled` independently controls the event landing page at
  `/gatherings/public-landing/<public_id>`.

Publishing requires `GatheringPolicy::canPublish` and the “Can Publish Gatherings to Kingdom
Calendar” permission; ordinary branch event management does not imply that ability. The
endpoint is `POST /gatherings/publish/<id>?publish=true|false`.

Gathering editors accept only HTTPS links for `website_url` and `preregister_url`.
The calendar and iCalendar entries use `website_url` when it is a valid HTTPS link. An older
HTTP link is ignored there, so the calendar falls back to the public event page if it is enabled.
With a blank website field, the calendar links to the enabled public event page.
A published event without either option has a plain-text title. This rule also applies
to existing gatherings that have both destinations configured.
The calendar shows `preregister_url` while `Gathering::is_preregistration_open` is true.

On public gathering landing pages, the hosting group's name in the event summary and
footer links to the group's own website (its first valid plain web link), independently
of the event website. Without a valid group website, the name remains plain text.

Organizers create gatherings two ways:

- **Quick create** (`/gatherings/add`) is one form: name, hosting group, gathering type, start,
  optional end, event timezone, and location. The calendar link uses the hosting group's own
  website (its first valid plain web link) when it has one, otherwise the generated KMP page.
  Calendar day links open Quick create with the start pre-filled.
- **Guided setup** (`/gatherings/wizard`) walks through basics, time and place, the public event
  page, staff, activities, schedule, and review. Nothing is saved until **Create Gathering** on
  the review step, and the gathering and every staff, activity, and schedule change are written
  in one transaction. The public-page step defaults to the group's website (pre-filled from the
  group's links); organizers can choose the generated page or a listing without a website link.

The hosting group is pre-filled only when the organizer can create gatherings for exactly one
group. Otherwise it starts blank so the organizer chooses it. Google Maps suggestions
(`GoogleMaps.ApiKey`) cover both venues and street addresses. Picking a venue saves its name in
front of the address (for example "Southeast Expo Center, 4500 West, 4500 US-270, McAlester, OK")
along with the venue's exact coordinates, which the directions and map links use. You can enter a
venue name or address manually whenever suggestions are unavailable; the links then use the address
text.

**Config → Gathering Map Repair** (`/gatherings/repair-coordinates`, policy
`GatheringsTablePolicy::canRepairCoordinates`) fixes coordinates that an older logical restore
rounded to whole degrees. The admin's browser geocodes each affected address with the Maps key,
and `GatheringCoordinateRepairService` saves only results within 0.5° of the stored values, so a
lookup that finds a different place is left for an editor to pick by hand.

Editors can rerun **Guided setup** from a gathering's page to fill in or change everything in
one flow. A rerun can add, edit, and remove staff, activities, and schedule entries:

- Only rows the editor changed are saved and reauthorized; rows marked removed are the only ones deleted.
- Activities required by the gathering type stay attached. Activities that submitted waivers
  depend on stay locked, as in the activities tab.
- Schedule entries with award court placements can change time and description, but not their
  activity, and cannot be removed from the wizard. Removing them belongs to the schedule tab,
  which releases the placements.
- If the event timezone changes, schedule entries keep their local times in the new timezone.
  Entries the save did not touch must still fit the gathering's dates.
- If a record changed elsewhere after the wizard opened, the save stops and names it.
- Members who can create but not edit gatherings for a group skip the staff step and cannot add
  "Other" schedule entries.

Guided setup never trusts the posted form. Before writing any staff, activity, or schedule row,
the save rechecks every activity being added or removed against the member's current
permissions for the hosting group. It also rejects new or changed schedule entries whose
activity will not be attached to the gathering. Any problem stops the whole save, and the
problem is shown on its step.

The activities step lists only activities the member can add for the chosen hosting group,
plus ones already attached. The schedule step uses the gathering's dates and times:

- Dates are limited to the gathering's days, and times to its hours on those days.
- Durations that would run past the end are not offered.
- A new entry starts when the latest entry ends, or at the gathering start.
- Stored entries that no longer fit keep their values and are flagged so the organizer can fix them.

To change public details without the wizard, use **Public event details** in **Edit Gathering**.
Use **View Public Page**, below the gathering's date, location and RSVP summary, after saving to see what attendees can see.

## `/events`

`GatheringsController::publicCalendar()`:

- defaults to `published = true` gatherings overlapping the full current month through two years ahead;
- builds compact, horizontally scrollable rows using each event's timezone, grouped by month;
- shows empty weekends in the default view and repeats multi-week events on affected weekends, with a Continues label;
- keeps weekday-only events visible; a weekend belongs to the month containing its Saturday;
- supports `activities[]=<id>` filtering and derives group/activity options from all published history;
- supports `q` (event/group/address), `branch`, separate `month` (1–12) and `year`,
  `circles=1`, and `royals=1` filters;
- treats explicit date selection, submitted blank dates, `view=archive`, or other filters as
  archive searches, including completed events without the default future horizon;
- allows month-only searches across years, year-only searches across months, and blank dates
  across all history; old `month=YYYY-MM` URLs still work;
- uses **This month onward** to return to the default view;
- derives year choices from published event bounds and omits empty months in archive pages;
- pages archive searches in stable start-date/ID order with 50 events per page, preserving all
  filters in Previous/Next links and login return URLs; each page loads event details only after
  matching local dates in bounded lightweight batches;
- indexes events directly into overlapping weekends/months rather than scanning intervening
  empty years; archive pages omit empty-weekend claims because another page can contain matches;
- clips boundary weekends to Gregorian months only for an explicit Month selection; otherwise
  a Friday-only April 30 event belongs to the May 1 weekend;
- displays branch, location, activity/circle metadata, cancellation state, event and calendar
  links;
- renders the `public_event` layout with `templates/Gatherings/public_calendar.php` and
  `assets/css/gatherings_public.css`.

Rows show date, event name and stored location/address, hosting group, and compact activity
icons. The row and its keyboard-operable disclosure expand details. Event names link to the
configured website or the enabled KMP page. Expanded rows contain all public activities,
event information, and calendar downloads. Without
JavaScript, expanded content remains available through the no-script fallback.

Activities show Royal Progress first, Order Circle second, then all remaining activities. Within
each group they sort by configured `display_order`, then name and ID; stored assignment order
is untouched. This shared order also applies to other calendar views and activity selectors. The summary shows at most four activity icons, followed by an accessible **…** button
when more exist. Royal Progress and Order Circle use their configured activity icons, without
additional generic markers. Expanded rows use the same single badge per activity.
**Business** activities are administrative: omit them from
summary icons, expanded activity lists, filter choices, and overflow counts. Public event pages
also omit Business activities and their scheduled sessions, including for signed-in staff.
Filtering happens before schedule grouping, so empty days and sections are not rendered.
Internal event assignments and schedules remain available to staff.

The document owns vertical calendar scrolling. Desktop and tablet calendars keep the wide table;
its wrapper scrolls horizontally only when needed, with no separate vertical scrollbar.
At widths of 700px and below, events reflow into a continuous list: date beside the event name
and address, followed by the group and activity icons. Date ranges stay on one line; the year
and duration may wrap underneath. Month boundaries, empty weekends, and
continuation rows remain visible. Expanded details use one column, long content wraps, and
row disclosure controls have 44px touch targets. Explicit table roles retain the table's
accessible structure when CSS changes its visual layout.

The filter bar stays pinned as the document scrolls underneath. Phones and viewport heights
of 500px or less start with a compact native **Filters** disclosure. Opening it reveals the
same search, month, group and activity controls; activity choices open inline on phones.
The bar is capped at 60% of the viewport while open, leaving events reachable. Selected
activity names remain visible when filters are closed; the disclosure also summarizes applied
search, month and group filters. Resizing to desktop reopens the
controls; resizing must not hide a focused form field. Without JavaScript, filters start
open and scroll with the document, and expanded event information remains available.
Only keyboard-visible focus is revealed below the pinned bar; pointer focus does not move
the document during a row click.

The **Activities** filter starts collapsed and opens a picker up to 600px wide with
two columns of choices within each type at viewport widths of 600px and above. Phones use one
column. The searchable choice area remains capped at 240px. Each activity shows its configured icon or uploaded artwork and colors beside
its name. A border and checkmark indicate selection; keyboard focus has a separate outline.
Native checkbox semantics and form values remain available to keyboards, screen readers, and
JavaScript-free browsing, while the checkbox itself is visually hidden. Options are grouped by
**Activity Type**, with **Royal Progress** and **Order Circle**
first and expanded by default; other types start collapsed. All type headings are native
keyboard-operable disclosures. Each heading shows its selected count. Within each type, activities follow their configured
display order. Royal Progress includes **Any Royal Progress** and configured gathering activities;
Order Circle includes **Any order circle** and individual order activities. The aggregate choices
use `royals=1` and `circles=1` to match any attached activity with the corresponding Activity Type.
They combine with individual activity, search, group, and date filters. No RSVP is required.
Searching matches activity names and type headings, hides empty groups, and
preserves checked choices. Searching opens matching groups; clearing the search restores each
group’s previous expanded/collapsed state. The summary counts selections across all groups.
Selected activity and circle names remain visible beneath the controls, even
when the picker is closed or search hides their options. The names are also server-rendered
for JavaScript-free browsing. The selected-name list is capped at 90px on desktop and 64px on phones to keep the pinned
filters compact. Changing a selection announces that **Apply filters** is required; reverting
to the applied selection clears the reminder. Filters submit
explicitly and work with native form navigation. The month selector keeps the full two-year horizon accessible without adding a long
month-navigation rail. Empty rows under an active filter say **No matching events**, so they do
not imply a booking date is available. Month totals count distinct events within that month;
the page total counts distinct visible events across continuation rows.

`PublicCalendarService` owns date bucketing, continuation rows and activity ordering. Do not put
those rules in templates or reimplement the server-owned public event URL decisions in JavaScript.

An order circle is a normal gathering activity with **Activity Type → Order Circle**; names are not used
to infer the type at runtime.

## Rolling development demo events

`bin/cake seed_public_calendar --host kmp.localhost` creates or refreshes six published
events with ordinary names using the normal activity catalogue. Examples include Royal Visit activities,
Laurel and Pelican circles, every activity type, more than four activities on a row,
a ten-day event, and gaps between weekends. Dates are relative to the next Friday in
America/Chicago. Event pages are public; titles and descriptions have no demo/test labels.
Examples are distributed deterministically across existing local groups, rather than the
administrator's default group. Later changes to an example's host group are preserved.

The local Docker scheduler runs this refresh on startup and every 24 hours, keeping the
fixtures current while development services run. It uses the default `kmp.localhost`
tenant. Set `KMP_PUBLIC_CALENDAR_DEMO=false` when starting Compose to disable automatic
refresh. The command requires debug mode, a `.localhost` tenant host, an active tenant,
and a local PostgreSQL server; it never seeds a production deployment.

The event refresh tracks its six events by public ID in the tenant setting
`Development.PublicCalendar.EventIds`. It adopts older `[Calendar Demo]` event names and
removes that prefix in place, preserving IDs and public URLs. Later title edits do not
break refreshes or create duplicates. The daily refresh updates dates and publication
state and creates missing activity links. Other events are untouched.

`GatheringActivitySeedService` is shared by the normal development activity seed and the
calendar examples. It reuses normal names (including existing Archery/Rapier naming variants),
creates missing catalogue entries, and fills unclassified activity types. Existing normal
IDs, display order, descriptions, uploads, and configuration are retained. Daily refreshes
preserve configured icons and colors. Running the normal activity seed reapplies icon and
color defaults. Pass `--refresh-activity-icons` or `--refresh-activity-colors` to
`seed_public_calendar` to independently refresh either setting for catalog icons. Uploaded
artwork and its colors are preserved. Color defaults use readable foreground/background
pairs, including green Laurel, crimson Pelican, blue Defense, and gold Crown icons.
The known `[Calendar Demo]` and `[Local icon test]` activity duplicates are renamed in place
when no normal entry exists, or consolidated into the existing normal entry. Event links,
schedules, templates, award eligibility, waivers, and assignment permissions are retained;
duplicate links combine required flags and custom descriptions. Other custom activity names
are untouched. Neither event names nor activity names need demo/test markers.
Use the command again after a development database reset, or restart the local scheduler.

For POC, an operator may run the same command with `--poc --host <tenant-host>` from a staging
administrative job. It requires `KMP_ENV=staging`, `KMP_ADMIN_JOB=true`, and the execution-only
opt-in `KMP_ALLOW_POC_CALENDAR_SEED=true`. Production is refused. This adds or updates only the
six tracked examples and the normal activity catalog; it does not reset the tenant database.
Use `--refresh-activity-icons --refresh-activity-colors` to apply the packaged icon settings.

## Feed and calendar downloads

`GET /gatherings/feed` returns a cacheable multi-event iCalendar document for published
events from 30 days ago through two years ahead. It accepts supported grid filters under
`filter[column][]`, emits an `ETag`, and returns `304` for a matching `If-None-Match`.
Calendar subscriptions must retain the tenant hostname.

Per-event downloads use the gathering public ID. Unauthenticated access is allowed only when
the event is published or its public landing page is enabled; preserve the controller's
server-side visibility check when changing download links.

## Royal Progress

Royal Progress is managed through gathering activities of type **Royal Progress**, such as
**Royal Visit**. Attach these activities to an event using the normal activity controls.
Their configured icons, display order, and filters work like other gathering activities.

Attendance is independent of Royal Progress. There is no Royal Progress RSVP mode, office
eligibility flag, public attendance snapshot, or attendance-derived calendar filter. The
retirement migrations remove the former RSVP metadata and office flag while preserving
ordinary attendance records and sharing preferences. Retired filters are removed from saved
gathering views while their remaining filters and layout are retained. Applied historical migrations remain
unchanged so existing tenants and legacy backups can migrate forward.

## Calendar appearance and embedding

Open **Config → Public Events Calendar** to set the masthead text, calendar heading,
catalog icon or logo, subscription link, intro, and footer. The page uses the existing
App Settings edit permission. The heading appears above the filters when it is filled in.
Use Markdown for the intro and footer, and clear a text body to hide it. Preview the saved
calendar and embed from the links on the settings form.

The form offers theme presets, heading and body fonts, and hexadecimal color overrides.
Custom text and accent colors must have 4.5:1 contrast against the calendar surfaces.
`Plugin.PublicGatherings.CustomCSS` continues to load after the generated theme rules and
can override them. Review contrast, focus visibility, and reflow if using custom CSS.

Use the generated iframe code for a kingdom website. The embed URL is `/events?embed=1`,
and the settings contain independent controls for embedded header, intro, and footer
visibility. The default compact layout hides all three. Filters and archive pagination
stay inside the iframe. Event and registration links and **RSVP in KMP** open a new tab.
The RSVP link opens the standalone calendar with the filters and event selection preserved.

Enter each allowed HTTPS origin on its own line. Include the port if the website uses a
non-default port. The application adds these origins to `frame-ancestors` only on successful
responses for the canonical embed URL. Standalone, public event, and authenticated pages
keep their same-origin framing policy. The embed renders the public calendar regardless
of session state and is sent with `Cache-Control: private, no-store`.

Settings are one JSON record in each tenant's App Settings. Calendar logos use
`PublicAssetService` with tenant-scoped immutable keys and the existing public asset adapter.
Replacing the selected logo leaves the immutable previous asset available to cached documents.

## Source and verification map

- `config/routes.php`
- `src/Application.php` (tenant middleware order and browser security headers)
- `src/Controller/GatheringsController.php`
- `src/Policy/GatheringPolicy.php`
- `src/Services/PublicCalendarService.php`
- `templates/Gatherings/public_calendar.php`
- `assets/css/gatherings_public.css`
