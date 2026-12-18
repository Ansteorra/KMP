# What's New in KMP

Stay up to date with the latest features, improvements, and announcements for the Kingdom Management Portal.

<!-- CHANGELOG_SYNC_MARKER: This line is used by the sync-changelog prompt to track the last synced commit -->
<!-- LAST_SYNCED_COMMIT: b2537e1b31d584be770d4ec7a5d66d731f0bdf77 -->
<!-- LAST_SYNCED_DATE: 2026-12-18 -->

## KMP 1.5.21 — December 18, 2026

### Training Kingdom

- Platform administrators can now choose **Mailpit API (test inbox only)** for an existing training kingdom. Practice messages and attachments go to the test inbox over HTTPS. If Mailpit cannot confirm delivery, KMP reports the failure and does not retry through the live mail server.

### Security

- KMP now uses PHP 8.5.14, which fixes critical security vulnerabilities in how Apache handles web requests and helps prevent service interruptions.

## KMP 1.5.20 — December 17, 2026

KMP 1.5.20 makes it easier to move a bestowal to another gathering and to find the group hosting an event.

### Awards

- When editing a bestowal, open the gathering list to see all eligible gatherings without typing a search term. The saved assignment appears first and keeps the **Current** label while you choose a replacement.
- If the assigned gathering was cancelled, the edit form now warns you. The list also marks cancelled gatherings with a **Cancelled** label.

### Gatherings

- On a public gathering page, select the hosting group’s name in the event summary or footer to visit the group’s website. If the group has no valid website, its name stays plain text.

### Training Kingdom

- Training resets now recognize renamed branches and offices. This restores missing home branches and office assignments for practice members, along with a pending hire that earlier resets skipped.

### Administration

- Administrators can open the queue dashboard again to check job status and processing times. A database error previously prevented the page from loading on sites using connection pooling.

### Security

- Kingdoms that use a password for their own SMTP server now need an encrypted connection. Administrators can enable STARTTLS or use an implicit TLS host. KMP blocks delivery until the connection is configured securely.
- Updated the libraries that process PDFs, read configuration data and handle web requests to address security vulnerabilities.

## KMP 1.5.19 — December 9, 2026

KMP 1.5.19 finishes the fixes for setting up the training kingdom and makes backups more reliable.

### Training Kingdom

- The first reset of a new training kingdom no longer stops when the live kingdom requires every member to have a public ID.

### Administration

- Each kingdom's backups now always record that kingdom's own database layout. Previously, when kingdoms with different layouts ran on one deployment, such as the live kingdom and the training kingdom, a backup could record the other kingdom's index names and lose a rule that keeps some values unique, which could make the backup fail to restore.

## KMP 1.5.18 — December 9, 2026

KMP 1.5.18 fixes setting up the training kingdom.

### Training Kingdom

- Administrators can now run the first reset of a new training kingdom created in Platform Admin. It previously stopped before changing anything, saying the new kingdom already had members, because it counted the administrator every new kingdom starts with.
- The first reset now also works when the live kingdom was restored from an older backup. It previously stopped before changing anything.

## KMP 1.5.17 — December 9, 2026

KMP 1.5.17 adds a training kingdom where new Crowns and officers can practice before they work in the real one, makes choosing an award on recommendation forms faster, and fixes several gathering, warrant roster, and menu issues.

### Training Kingdom

- Practice at **training.amp.ansteorra.org**, a separate kingdom with the same roles, permissions, offices, branches, award catalogue, workflows, and settings as the live kingdom. No real members, officers, warrants, recommendations, gatherings, or documents are copied.
- Training comes ready to practice with: training members to sign in as, upcoming kingdom events to fill in, award recommendations to review and group into bestowals, and officer hires waiting for warrant approval. Some recommendations name people who are not members or misspell members' names, as real submissions do.
- Every training page shows a **Training environment** notice, and the site title reads **TRN**, so it is never mistaken for the live kingdom. Training email goes to a test mailbox and never reaches real people.
- Administrators can reset training to a fresh copy whenever needed. A reset never changes the live kingdom or signs anyone out of it.

### Awards

- Choose the award on **Submit Award Recommendation**, both signed in and on the public form, with a single **Award** field instead of picking an award type first. Type part of an award, barony, or award type name to see matching awards grouped as Kingdom awards by type, then Principality awards, then each barony's awards, with each award's level shown.
- Use the **Browse by type** buttons below the field to list every award of one type. After you choose an award, a summary shows its type, level, group, and description, and the specialty and gathering choices update as before. To change your choice, select **Clear**.
- Choosing an award that has no linked activities no longer shows an error while the form loads gatherings.

### Gatherings

- Gathering website and pre-registration links must now start with **https://**. The edit form and Guided Setup check this before you save. The kingdom calendar no longer links to an older http:// website; it uses the gathering's public page instead when that page is enabled.
- The public event page option on the edit form, and the embedded calendar's RSVP button, now use your kingdom's site name instead of "KMP".
- **View Public Page** now sits with the other gathering links, below the date, location, and RSVP summary, instead of in the buttons at the top of the page.
- Running **Guided Setup** again on an existing gathering now shows staff linked to a member by the member's name, with their stored role and contact details, instead of "Unknown". Saving without changes leaves them as they were. The steward help text now says a member steward's email and phone are filled in from their member record only if you are allowed to see them.
- Confirmation messages that name a record, such as removing an activity from a gathering or restoring a gathering, now show the whole message. They previously stopped where the record's name began. The same fix applies to similar confirmations on award, waiver, and administration pages.

### Officers

- On **Create Warrant Roster**, the icon for an officer who cannot be warranted now explains why, for example "Phone number is not set". It previously showed "Array" or always said the membership was not verified. Screen readers announce the same reasons.

### Administration

- The icon picker offers 322 more icons. A few existing icons, including the calendar, have refreshed drawings. Saved icon choices keep working unchanged.
- Members granted the gathering map repair permission now see **Gathering Map Repair** in the Config menu. Previously only super users saw it.

### Upgrade Notes

- After this release reaches production, operators create the training kingdom once by following [`deploy/azure/training-production-runbook.md`](https://github.com/Ansteorra/KMP/blob/main/deploy/azure/training-production-runbook.md). Releases keep it on the same version as the live kingdom from then on.

---

## KMP 1.5.16 — December 2, 2026

KMP 1.5.16 gives kingdoms more control over their public calendar, adds quick and guided ways to create gatherings, speeds up waiver workflows, and helps awards staff organize repeat recommendations.

### Public Calendar

- Customize the public events calendar in **Config → Public Events Calendar**. Set the title, icon or logo, theme, fonts, colors, introduction, footer, and calendar subscription link.
- Embed the public calendar on approved kingdom websites. Show or hide the header, introduction, and footer independently in the iframe. Visitors can filter events in place and open RSVP in KMP.

### Gatherings

- Create a gathering in a single form with **Quick Create**, or use **Guided Setup** to enter the basics, date and location, public page, staff, activities, and schedule, then review everything before saving. Editors can rerun Guided Setup from a gathering's page to add, edit, or remove staff, activities, and schedule entries at once.
- Both forms fill in the hosting group when you can create gatherings for only one group. Guided Setup offers only activities you may add for the chosen hosting group. Schedule dates, times, and durations stay within the gathering's dates and times, and new entries start when the latest entry ends.
- Choose where the kingdom calendar links: your group's website (the Guided Setup default, filled in from the hosting group), the KMP auto-generated gathering page (recommended, with a **Learn more** example), or no website link. Quick Create links to the hosting group's website when it has one, and otherwise to the generated page.
- Set gathering start and end times in quarter-hour steps in Guided Setup, the edit form, and the clone dialog, matching activity schedules. Existing times that are not on a quarter hour are kept.
- Location suggestions include venues as well as street addresses. Choosing a venue saves its name with the address and uses the venue's exact map location for directions. You can still type an address when map suggestions are unavailable.
- Gathering creation and waiver uploads share numbered steps and the same navigation controls on desktop and mobile. Return to an earlier step without losing your entries.

### Waivers

- Use Dataverse search and filters in the **Waiver Clerk Calendar** to narrow the month by hosting group, gathering type, activity, or waiver status. Filters stay applied while you move between months.
- The Waiver Clerk Calendar, ready-to-close list, waiver type summary, and mobile waiver gathering picker load much faster when a kingdom has many gatherings.

### Awards

- Open **Recs. Like This** on a recommendation to see other submissions for the same recipient and award, including closed history. Group open matches from the detail page or add them to an in-flight bestowal while keeping its recommendation as the group lead.
- Use **Record Award Given** on Award Bestowals to select a recipient, award, and past or ongoing gathering. KMP saves the bestowal as **Given**, links it to the gathering, and uses the gathering's start date without creating a preparation checklist.
- In the full **Record Ad-Hoc Bestowal** form, turn on **Include past gatherings** to find earlier events. Award Type search preserves ampersands in labels such as **Arts & Sciences**.

### Approvals, To-Dos, and Navigation

- **My Approvals** adds a tab for each type of approval waiting on you, after **Pending Action Items**. Each tab shows a count, and tabs and counts update after you respond.
- **Email this view** subscriptions on a My To-Dos or My Approvals type tab keep running on days when nothing of that type is waiting, instead of being stopped.
- Tabs space icons, labels, and count badges consistently. Gathering page header actions share one size, and grid view option buttons have rounded corners.

### Administration and Security

- Use **Config → Gathering Map Repair** to find gatherings whose map locations an earlier backup restore rounded to whole degrees. KMP looks up each address again and saves only corrections close to the stored location. Restores now keep full map-location precision.
- Update the container runtime to PHP 8.5.13 and apply dependency security fixes, including CakePHP 5.4.5, Twig 3.31.1, PDF Parser 2.14.0, ws, cross-spawn, and Addressable.

### Upgrade Notes

- Apply the normal core, platform, and tenant/plugin migration workflow before serving the new image. A core migration restores full precision to gathering map-location columns narrowed by an earlier restore and keeps the rounded values for repair. Administrators of affected kingdoms should then run **Config → Gathering Map Repair**, which requires the Google Maps key.

---

## KMP 1.5.15 — November 17, 2026

KMP 1.5.15 makes public event history easier to find, improves calendar RSVPs, and simplifies bestowal grids.

- Keep public calendar events visible throughout the current month, including completed events whose addresses and details are still useful to attendees.
- Browse all published events for a selected month with separate Month and Year filters. Leave either or both blank to search history by hosting group, royal presence, activity, or circle without an unwanted date restriction. Archive results use pages of 50 events, with filters preserved between pages.
- Show compact Anno Societatis years in public calendar month headings and beside the first Gregorian year on event pages. Repeat the AS year only when an event crosses the May 1 boundary, without duplicating the date range.
- RSVP from expanded calendar events beside **Add to calendar**, with matching button styling. **Log in to RSVP** supports password and passkey sign-in, returning to the same expanded event with filters preserved and its controls visible below the sticky filters. On public event pages, the RSVP invitation appears immediately below the event summary.
- Simplify bestowal grid Award labels by omitting the level while retaining specialties.
- Limit the bestowal grid Gathering filter to gatherings with assigned bestowals the user is authorized to view, including historical and completed bestowals, so unassigned practices and guild meetings do not crowd the list.

---

## KMP 1.5.14 — November 16, 2026

KMP 1.5.14 improves kingdom calendars, award preparation, court agendas, and waiver completion. It adds Kingdom and Local Calendar Deputy support, resolves review feedback, and speeds up gathering and bestowal pages while strengthening authorization and tenant administration.

### Calendars, Gatherings, and Activities

- Browse public events in a compact calendar with month boundaries, empty weekends, and continuing multi-week events. Phone layouts keep event dates, names, hosting groups, and activities on screen, with collapsible filters, larger touch controls, and single-column details. Event names open the public event page.
- Open **Kingdom Calendar** from desktop or mobile navigation. Calendar filters remain visible while scrolling, and **Any Royal Progress** includes custom activities configured as Royal Progress.
- Manage Royal Progress through gathering activities. Retired Royal Progress RSVP controls and office eligibility settings are removed; ordinary attendance and sharing preferences remain available.
- Add and edit gathering activities in a shared modal, with searchable icons, activity types, display order, and readable color choices. Royal Progress appears first, Order Circles second, then other activities. Business activities remain available to administrators and are hidden from public calendars and event pages.
- Keep the Activities tab selected after adding, removing, or editing an activity. Larger activity icons and matching Order Circle artwork make activities easier to identify.
- Add a **Calendar Deputy** office under the Kingdom Seneschal, with a role that can create and edit gatherings for any hosting group and publish or unpublish kingdom calendar events. The hosting group's Seneschal retains local editing access.
- Add a **Local Calendar Deputy** office under the Local Seneschal, with gathering creation/editing and desktop/mobile waiver uploads scoped to the appointed branch and descendants. This office requires no personal warrant and grants no calendar publication rights.
- Filter gathering types by the selected hosting branch and the creator's activity permissions. Calendar deputies can create eligible local-group events without unrelated activity grants; submitted creation and moves enforce the destination branch's permissions.
- Let Crown scheduling staff attach and schedule Crown Presence at child-hosted events. Restore scoped Coronet Presence and Principality Court access for Principality scheduling staff without granting general gathering editing.

### Awards, Court Agendas, and To-Dos

- Delegate award preparation for a specific gathering and awarding branch, with scoped access to bestowals, court agendas, and assigned To-Dos, plus an auditable revoke action.
- Configure a lead terminal To-Do with multiple bestowal outcomes, including **Given Not Received**. Authorized editors can correct a completed outcome while preserving its original completion history. Regalia permissions continue working with renamed fields.
- Prepare, order, edit, and print court agendas with scheduled-session dates/times and appropriately scoped recipient, herald, and recommendation notes. Court choices are ordered, and eligible bestowals can be assigned to a court in bulk.
- Show full award names and specialties together in court selection, planning, and printouts. Recommendation forms display award descriptions correctly and omit the separator when a description is absent.
- Keep scheduling prerequisites and gathering/court assignments synchronized across bestowal To-Dos. Improve bulk completion, My To-Dos, and submitted recommendations while retaining grid context.
- Offer optional completion notes from both My To-Dos and bestowal detail/quick checklists. Notes stay attached to the selected task and no longer carry into the next task's dialog.
- Keep the gathering picker available when responding to consecutive award recommendations. Recommendation actions include tooltips and accessible labels.

### Waiver Completion

- Report a lost waiver through the labeled **Lost** action beside **View**. Active loss reports satisfy gathering completion requirements while retaining their distinct status, notes, and audit history. Reversing a loss restores any unmet requirement.
- Close waiver collections directly through the authorized **Close Waivers** action. Completed losses no longer remain in missing/past-due lists, and declining an upload before marking it lost no longer creates a duplicate summary row. Existing files remain viewable and downloadable.
- Improve waiver action spacing, summary readability, and status contrast. The built-in closure workflow is corrected while preserving customized tenant workflows.

### Navigation, Performance, and Security

- Improve saved grid filters, sorting indicators, detail tabs, draft retention, and return navigation during partial saves. App Back controls use shared browser history, and sidebar preferences persist across page navigation.
- Load gathering forms and bestowal details faster by removing duplicate navigation, batching repeated permission checks, and avoiding unused mobile-menu queries on desktop. Mobile menus retain their authorized entries and counts.
- Cache shared catalogues and member authorization facts separately by tenant and identity. Committed changes and grant expirations invalidate cached access; impersonation uses the target member's authority. A lookup that crosses a grant's expiry cannot extend that grant through the cache. Current account/session checks and write authorization remain in place.
- Add optional, bounded PostgreSQL connection pooling for web requests, preserving tenant database roles and connection cleanup. Readiness and migration checks retain PostgreSQL TLS settings.
- Restrict approval details and reassignment candidate discovery to authorized users based on current assignments and response history. Reassignment removes the former assignee's pending access.
- Require fresh MFA, explicit confirmation, and audit recording for sensitive tenant mail changes. Restrict mail credentials and API destinations; unsafe stored overrides block delivery until corrected.
- Refresh tenant routing after committed changes, validate trusted-proxy metadata, enforce Platform Admin account lockout, and protect sign-out mutations with CSRF-checked POST requests.
- Apply dependency security fixes, including CakePHP 5.4.4, Symfony Process 7.4.22, gRPC, and Addressable, alongside fixes for filesystem paths, YAML, query strings, redirects, and schema validation.

### Upgrade Notes

- Apply the normal core, platform, and tenant/plugin migration workflow before serving the new image. This installs activity/award/waiver updates, deputy-role configuration, and authorization-cache invalidation triggers. Retired Royal Progress attendance fields are removed; use gathering activities for Royal Progress.
- Deputy setup creates offices and roles without appointing members. Assign **Can Record Lost Waivers** to the intended roles; it does not grant broader waiver administration.
- Review tenant mail overrides and trusted-proxy configuration using the [security boundary guide](https://github.com/Ansteorra/KMP/blob/main/app/docs/security-review-boundaries.md). Configure optional web pooling and connection budgets using the [Azure deployment guide](https://github.com/Ansteorra/KMP/blob/main/deploy/azure/README.md#optional-web-database-connection-pool).
- **Turbo Drive and live updates remain disabled for this release.** Their foundation is included behind separate switches; enabling them requires the documented browser, accessibility, infrastructure, and load acceptance gates.

---

## KMP 1.5.13 — October 21, 2026

KMP 1.5.13 is a security release addressing the October 21 critical PHP vulnerabilities and updating dependencies with security fixes.

- Update the container runtime to PHP 8.5.12, which fixes critical vulnerabilities CVE-2026-109618 and CVE-2026-109619.
- Require patched PHP versions when building application containers, including images that use a prebuilt runtime.
- Update application dependencies and bundled tooling with security fixes, including denial-of-service fixes in YAML and Markdown parsing.

---

## KMP 1.5.12 — October 7, 2026

- Authorization request and renewal forms, including mobile, now display recipients as **Member Name, Group** (for example, **Martin Malone, Bjornsborg**), sorted by member SCA name and without group type prefixes such as “Barony of.”
- Grid edits and bulk updates preserve the current page, search, filters, and sorting, including Bestowals and Recommendations. Returning from a record keeps your place; if updates remove the last page, the grid moves to the last available page. Branches search now loads results correctly.
- Grids offer a **Rows per page** control. Your selection stays with the current grid state and is included when saving or updating a view.
- The Waiver Dashboard separates **Future Waivers** (gatherings ending in the next 30 days), **Waivers Due** (ended within the last 30 days), and **Past Due Waivers** (day 31 onward). Past-due lists include older and partially submitted gatherings, with missing waiver details.
- Branch compliance counts now match past-due waiver requirements and gatherings. A short explanation clarifies the counts, and selecting a branch opens its actionable past-due list.
- Mobile waiver submission lists authorized open gatherings by oldest end date first, including older outstanding gatherings.
- Updated dependencies with security fixes and maintenance improvements.

---

## KMP 1.5.11 — September 25, 2026

KMP 1.5.11 adds scheduled grid emails, more flexible passkey setup, and remembered device choices. It also improves waiver review, modal usability, gathering attendance, and back-arrow navigation.

### Passkeys and Device Choices

- Passkeys that support offline encryption can protect both login and offline information. Other passkeys, including compatible password-manager passkeys, remain usable for online login; add a PIN for offline decryption or finish online-only setup with a clear warning and add the PIN later. When offline, use the passkey for authentication and the PIN to unlock saved information when passkey authentication is available; PIN-only access remains available when it is not.
- Device setup remembers **Use online only** for each account in the current browser across logout and future visits. **Security** remains available to change the choice, and stopping trust also suppresses repeat setup prompts.

- Stopping device trust from the public recovery screen now revokes its server passkey before removing saved information. Failed revocation preserves the saved copy for retry.

- Successful passkey sign-ins update the member’s last-login time, keeping member records current.

### Grid Email Subscriptions

- New subscription names include the tab and page, such as **Pending - My Approvals**, so matching tab names are easy to distinguish.

- **Email this view** sends a summary of up to 50 matching rows and a link from My Approvals, My To-Dos, Warrant Rosters, and Bestowals daily, every three days, or weekly. Subscriptions capture the current view, including unsaved filters, search, sorting, and columns. Empty scheduled results are skipped.
- **Send me a sample** emails the current view immediately without creating a subscription or changing its schedule.
- Manage or cancel subscriptions in a scrollable modal on your profile. Cancellation stays in the modal, and management links from emails open your own profile correctly.
- Each delivery checks current account permissions and view access. Subscriptions stop gracefully when that access is lost.
- Kingdoms can customize the subject and email bodies in **Email Templates → Grid Email Summary** and choose the template in **App Settings → Email.GridSubscriptionTemplate**. Samples and scheduled emails use the same template, and changes apply to subsequent sends without a workflow.

### Waivers, Gatherings, and Navigation

- **Config** menu entries appear alphabetically, including plugin settings.

- Schedule activities with quarter-hour start times and a duration from 15 minutes to 4 hours, or choose **Other — see description** for an open-ended activity. Existing schedule times remain intact when editing.
- Schedule duration labels show exact minutes, including 15- and 45-minute activities.
- Gathering details open correctly when scheduled activities have end times, and schedule durations retain fractional hours.
- Waiver Dashboard sections start collapsed so it is easier to find the section you need.
- Gathering waiver summaries show Uploaded, Exempted, Declined, or Pending status, reasons, uploader, and upload date. Decline eligibility appears with the actions; retention details remain on the individual waiver page.
- Long modal content scrolls within short desktop and mobile viewports, including forms and embedded content. Public gathering attendance dialogs also scroll correctly and support updating or confirming removal of an RSVP.
- **Mark Your Attendance** in Gathering Details reliably opens RSVP, and successful saves close the dialog. Reopening the gathering shows the updated attendance, with improved keyboard focus handling.
- App back arrows return to full pages instead of unstyled modal content. Modal requests and background activity no longer interfere with navigation history, and previously affected history clears automatically.

### Upgrade Notes

- Apply the core and platform migrations through the normal deployment workflow to install subscription storage, its recurring schedule, and the default email template and setting. Existing kingdom email customizations are preserved.

---

## KMP 1.5.10 — September 15, 2026

KMP 1.5.10 improves award and officer workflows, member administration, saved views, and trusted-device access. It also strengthens account security, privacy, document handling, and deployment controls. These notes cover changes since KMP 1.5.9; publication and production rollout are pending.

### Awards, Recommendations, and Court Planning

- Rejected recommendations now close as **No Action** and retain the rejection reason. Final approval sends recommendations directly to an open bestowal in **Need to Schedule**, without new King Approved or Queen Approved intermediate states. Scheduling and conferral update linked recommendations to **Scheduled** and **Given**, respectively. Migrations also correct eligible historical rejected recommendations.
- **Sync Outdated Recommendations** on an approval process restarts its eligible outdated open recommendations at the first step of the current process. Synchronization runs in recoverable background jobs, with persistent progress and restarted/skipped/failed results on the process page. Repeated clicks reuse the active run. Previous runs and responses remain in the audit history, but previous decisions do not count toward the replacement review. Already-current, unrelated, closed, grouped-child, and bestowal-owned records are excluded; synchronization itself never approves a recommendation or creates a bestowal.
- **Sync Outdated Bestowals** on a to-do template updates its outdated open bestowals to the current template. Matching completion history is preserved, removed items are cancelled with an audit trail, and applicable items and prerequisites are reconciled. Empty templates and an explicit Required field of None are respected. Synchronization never marks a bestowal Given.
- Synchronization requires the appropriate award/template administration authority or the new **Can Synchronize Award Workflows** permission, which requires a warrant and is granted to the Ansteorran Crown role. Each action is limited to the selected process or template. Approval synchronization discovers outdated work in the background; template synchronization becomes unavailable when no eligible outdated bestowals remain.
- Removing a grouped recommendation during active review starts that child's own current approval process from step one while the group head and remaining children keep their progress. Removing one child preserves a remaining head-plus-child group; **Ungroup All** explicitly dissolves the group. Bestowal-owned recommendations remain protected from incompatible regrouping.
- Cancelling an open bestowal now requires a reason. Cancellation closes open to-dos with an audit trail, retains completed history, clears bestowal-owned recommendation fields, and starts a fresh review for each standalone recommendation or group head; grouped children return to Linked. Finalized bestowals show read-only checklists and reject stale to-do changes.
- Bestowal To-Do Templates can designate one **Terminal** task. Built-in **Given** tasks are terminal: deliberately completing one marks the bestowal Given and audit-closes every unfinished required or optional task as not applicable. The confirmation lists unfinished work; completed history is retained. Terminal tasks never complete automatically, and their own configured field requirements still apply. Templates without a terminal task retain their existing completion rules.
- **Mark Given** validates malformed dates without changing the bestowal and checks the current terminal task and its assignee after locking the bestowal. Concurrent template synchronization cannot bypass that authorization; failed finalization rolls back task completion.
- Existing open bestowals adopt terminal settings only through **Sync Outdated Bestowals**. Synchronization preserves history and never finalizes a bestowal, including when Given was previously checked. Those bestowals require explicit finalization confirmation.
- Reopening a scheduling task now confirms and reverses its assignment. Reopening Event Scheduled removes this bestowal's event and court assignments and reconciles dependent tasks; reopening Added to Agenda removes court assignment and agenda placement while retaining the event. These changes do not delete gatherings or court activities. A terminal Given action can still explicitly finalize the bestowal with unfinished scheduling work.
- Ad-hoc bestowals support recipients without a linked member account or recommendation. Creation and editing support shared notes, and a permission-aware Notes tab displays the bestowal's notes.
- Public and signed-in award recommendation forms now accept multiline reasons. Recommendation gathering visibility is retained, while public submissions are limited to supported fields and links to existing gatherings.
- Scoped Crown, Principality, and Baronial Court planners can attach eligible Court activities before assigning a bestowal, schedule those Courts, and edit their own scheduled Court entries without receiving general gathering-edit permissions.

### Officers and Warrants

- Officer assignments can be edited even when no office email is present. The edit dialog supports office email, deputy description, start/end dates, and existing term-note history; changing term dates requires a new audit note.
- A tenant-customizable assignment-update workflow coordinates the assignment, granted role, warrant coverage, and member email. Shortening a term shortens issued warrant coverage; correcting a term into the past ends access when the correction is recorded.
- Extending a term requests additional warrant coverage while preserving the current issued warrant. Coverage is limited by the term and available warrant period, with a warning when a later part of the term still needs coverage. Matching pending requests are reused; changed requests replace stale pending work without removing unrelated requests from shared rosters. Replaced rosters are identifiable in the roster views.
- Member profiles show the current or most recent officer warrant expiration with expandable warrant history ordered by expiration.
- Office **Reports To**, **Deputy To**, and **Grants Role** fields use searchable, alphabetically ordered autocomplete controls that preserve existing selections and hide inactive hierarchy fields.

### Members, Gatherings, and Saved Views

- SCA-name and other supported case-insensitive searches also ignore diacritics, so unaccented text can find accented names.
- **Member Data Import** can update either membership or background-check expiration dates using a two-column CSV. It validates date formats, headers, and duplicate member numbers, reports unmatched numbers, and restricts access to super users or the current Kingdom Seneschal with the dedicated import permission.
- Membership reviewers can **Request new upload** for an unreadable card, with a workflow-driven email to the member. Membership-card validation supports genuine JPEG/JFIF, PNG, GIF, and WebP images and rejects invalid content.
- Bestowal tasks awaiting a gathering or court assignment show completion guidance instead of incorrectly saying the task is not assigned to you.
- Saved relation filters, including Bestowals Award Group, Award Type, Member, Award, and Gathering, reload correctly after saving and switching views. Existing saved filters work without recreation.
- PostgreSQL grid sorting by office/member names, award abbreviations, and approval queues correctly loads related warrants and gatherings. Platform-admin error pages render without a secondary changelog-link routing error.
- Saved/custom grid views retain visible, locked system filters when copied or saved. Recommendations, My Approvals, My To-Dos, Gatherings, and Warrants retain their required personal, status, and time constraints.
- My To-Dos displays each completion or reopening confirmation once and reuses owner-state checks for tasks belonging to the same record.
- My Approvals and My To-Dos support custom views. Approvals add requester-name filtering and corrected queue sorting; to-dos add title, required/optional, and gathering filters. Replaced approvals explain why a new process needs fresh decisions.
- Authenticated gathering-calendar users can create personal saved views and switch them through shared view tabs. Successful attendance registration closes its modal and gives accessible saved feedback. Modal errors, repeat submissions, and focus restoration are handled more consistently.
- Gathering-calendar Month, Week, and List controls keep their selected indicator in sync after navigation and saved-view updates. Event titles in List View open the gathering page without a “Content missing” error.
- Workflow designer loading and saving preserve declared output branches, including next/default aliases and custom outputs, and position nodes sensibly when saved layout information is incomplete.

### Activity Authorizations

- Migrated activity authorization workflows resolve their authorization from the workflow's entity association or trigger data, so approval and denial no longer depend on a missing request-creation step. Conflicting references stop safely.
- Failed authorization creation, activation, or denial stops the workflow before later notifications or completion. Request creation returns the exact record ID instead of looking up the latest pending request.
- A separately operated, previewable SQL repair supports reviewed legacy workflows on 1.5.9 and 1.5.10. It preserves approval evidence, restores approved authorizations using original approval dates and approvers, closes explicitly reviewed renewal predecessors, and records repair history. Installing 1.5.10 does not automatically approve historical requests.

### Account Security, Trusted Devices, and Offline Access

- Member sessions are bound to their tenant and reload current permissions. Password, email, account-status, and other credential changes revoke earlier sessions and devices. **Security** provides guided password and sign-out actions, including **Sign out all devices**, in a mobile-friendly dialog.
- **Trust this personal device** verifies the account password, then protects the saved login and approved offline information with a 6–12 digit PIN or a supported device passkey. Setup confirms both protection and offline readiness; unsupported passkeys offer a PIN fallback. Choosing Not now leaves the browser online-only.
- Trusted devices use the same mobile authorization card, Events, and My RSVPs screens online and offline. Approved data refreshes automatically while the app is open and connected, and remains usable for up to seven days after verification. Individual authorization expirations remain visible. Mobile fonts and icons are bundled for offline use.
- Offline RSVPs are encrypted and retain the member's explicit Kingdom, Hosting Group, and Nobility/Crown sharing choices. They send after reconnection and authentication, with duplicate protection on retries. Notes, changes to confirmed attendance, and cancellation of confirmed RSVPs still require online access; closed-app background sending is not promised.
- Logout ends the server session and locks saved information across tabs. The trusted device can still reopen the encrypted copy offline with its PIN/passkey. **Stop trusting this device** removes the copy and waiting RSVPs; observed credential revocation or account changes invalidate it. Disconnected devices cannot receive revocation until they reconnect.
- Login switches between device unlock and email/password, offers only device unlock while offline, and avoids redundant prompts on signed-in pages. Security and device messages use the configured short site title. Legacy quick-login PIN users receive instructions to sign in online with their password and set up a new PIN or passkey.
- Public offline shells exclude personalized HTML and private responses; approved private information is held separately in the encrypted vault. Known legacy plaintext browser caches are cleared when devices load the update.
- Password recovery uses generic responses and shared throttling. Platform administration is restricted to configured platform hosts; MFA and recovery codes cannot be reused. API credentials are accepted only through Bearer or X-API-Key headers, not URL query parameters.

### Privacy, Documents, and Runtime Updates

- Member details, contact lookups, API responses, grids, and exports apply each target member's private-information permissions. Private-field search/filter/sort controls respect those permissions. Attendance details in award and gathering helpers follow the recipient's authority and the member's sharing consent, including restrictions for minors.
- Every uploaded PDF is validated before a waiver becomes active. Invalid, unsupported, oversized, or partly invalid batches fail without reporting partial success. Bounded PDF processing and thumbnail validation reduce resource exposure, and diagnostics omit sensitive document, request, and member content.
- Runtime updates include CakePHP 5.4.2, Authentication 4.2.1, the Azure storage SDK integration, image/PDF libraries, and the frontend build and editor dependencies. Production container defaults move to pinned PHP 8.5.10 on Debian Trixie, Node 26 asset builds, and AMD64 images for Azure. Native document/image processing, login, printing, and exports require candidate-level regression checks.
- Developer documentation and API references are refreshed, with stricter documentation checks and reproducible development seed dates, award catalogs, and warrant-approval history.

### Upgrade and Operator Actions

- Restored PostgreSQL backups preserve conditional uniqueness, including the rule allowing one terminal task per bestowal template.
- Apply core, platform, Awards, and Officers migrations in the documented order. Fleet migrations include suspended tenants, back up tenants with pending changes, verify core/plugin histories, and clear tenant routing caches after success. A suspended tenant cannot reactivate with an outdated schema.
- Legacy environment secrets import only when the encrypted database store is missing the value; existing rotated values take precedence. Backup-key reconciliation and migrations retain their safety checks.
- Azure deployment requires separate runtime and administrative database identities, vault/storage grants, and a dedicated administrative job. Deployment now checks that infrastructure before changing PostgreSQL configuration or importing an image. This check does not create missing infrastructure; existing shared-identity installations need the one-time transition first.
- Dev candidates run the full quality gates for their exact commit before image publication and POC deployment, allowing team validation through a dev-to-main PR before merge. Production still requires main-branch quality evidence and POC validation for the exact release commit.
- Backup storage is configured independently from document storage, with dedicated encrypted archives and administrative backup/restore/retention work. Builds and releases use pinned inputs, immutable image digests, security gates, and software inventories; the same validated digest is promoted later.
- Plan for one-time member/platform sign-in and legacy device re-enrollment. Move any URL-token integrations to supported credential headers. Legacy installer, updater, and backup/restore executables are retired; operators must disable installed copies and secure historical backups and logs.
- Follow the [security rollout guide](https://github.com/Ansteorra/KMP/blob/main/deploy/azure/security-rollout.md) and [remediation register](https://github.com/Ansteorra/KMP/blob/main/app/docs/security-remediation-log.md). Physical-device acceptance, the infrastructure transition, effective production access checks, residual native-advisory review, private networking, and historical-data cleanup require explicit follow-through. Code changes and passing automated tests do not establish production readiness.

---

## KMP 1.5.9 — August 16, 2026

### Workflow Editing and Publishing Hotfix

KMP 1.5.9 restores reliable workflow editing and publishing for current and legacy workflow definitions.

- The visual workflow designer now preserves schema version, schema reference, and start-node metadata when saving a workflow graph
- Newly created workflows include the current workflow definition schema metadata automatically
- Drafts created from legacy workflows that predate schema metadata are upgraded safely when they are created, saved, or published
- Explicit unsupported schema versions remain unchanged and are still rejected during publishing

📅 August 16, 2026 · `Hotfix`

---

## KMP 1.5.8 — August 11, 2026

### Bestowal Export and Framework Compatibility Hotfix

KMP 1.5.8 restores gathering bestowal exports and updates the application runtime for reliable migrations, backup compatibility, and local multi-tenant development.

- Gathering bestowal CSV exports now complete successfully and include recipient titles, pronunciation, pronouns, bestowal reasons, court preferences, and spreadsheet-safe court slot text
- Printed court agendas now include each recipient's court availability and notification preferences
- My Approvals grids now provide a Workflow dropdown populated only with workflows represented in that user's approvals
- The application runtime now uses CakePHP 5.4.1 and CakePHP Migrations 5.2.6, with related development tooling updated for compatibility
- Core, platform, and plugin migrations preserve their established migration-history tables so tenant upgrades and backup compatibility checks continue to recognize applied migrations
- Backup and restore compatibility checks now recognize migrated workflow data consistently on PostgreSQL and MySQL
- Local Docker startup and database reset workflows now support configurable tenant host aliases, safer database initialization guards, and stricter permissions for local secrets
- Application and public gathering pages now load the same Bootstrap Icons version from a consistent source

📅 August 11, 2026 · `Hotfix`

---

## KMP 1.5.7 — July 30, 2026

### Waiver Review and Autocomplete Hotfix

KMP 1.5.7 gives seneschals more time to review uploaded waivers and restores reliable autocomplete searches after editing or replacing a prior selection.

- Uploaded gathering waivers can now be declined for up to 90 days after upload instead of 30 days
- Autocomplete fields now continue returning results after a selection, blur, backspace, or replacement search
- Stale search responses no longer reopen results after the field loses focus or overwrite a newer search
- Autocomplete controls now remain stable across repeated Turbo or Stimulus reconnects
- Touch interactions recover correctly when the browser cancels a result-list gesture

📅 July 30, 2026 · `Hotfix`

---

## KMP 1.5.6 — July 28, 2026

### Faster, Clearer Waiver Uploads

KMP 1.5.6 makes gathering waiver uploads clearer and faster on desktop and mobile while preserving more detail in stored waiver documents.

- Waiver uploads now show distinct image preparation, measured network upload, server conversion, and saved states so users always know what is happening
- Upload progress remains accessible to keyboard and assistive-technology users, and failed or timed-out uploads restore the wizard for a straightforward retry
- Supported images are resized, converted to black and white, and compressed in the browser when that produces a smaller upload; uploaded PDFs remain unchanged
- Server-generated waiver PDFs now embed image pages at up to 150 DPI with JPEG quality 80 while avoiding unnecessary upscaling of smaller originals
- Stable release announcements now publish these same canonical changelog notes to the release Discord channel

📅 July 28, 2026 · `Feature Release`

---

## KMP 1.5.5 — July 24, 2026

### Authorization Card and Calendar Hotfix

KMP 1.5.5 restores complete activity authorization cards and improves gathering calendar navigation and filtering.

- Mobile and printable activity authorization cards once again show current authorizations and the activities the member can authorize
- Activity Authorization reports once again run correctly on PostgreSQL when filtering by date, branch, and activity
- The gathering calendar's Today action now uses the member's timezone and moves to a clearly marked current date in month, week, and list views
- Gathering grids now offer a timezone-aware Today or after filter without exposing filter-only fields in the column picker
- Membership verification status labels more clearly distinguish member, parent, and fully verified minors
- POC and production cutovers now clear shared dynamic tenant model metadata before starting the new web revision, preventing stale schema information after deployments

📅 July 24, 2026 · `Critical Hotfix`

---

## KMP 1.5.4 — July 22, 2026

### Verification Queue and Membership Processing Hotfix

KMP 1.5.4 restores reliable membership verification and ensures Pending Verifications grids populate immediately when reviewers switch tabs.

- Pending Verifications tabs now display their member columns and rows immediately without requiring a page refresh
- POC and production deployments now clear tenant and platform database schema metadata before starting a new web revision, preventing verification failures after schema-changing upgrades
- Failed membership verification saves now record validation details for administrators while leaving the member and uploaded card unchanged

📅 July 22, 2026 · `Hotfix`

---

## KMP 1.5.3 — July 22, 2026

### Membership Card and Bestowal Display Hotfix

KMP 1.5.3 restores reliable access to uploaded membership cards and corrects recipient names in the Bestowal grid.

- Membership cards awaiting verification now use persistent tenant-aware storage so authorized reviewers can reliably open them after deployment
- Membership card images remain restricted to authenticated users with membership-verification permission
- Processed and replaced membership cards, including generated thumbnails, are securely removed when they are no longer needed
- Membership verification stops and reports an error if the processed card cannot be securely deleted
- The Bestowal grid now displays the stored recipient SCA name when a Bestowal is not linked to a member record
- POC and production web cutovers now verify that the intended Azure revision and image are ready before deployment reports success

📅 July 22, 2026 · `Hotfix`

---

## KMP 1.5.2 — July 20, 2026

### Case-Insensitive Data and Officer Export Hotfix

KMP 1.5.2 completes the PostgreSQL case-insensitivity update and fixes public officer CSV exports for open-ended appointments and lowercase status filters.

- Human-facing names, contact details, addresses, labels, statuses, and workflow states now compare case-insensitively across core KMP, Activities, Officers, Awards, Waivers, Queue, and platform administration
- Security-sensitive passwords, salts, hashes, tokens, keys, identifiers, paths, URLs, and serialized values remain case-sensitive
- Public officer CSV exports accept status values regardless of capitalization
- Officer appointments without an expiration date export with a blank End value instead of truncating the CSV with an application error
- Upgrade migrations check unique values for case-only collisions before conversion and preserve their original database types for rollback
- Release image smoke tests now run with production configuration before promotion
- POC and production releases now reuse the merged commit's quality evidence and promote the exact POC-tested image, avoiding repeated browser suites and image rebuilds

📅 July 20, 2026 · `Hotfix`

---

## KMP 1.5.1 — July 20, 2026

### PostgreSQL Compatibility and Deployment Hotfix

KMP 1.5.1 restores the case-insensitive behavior users expect for names, email addresses, searches, and filters on PostgreSQL-backed installations while preserving the original capitalization of existing data.

- Login, password reset, quick login, and duplicate-email checks now match email addresses regardless of capitalization
- Member, officer, award, waiver, autocomplete, API, and grid searches now behave consistently across PostgreSQL and MySQL
- Saved grid filters remain case-insensitive without applying text operations to numeric relationship fields
- Human-facing names and labels use case-insensitive PostgreSQL comparisons while security-sensitive tokens, hashes, identifiers, paths, and workflow keys remain case-sensitive
- Award recommendation grouping states are installed reliably during upgrades
- Azure deployment now enables required PostgreSQL extensions safely, preserves existing extension settings, and supports POC databases hosted on a shared PostgreSQL server
- Worker canaries, migrations, health checks, and web cutover now complete through the guarded POC and production deployment pipeline

📅 July 20, 2026 · `Hotfix`

---

## KMP 1.5 — July 19, 2026

### KMP 1.5 Major Release

KMP 1.5 is a major upgrade focused on making day-to-day kingdom work smoother, clearer, and more reliable for members, officers, Crown staff, and site administrators. This release replaces several older, one-purpose approval paths with a shared workflow system, improves award recommendation and bestowal tracking, and adds the platform foundation needed to run multiple tenant sites more safely.

For members, the biggest outcome is a clearer experience: requests, approvals, recommendations, and follow-up work now move through more consistent screens, better notifications, and more accessible controls.

- **Approvals are easier to find and act on.** Members and officers now have clearer My Approvals and All Approvals views, including expandable request details, assigned-to information, reassignment support for administrators, and mobile-friendly approval screens.
- **Recommendation decisions are now part of a guided workflow.** Award recommendations can move through configurable approval steps, feedback requests, Crown review, scheduling, and bestowal preparation with better status tracking and fewer hidden handoffs.
- **Recommendation feedback is more useful.** Feedback requests can use custom responses, route through approval workflows, and keep recommendation context together so reviewers can understand what they are being asked to decide.
- **Bestowals now connect the award plan to the original reasons.** Linked recommendations are visible from the bestowal record and the bestowal grids, including the recommendation reasons that help Crown and heralds prepare court notes.
- **Award planning grids are more responsive.** Recommendation and bestowal grids now update individual rows after modal edits when possible, reducing full-page refreshes and keeping users in context.
- **Grouped recommendations are easier to review.** Recommendation grouping, grouped-child display, exports, and gathering award views were improved so related recommendations can be handled together without losing individual details.
- **Officer and warrant approvals now use the same approval experience.** Officer release and warrant roster decisions have been moved onto the shared workflow system, bringing them in line with the rest of KMP's request handling.
- **Activity authorization approvals are more consistent.** Authorization request, renewal, retract, revoke, and denial flows now use the shared approval engine and clearer status handling.
- **Platform administration is ready for multi-tenant operations.** KMP now includes tenant isolation foundations, tenant provisioning tools, a platform operations portal, release compatibility checks, migration drills, and safer deployment/rollback practices.
- **Nightly and deployment operations are more reliable.** Azure nightly environments, PostgreSQL-compatible migrations, encrypted backup seeding, health checks, and deployment helper scripts were improved so test sites can stay closer to the current branch.
- **Accessibility received a broad pass.** Workflow designers, grids, autocomplete controls, mobile approvals, modal forms, and dynamic updates were improved for keyboard users, screen readers, focus handling, labels, contrast, and status announcements.
- **The front end is faster and easier to maintain.** The asset build moved to Vite, heavy browser dependencies are split more efficiently, and late-loaded modal content reconnects its JavaScript behavior more reliably.
- **Testing and release confidence are stronger.** This release adds broader PHPUnit, Jest, and Playwright coverage for approval journeys, workflow emails, award workflows, platform provisioning, grid behavior, and accessibility-sensitive interactions.
- **Security and dependency maintenance were refreshed.** Several npm and Composer dependencies were updated, public lookup rate limits were added, and deployment/proxy handling was hardened.

📅 July 19, 2026 · `Announcement`

---

### Public Kingdom Calendar and Easier Event Discovery

Members and visitors can now use a polished public kingdom calendar to find published gatherings, understand event details, and follow royal progress without signing in.

- Kingdom staff control which gatherings appear publicly through dedicated publishing permissions
- Royal progress RSVPs are highlighted while preserving the office and branch represented at the time
- Activity filters make it easy to find courts, circles, martial activities, and other event features
- Event websites, pre-registration links, closing dates, and multi-day durations are easier to find
- Administrators can theme the calendar through app settings without changing application code
- Cleaner cards, progressive details, stronger date contrast, and responsive layouts improve mobile scanning

📅 July 19, 2026 · `New Feature`

---

### Approval Triage and Bulk Decisions

Members and officers can process approvals more efficiently with clearer context, a personal triage board, and bulk actions for related requests.

- A personal Kanban-style board organizes approvals by working status
- Searchable request titles and inline recommendation details provide context before opening a request
- Authorized users can select and respond to multiple approvals of the same type at once
- Validation prevents incompatible approval types from being combined accidentally
- Responsive approval screens keep triage and bulk actions usable on mobile devices

📅 July 19, 2026 · `Improvement`

---

### Court and Bestowal Planning

Award planning now connects recommendation decisions, gathering schedules, bestowal tasks, and court agendas with fewer manual handoffs.

- Court schedule managers can maintain the activities they create without receiving full gathering-edit access
- Ranked gathering suggestions are shared across approval responses, bulk scheduling, and bestowal to-do completion
- Heralds can assign one gathering to multiple bestowal tasks in a single operation
- Court agendas rebuild from the live gathering schedule so timing and lane changes appear immediately
- Feedback and approval screens show clearer branch, award, and specialty context

📅 July 19, 2026 · `Improvement`

---

### Protected Crown and Herald Bestowal Details

Sensitive bestowal information is now limited to the roles that need it, with the same protections applied across forms, grids, exports, details, and court preparation.

- Crown users can access Herald Notes, Noble Notes, Reason Summary, and Linked Recommendations
- Crown Court Management users can access Herald Notes without receiving the other Crown-only fields
- Other bestowal viewers no longer receive protected field values
- Source is removed from default bestowal views to reduce unnecessary exposure
- Permission mappings and protected to-do labels remain intact through upgrades and restores

📅 July 19, 2026 · `Security`

---

### More Reliable Workflows and Waiver Closures

Approval, recommendation, and waiver workflows now recover more safely from retries, concurrent workers, and temporarily vacant offices.

- Workflow execution prevents duplicate scheduling and conflicting updates across concurrent workers
- Recommendations with no eligible approver remain visibly blocked instead of completing silently
- Recommendation status follows the bestowal lifecycle from submission through scheduling and completion
- Recommendation-to-bestowal tasks preserve required follow-up work and gathering assignments
- The waiver closure workflow is activated for both new and upgraded installations

📅 July 19, 2026 · `Improvement`

---

### Safer Backup and Restore Administration

Backup policy and disaster-recovery operations are now coordinated from the platform while tenants retain appropriate self-service access.

- Platform administrators can manage backup policy, scheduling, retention, and restores across tenants
- Tenant administrators retain authorized backup viewing, requests, and downloads
- Recovery-key export tracking improves accountability for protected backup access
- Compatibility checks and maintenance mode guard destructive restore operations
- PostgreSQL restores now replace schema and data atomically while respecting discovered foreign-key dependencies
- Cache and migration metadata are refreshed after restoration to prevent stale schema behavior

📅 July 19, 2026 · `Improvement`

---

### Faster, Private Profile Photos

Profile photos now load as compact, self-healing thumbnails instead of repeatedly transferring full-size originals through the application.

- Existing photos automatically gain optimized thumbnails on first use with no manual migration
- New and legacy images are resized safely with orientation and transparency handling
- Private browser caching, versioned URLs, and conditional requests reduce repeat downloads
- Profile-photo and mobile-card image endpoints require authentication
- Shared document reads reuse initialized tenant storage connections for faster waiver previews and downloads

📅 July 19, 2026 · `Improvement`

---

### Production Performance and Operational Visibility

KMP's production runtime now provides stronger performance visibility and more reliable background processing without changing day-to-day user workflows.

- Structured request and database telemetry helps administrators identify slow pages and capacity needs
- Sensitive values are removed from exported diagnostic data
- Request-level permission reuse reduces repeated authorization work
- A unified background worker coordinates schedules, queues, and platform jobs with overlap protection
- Separate liveness and readiness checks make deployments and recovery safer
- Redis, telemetry transport, and deployment cutovers were tuned to reduce page latency and release risk

📅 July 19, 2026 · `Improvement`

---

## April 2026

### KMP 1.4.3 Hotfix Release

KMP 1.4.3 focuses on stabilizing awards workflows after 1.4.2 and adds a safer way to retire awards from new recommendations without losing history.

- Awards can now be marked inactive so they stop appearing in new recommendation forms while existing recommendations keep their recorded award
- Public award recommendation submission now works again for non-member recipients, preserves typed autocomplete selections, and shows the correct states to authorized viewers
- Recommendation grids now have stronger award-level and domain filtering with tighter permission scoping for gathering-related results
- Waiver upload pages once again load the correct production PDF and CSS assets
- Member/profile navigation avoids duplicate page loads more reliably, and permission changes invalidate cached access rules correctly

📅 April 24, 2026 · `Announcement`

## March 2026

### Mobile Login Improvements: Remember ID, Quick Login PIN, and Device Management

Mobile sign-in now supports a faster and clearer device-aware flow, while preserving account security and giving members control over where quick login is enabled.

- Added **Remember my ID** on login screens to save and prefill the member email/ID on future sign-ins
- Added optional **Quick login on this device** setup after standard email/password login, with a 4-10 digit PIN
- Quick login is now device-bound and can be used for faster sign-in when configured
- Added stronger mobile privacy handling so PIN-protected quick login can gate re-entry on device/fresh-open scenarios
- Added a **Quick login devices** tab on member profile pages so members can review enrolled quick-login devices and disable them as needed
- Device-management details include useful metadata (such as OS/browser and network/location hints) to help identify registered devices

📅 March 5, 2026 · `New Feature`

---

### Profile Photo Uploads for Member Profiles and Mobile Cards

Members can now upload and manage a profile photo that appears on their profile and mobile authorization card.

- New profile photo upload/remove flow on member profile pages (for users with partial edit access)
- Mobile card view now supports profile photo upload and full-screen zoom
- Face-photo validation checks for a single clear, front-facing face before allowing submit
- Profile photos are stored as linked documents for durable file management

📅 March 4, 2026 · `New Feature`

---

### Awards Recommendation Gathering Autocomplete Enhancements

Award recommendation editing now has improved gathering selection across edit, quick edit, and bulk edit flows.

- Added gathering autocomplete endpoints for recommendation edit and bulk edit forms
- Bulk edit "Plan to Give At" now uses autocomplete instead of a static select list
- Gathering awards tab now renders the bulk edit modal when bulk edit is permitted

📅 March 4, 2026 · `Improvement`

---

### Waiver Calendar and Upload Workflow Improvements

Waiver workflows now better reflect real-world permissions and timezone-aware event dates.

- Waiver calendar event dates now use timezone-aware date conversion
- Uploads are blocked after closure except for authorized waiver closers

📅 March 4, 2026 · `Improvement`

## February 2026

### Branch Hamlet Mode

Branches can now operate in "Hamlet" mode — a lightweight configuration where a branch has members but no officers. Instead of a full officer roster, hamlet-mode branches designate a single **Point of Contact** selected from members with active membership.

- New "Can Have Officers" toggle on branch settings (defaults to on for existing branches)
- When officers are disabled, the Officers tab is automatically hidden from the branch view
- New "Point of Contact" field with member autocomplete search for selecting a contact
- Contact information is visible only to logged-in users — it is never exposed through the public API
- Existing branches are unaffected; hamlet mode is opt-in per branch

📅 February 12, 2026 · `New Feature`

---

### Children Tab for Parent Accounts

Parents and guardians can now see and manage their linked minor accounts directly from their member profile. A new "Children" tab appears automatically when minor accounts are linked, giving parents a clear overview of their children's membership status.

- View all linked children with their SCA name, age, and current membership status
- Navigate to a child's full profile with one click
- Minor registration notifies the Kingdom Secretary for verification and parent linking
- Minors are automatically transitioned to adult status when they turn 18, and the parent link is removed

📅 February 12, 2026 · `New Feature`

---

### iCalendar Subscription Feeds

KMP now offers iCalendar subscription feeds so members can subscribe to gathering calendars directly in Google Calendar, Apple Calendar, Outlook, and other calendar apps. The feed updates automatically — no manual downloads needed.

- Public `/gatherings/feed` endpoint returning RFC 5545 multi-event VCALENDAR
- No authentication required — shareable subscribe URL
- Accepts the same `filter[column][]` params as the calendar grid
- Includes gatherings from 30 days ago onward, including cancelled ones (marked with `STATUS:CANCELLED`)
- Only public-safe data (name, dates, location, description)
- 6-hour refresh interval hint for calendar clients
- Subscribe button in the calendar toolbar with copy-to-clipboard URL
- Calendar display name reflects active filters
- Full OpenAPI spec for the feed endpoint

📅 February 6, 2026 · `New Feature`

---

### iCalendar Feed Uses Grid Filters

The iCalendar (.ics) subscription feed now accepts the same `filter[column][]` query parameters as the calendar grid, so the subscribe URL always matches the user's active filters — including multiple branches, gathering types, and activity filters.

- Feed URL uses `filter[branch_id][]=...&filter[gathering_type_id][]=...` format (same as the calendar grid)
- Subscribe link updates dynamically as filters are added or removed
- VEVENT UIDs use `gathering-{public_id}@host` for stable identifiers
- Branch filter across all gathering grids now uses `public_id` instead of internal database ID

📅 February 6, 2026 · `Improvement`

---

### Mobile Login Redirect

Mobile phone users are now automatically redirected to their auth card after logging in, providing a more streamlined mobile experience. Tablets continue to use the standard profile view.

- Detects mobile phones via `StaticHelpers::isMobilePhone()` (excludes tablets)
- Redirects phone users to `viewMobileCard` instead of profile
- Sets session `viewMode` to `mobile` for consistency
- Login page is now mobile-friendly with responsive CSS and touch-friendly inputs

📅 February 6, 2026 · `Improvement`

---

### Improved Cancelled Event Visibility

Cancelled gatherings are now much easier to spot in the mobile calendar and My RSVPs views, reducing confusion about event status.

- Prominent CANCELLED banner on cancelled event cards
- Red border and adjusted opacity for cancelled events
- Gathering type badge moved above the event title to prevent layout issues
- Check-circle icon only shown for non-cancelled events

📅 February 6, 2026 · `Improvement`

---

### Security Fix: fast-xml-parser

Resolved a denial-of-service vulnerability (GHSA-37qj-frw5-hhjh) in the transitive dependency `fast-xml-parser` by pinning it to ≥ 5.3.4.

- npm override added to force `fast-xml-parser` ≥ 5.3.4
- Fixes RangeError DoS via numeric entities

📅 February 6, 2026 · `Security`

---

### Bug Fixes and Code Quality

Several bug fixes and security hardening changes based on code review feedback.

- Fix XSS vulnerability in ServicePrincipals view (added `h()` escaping)
- Fix `toString()` fatal error in MembersController (use `(string)` cast)
- Prevent fatal redeclaration of `addOptions()` in assignModal template
- Replace deprecated `document.execCommand('copy')` with Clipboard API
- Validate CIDR bits range (0–32) and reject IPv6/invalid IPs in ServicePrincipal
- Add null guards on authorization service in API auth methods
- Handle token save failure in ServicePrincipalsController
- Merge OpenAPI paths at HTTP-method level instead of overwriting

📅 February 6, 2026 · `Bug Fix`

---

### Member Warrantable Status Sync Command

New CLI command to automatically review and correct stale `warrantable` flags on member records — typically caused by expired memberships. Designed to run as a nightly cron job.

- Command: `bin/cake sync_member_warrantable_statuses`
- Scans members modified in the last 24 hours and those still marked warrantable with expired membership
- Supports `--dry-run` / `-d` flag to preview changes without saving
- Reports summary of scanned, changed, and errored records
- Example cron: `1 0 * * * ... runCakeCommand.sh --workdir /path/to/app sync_member_warrantable_statuses`

📅 February 6, 2026 · `New Feature`

---

### REST API with Service Principal Authentication

A new REST API layer enables external systems to integrate with KMP. Authenticated via service principal tokens, the API returns JSON responses with a consistent envelope format. Interactive documentation is available via Swagger UI.

- Service principal authentication (Bearer token, X-API-Key header, or query param)
- Public branch endpoints (no auth required) with parent IDs for tree reconstruction
- Officers plugin API: roster, offices, and departments
- Activities plugin API: member authorization lookup by membership#, SCA name, or email
- Swagger UI at `/api-docs/` with auto-merged plugin spec fragments
- Proper JSON error responses for all API endpoints

📅 February 6, 2026 · `New Feature`

---

### Branch Public IDs

Branches now use public IDs (8-character alphanumeric) in all URLs and API responses, replacing internal database IDs. This improves security and provides stable external references.

- Public IDs generated for all existing and new branches
- All web UI links updated to use public_id
- API responses expose public_id as the branch identifier
- Grid navigation uses public_id for branch views

📅 February 6, 2026 · `Security`

---

### Modular OpenAPI Documentation System

Plugins can now publish their own OpenAPI spec fragments that are automatically merged into a combined API specification. No changes to the core app needed when adding plugin APIs.

- Base spec at `webroot/api-docs/openapi.yaml` for core endpoints
- Plugin fragments at `plugins/{Name}/config/openapi.yaml`
- Automatic discovery and deep merge of tags, paths, and schemas
- Served at `/api-docs/openapi.json` for Swagger UI consumption

📅 February 6, 2026 · `New Feature`

---

### Plugin Data Injection for API Responses

New ApiDataRegistry allows plugins to enrich API responses from other controllers — the API equivalent of ViewCellRegistry. Plugins register providers that inject data into detail endpoints.

- Officers plugin injects current officers into branch API view
- Route-based matching ensures providers only run for relevant endpoints
- Extensible pattern for future plugin API integrations

📅 February 6, 2026 · `New Feature`

---

### Comprehensive Documentation Updates

Developer and feature documentation updated across the board to reflect recent changes including API development patterns, waiver workflow features, and gathering management.

- New API development guide (creating endpoints, OpenAPI docs, data injection)
- Complete REST API endpoint reference
- Updated waivers docs: exemptions, closure workflow, PDF download, cancel impact
- Updated gatherings docs: cancel/restore, steward editing permissions
- 44 pre-existing test failures fixed across the test suite

📅 February 6, 2026 · `Documentation`

---

### Mobile Experience Redesign

The mobile experience has been completely redesigned with a fresh new look and improved navigation.

- New Calendar page with weekly event list view
- New My RSVPs page showing your upcoming events
- Type and activity filtering for finding events
- View Details and Edit RSVP buttons on event cards
- Offline support for My RSVPs with cached data
- Visual indicators when working offline

📅 February 2, 2026 · `New Feature`

---

### Enhanced Document Upload Support

Upload images or PDFs directly as waivers - they're automatically converted to a single PDF. New PDF processing services provide better validation and handling of uploaded documents.

- Upload PDF, JPEG, PNG, GIF, BMP, and WEBP images as waivers
- Automatic image-to-PDF conversion with proper page sizing
- PDF validation with page counting and size limits
- Improved waiver upload wizard interface
- PDF merging capabilities for multi-page documents

📅 February 2, 2026 · `Improvement`

---

## January 2026

### Gathering Cancellation Management

Cancel and restore gatherings with clear visual indicators across public views and calendars. Cancelled gatherings remain in the system for record-keeping but are clearly marked.

- Cancel gatherings while preserving history
- Restore previously cancelled gatherings
- Visual cancelled indicators on public and calendar views
- Filtering support for cancelled status

📅 January 31, 2026 · `New Feature`

---

### Branch Tree View for All Users

All authenticated members can now view the branch hierarchy with an improved tree-aware display. Branches are accessible to everyone for better organizational visibility.

- Tree-aware branch grid rendering
- Branches visible to all authenticated users
- Enhanced branch hierarchy navigation
- Added Branches to main navigation

📅 January 31, 2026 · `Improvement`

---

### Steward Edit Permissions for Gatherings

Gathering stewards can now edit the gatherings they manage. Branch selection is locked appropriately based on user permissions.

- Stewards have edit access to their gatherings
- Branch selection locked based on permissions
- Improved gathering management for event organizers

📅 January 31, 2026 · `Improvement`

---

### Waiver Ready-to-Close Status

Waiver managers can now mark gatherings as "ready to close" for the waiver secretary, streamlining the waiver closure workflow.

- Flag gatherings as ready for waiver closure
- Waiver secretary dashboard improvements
- Better waiver lifecycle tracking
- Streamlined closure workflow

📅 January 31, 2026 · `New Feature`

---

### Bulk Selection for Grid Views

Select multiple items at once in grid views for more efficient batch operations.

- Bulk selection functionality in data grids
- Works with related controllers
- Streamlined batch workflows

📅 January 24, 2026 · `Improvement`

---

### Mobile Card Token Generation

Mobile card tokens are now automatically generated when members log in if one doesn't exist, ensuring seamless mobile card access.

- Automatic token generation on login
- No manual intervention required
- Improved mobile card reliability

📅 January 16, 2026 · `Improvement`

---

### Configurable Calendar Week Start

The gatherings calendar now supports configurable week start day for different regional preferences.

- Configure which day the calendar week starts
- Better regional customization
- Consistent calendar display

📅 January 17, 2026 · `Improvement`

---

### Enhanced Gathering Timezone Handling

Improved timezone handling for multi-day gatherings ensures dates display correctly across calendar views and public pages.

- Better multi-day gathering detection
- Defensive timezone conversion fallbacks
- Consistent date display across views
- Improved calendar date accuracy

📅 January 16, 2026 · `Improvement`

---

### Officer Synchronization

New sync functionality for officers allows bulk synchronization of officer records with authorization checks.

- Sync officers across branches
- Updated authorization controls
- Better data consistency

📅 January 15, 2026 · `New Feature`

---

### Gathering Waiver Closure

Close gathering waivers when events are complete, with download authorization controls for completed waiver records.

- Close waivers for completed gatherings
- Download authorization for gathering waivers
- Improved waiver lifecycle management

📅 January 14, 2026 · `New Feature`

---

### Permission Import Tool

Bulk import and update authorization policies with a new import wizard. Preview changes before applying them and get confirmation of what will be modified.

- Upload policy configuration files
- Preview changes before applying
- Confirmation workflow for bulk updates
- Detailed change summary

📅 December 31, 2025 · `New Feature`

---

### Waiver Management Improvements

Streamlined waiver management interface with simplified displays and improved wizard steps for gathering waivers.

- Simplified gathering waivers display
- Improved wizard step navigation
- Better error handling for PDF conversions
- Enhanced preview generation

📅 December 21, 2025 · `Improvement`

---

### Enhanced Data Grid Filtering

New filtering options for data grids including "is populated" filter type for finding records with or without specific data.

- "Is populated" filter for checking field presence
- Improved dropdown filter structure
- Better grid column definitions for Offices
- Grid columns for Gathering Waivers

📅 December 14, 2025 · `Improvement`

---

### Office Reporting Structure

Comprehensive documentation and improvements for office reporting hierarchies and organizational structure.

- Office reporting structure documentation
- Improved office management views
- Better hierarchy visualization

📅 December 13, 2025 · `Improvement`

---

### Member Privacy Controls

Enhanced privacy settings give members and administrators more control over who can see personal information (PII).

- Configure visibility for sensitive member fields
- Permission-based PII access controls
- Audit logging for data access
- Compliance with privacy requirements

📅 December 6, 2025 · `Security`

---

### Super User Impersonation Mode

Administrators can now impersonate other users for troubleshooting and support purposes, with full audit logging of all actions taken.

- Impersonate any user account
- Full audit trail of impersonation sessions
- All actions logged with impersonator identity
- Easy exit from impersonation mode

📅 December 5, 2025 · `Security`

---

### Youth Age-Up Automation

Automated system for transitioning youth members to adult status when they reach the appropriate age.

- Automatic age calculation and status updates
- Cron job for scheduled processing
- Documentation for youth transitions
- Configurable age thresholds

📅 December 5, 2025 · `New Feature`

---

### Active Window Status Synchronization

Automated synchronization of active window statuses across the system with scheduled cron job support.

- Automated status synchronization
- Cron script for scheduled runs
- Improved data consistency
- Comprehensive documentation

📅 December 5, 2025 · `Improvement`

---

### Gatherings Calendar Enhancement

Improved calendar functionality for gatherings with better date handling and grid displays.

- Enhanced calendar views
- Improved Dataverse Grid integration
- Better date and time handling
- Performance optimizations

📅 December 5, 2025 · `Improvement`

---

### Code Editor for Settings

New YAML and JSON code editor with real-time validation for editing complex configuration settings.

- Syntax highlighting for YAML and JSON
- Real-time validation with error messages
- Improved indentation handling
- Better timezone notice rendering

📅 December 1, 2025 · `New Feature`

---

### Waiver Exemption System

New system for managing waiver exemptions, allowing certain members to be exempt from specific waiver requirements.

- Create and manage waiver exemptions
- Track exemption reasons and approvals
- Integration with gathering registration
- Audit logging for exemptions

📅 November 6, 2025 · `New Feature`

---

### Authorization Request Retraction

Members can now retract pending authorization requests, with automatic notification to approvers.

- Retract pending authorization requests
- Automatic approver notifications
- Clear status tracking
- Improved request workflow

📅 November 6, 2025 · `New Feature`

---

### Comprehensive Timezone Support

Application-wide timezone improvements ensure dates and times display correctly based on gathering locations and user preferences.

- Timezone-aware date displays
- Gathering-specific timezone handling
- Improved calendar date comparisons
- User timezone preferences

📅 November 5, 2025 · `Improvement`

---

### Public ID System

Enhanced security and privacy with new public ID system for sharing gathering information without exposing internal identifiers.

- Public IDs for gatherings
- Secure sharing links
- Privacy-focused design
- Integration with waiver lookups

📅 November 3, 2025 · `Security`

---

### Gathering Public Landing Page

Beautiful new medieval-themed public landing page for gatherings with comprehensive event information.

- Medieval aesthetic design
- Detailed event information display
- Public content sections
- Mobile-responsive layout

📅 November 4, 2025 · `New Feature`

---

### Template Activities for Gatherings

Define template activities for gathering types that automatically populate when creating new gatherings.

- Template activities per gathering type
- Non-removable required activities
- Automatic population on creation
- Flexible activity management

📅 November 2, 2025 · `New Feature`

---

### Gathering Calendar Views

New calendar interface for viewing gatherings with month, week, and list view options.

- Month view calendar display
- Week view for detailed planning
- List view for quick scanning
- Calendar download feature

📅 October 30, 2025 · `New Feature`

---

### Email Template Management

Comprehensive email template management system for customizing system-generated emails.

- View and edit email templates
- Template variable documentation
- Preview before saving
- Gathering staff management integration

📅 October 30, 2025 · `New Feature`

---

### Mobile Waiver Upload Wizard

New mobile-friendly wizard for uploading waivers at gatherings with step-by-step guidance.

- Mobile-optimized interface
- Multi-step upload process
- Selection interface for waiver types
- Progress tracking

📅 October 28, 2025 · `New Feature`

---

### Gathering Attendance Management

Full-featured attendance tracking and management for gatherings with modal interfaces.

- Attendance check-in modals
- Member search and selection
- Attendance reports
- Integration with waiver tracking

📅 October 28, 2025 · `New Feature`

---

### Mobile Card Menu System

Enhanced mobile card interface with improved menu navigation and functionality.

- Redesigned menu system
- Better mobile responsiveness
- View mode switching
- Offline state management

📅 October 28, 2025 · `Improvement`

---

### Tab Ordering System

CSS-based tab ordering system allowing flexible arrangement of tabs across the application.

- Configurable tab order
- Plugin tab integration
- Consistent tab behavior
- JavaScript enhancements

📅 October 25, 2025 · `Improvement`

---

### Google Maps Integration

Gathering locations now integrate with Google Maps for easy navigation and location sharing.

- Google Maps embed for locations
- One-click navigation
- Address display improvements
- Copy address to clipboard

📅 October 24, 2025 · `New Feature`

---

### File Size Validation

Upload validation now includes file size limits with clear user feedback.

- Configurable size limits
- Clear error messages
- Client-side validation
- Comprehensive documentation

📅 October 24, 2025 · `Improvement`

---

### Waiver Upload Wizard

Multi-step wizard for uploading and managing waivers with guided process.

- Step-by-step upload process
- Activity and waiver type selection
- Image to PDF conversion
- Change waiver type functionality

📅 October 24, 2025 · `New Feature`

---

### Gathering Waiver Tracking System

Complete system for tracking waivers associated with gatherings and activities.

- Track waiver requirements per gathering
- Monitor waiver completion status
- User flow diagrams
- Waiver aggregation displays

📅 October 19, 2025 · `New Feature`

---

### Gathering System (Renamed from Events)

Events have been renamed to "Gatherings" throughout the application for clarity and consistency with organizational terminology.

- Consistent naming across UI
- Updated documentation
- Improved gathering management
- Better activity integration

📅 October 19, 2025 · `Announcement`

---

### Officer Reporting Structure

Improved officer management with better reporting structure visualization and branch assignment checks.

- Reporting hierarchy views
- Branch compatibility checks
- Improved officer displays
- Structure documentation

📅 October 8, 2025 · `Improvement`

---

### Events Plugin Foundation

New Events plugin providing the foundation for event and gathering management.

- Basic CRUD functionality
- Integration with core system
- Extensible plugin architecture
- Test coverage

📅 October 7, 2025 · `New Feature`

---

### Membership Card Upload

Members can now upload images of their membership cards for verification purposes.

- Image upload interface
- Verification workflow
- Pending verifications queue
- Status display improvements

📅 August 27, 2025 · `New Feature`

---

### Password Security Enhancement

Improved security with automatic reset of failed login attempts when passwords are changed or reset.

- Failed attempt counter reset
- Better security messaging
- Improved login flow
- Account protection

📅 August 14, 2025 · `Security`

---

### Action Items Plugin

New plugin for tracking action items and tasks within the organization.

- Action item creation and tracking
- Navigation integration
- Status management
- Assignment capabilities

📅 July 22, 2025 · `New Feature`

---

### RBAC Security Architecture

Comprehensive Role-Based Access Control documentation and architecture improvements.

- Detailed security documentation
- Architecture diagrams
- Best practices guide
- Implementation patterns

📅 July 17, 2025 · `Security`

---

### Award Recommendations Improvements

Enhanced recommendations system with better filtering and member visibility controls.

- Improved recommendation filtering
- Member-specific views
- Better authorization handling
- Submitted-by tracking

📅 July 14, 2025 · `Improvement`

---

### Email Queue Enhancement

Improved email processing with conditional queue handling and better job management.

- Conditional email processing
- Job creation improvements
- Queue management enhancements
- Better error handling

📅 July 9, 2025 · `Improvement`

---

### Member Officers Display

View officers associated with a member with pagination and proper authorization checks.

- Officers tab on member profile
- Pagination support
- Authorization integration
- Clear officer listings

📅 June 22, 2025 · `New Feature`

---

### Warrant Periods Management

Enhanced warrant period management with improved seeding and initialization.

- Warrant period seeding
- Better initialization logic
- Improved period tracking
- Documentation updates

📅 May 31, 2025 · `Improvement`

---

### GUI Testing Infrastructure

Playwright-based GUI testing setup with Docker support for automated testing.

- Playwright BDD tests
- Docker integration
- User authentication tests
- Test infrastructure

📅 May 30, 2025 · `Improvement`

---

### View Cell Architecture

New ViewCellRegistry system for organizing and managing view components across plugins.

- Centralized cell registration
- Plugin view cell providers
- Better component organization
- Cleaner template code

📅 May 28, 2025 · `Improvement`

---

### Application Security Audit

Security improvements with application-level checking and remediation capabilities.

- Security scanning
- Vulnerability remediation
- Improved access controls
- Security documentation

📅 May 23, 2025 · `Security`

---

### CSV Export Functionality

Export data to CSV format from various screens including Roles and Warrants.

- CSV download buttons
- Configurable exports
- Multiple format support
- Integrated export service

📅 May 2, 2025 · `New Feature`

---

### Recommendations CSV Export

Export award recommendations to CSV for external processing and reporting.

- One-click CSV export
- Filtered exports
- Format options
- Download integration

📅 May 3, 2025 · `New Feature`

---

### Select All for Checkboxes

Bulk selection capability for checkbox lists throughout the application.

- Select all buttons
- Batch operations
- Improved efficiency
- Consistent behavior

📅 April 24, 2025 · `Improvement`

---

### Officers Plugin Refactoring

Major improvements to the Officers plugin with better permission handling and reporting.

- Improved permission checks
- Enhanced reporting structure
- Better display templates
- Batch processing support

📅 April 21, 2025 · `Improvement`

---

### Documentation Portal

Comprehensive documentation system with Jekyll-based site and Mermaid diagram support.

- Documentation website
- Mermaid diagram integration
- Plugin documentation
- Architecture guides

📅 April 11, 2025 · `Announcement`

---

### Permissions Matrix

Visual permissions matrix for managing role permissions with AJAX updates.

- Interactive matrix view
- Batch permission updates
- Real-time UI updates
- Select all functionality

📅 April 10, 2025 · `New Feature`

---

### Policy-Level Permissions

Enhanced permissions system with policy-level tracking and scope management.

- Scoped role assignments
- Policy permission tracking
- UI components for management
- Database support

📅 March 28, 2025 · `New Feature`

---

### Warrant System Foundation

Complete warrant management system for tracking officer warrants, approvals, and expirations.

- Warrant creation and approval workflow
- Roster generation for batch warrants
- Warrant requirement integration with security
- Automatic expiration tracking
- Warrant release notifications

📅 January 1, 2025 · `New Feature`

---

### Office Hierarchy Refactoring

Major refactoring of office structure to support deputies, direct reports, and complex organizational hierarchies.

- Deputies can be direct reports
- Recursive deputy lookup
- Better office creation validation
- Improved hierarchy visualization

📅 January 2, 2025 · `Improvement`

---

### Email Queuing System

Background email processing with queue management for improved reliability and performance.

- Queue-based email sending
- Background cron processing
- Dev container queue support
- Queue debugging tools

📅 January 29, 2025 · `New Feature`

---

### Unwarranted Officers Report

New report for tracking officers who need warrants issued.

- View unwarranted officers
- Filter by branch and department
- Moved to Reports navigation
- Quick warrant action links

📅 January 24, 2025 · `New Feature`

---

### External Authorization API

New API endpoint for external systems (like Gulf Wars) to query member authorizations.

- REST API for authorization lookups
- Status and expiration filters
- Secure access controls
- Integration documentation

📅 February 23, 2025 · `New Feature`

---

### Branch Officers Turbo Frames

Improved branch officer displays using Turbo Frames for faster page loads and better interactivity.

- Paginated officer loading
- Search bar for officers
- Turbo Frame integration
- Better performance

📅 January 21, 2025 · `Improvement`

---

### Service Results Pattern

Refactored service layer to return detailed ServiceResult objects instead of simple true/false values.

- Detailed error information
- Success/failure context
- Better error handling in controllers
- Improved debugging

📅 December 25, 2024 · `Improvement`

---

### Roster Approval Workflow

Complete workflow for approving or declining warrant rosters with batch operations.

- Approve/decline individual warrants
- Batch roster actions
- Non-destructive cancellation
- Approval notifications

📅 December 30, 2024 · `New Feature`

---

### Award Events Filtering

Improved filtering for award events to show only relevant events and hide closed ones.

- Filter out closed events
- Default sort by start date
- Block declined recommendations from Crowns
- Better event selection

📅 January 1, 2025 · `Improvement`

---

### Bulk Recommendation State Transitions

Process multiple award recommendations at once with bulk state and status changes.

- Bulk edit modal interface
- Multi-select recommendations
- Batch status updates
- Streamlined workflow

📅 December 6, 2024 · `New Feature`

---

### Session Extension Alert

Interactive alert warns users before session timeout and allows one-click session extension.

- 5-minute warning before timeout
- AJAX session extension
- Non-intrusive notification
- Stimulus controller implementation

📅 October 16, 2024 · `Improvement`

---

### Special Character Handling

Improved handling of special characters like Þ (Thorn) throughout the application.

- Member search handles Þ
- Authorization queues support special characters
- Autocomplete recognizes Þ as "th"
- Better Unicode support

📅 October 14-16, 2024 · `Improvement`

---

### Duplicate Authorization Prevention

System now prevents members from submitting duplicate authorization requests.

- Check for existing requests
- Clear error messaging
- Prevents accidental duplicates
- Improved request workflow

📅 October 14, 2024 · `Improvement`

---

### Title, Pronouns, and Pronunciation Fields

New member profile fields for personal preferences and proper addressing.

- Title field (Lord, Lady, etc.)
- Pronouns field
- Pronunciation guide
- Displayed on cards and exports

📅 September 21, 2024 · `New Feature`

---

### Award Recommendations Major Rewrite

Complete overhaul of the Awards functionality for better configurability and maintainability.

- More configurable award types
- DRY code principles
- Better specialization handling
- Improved recommendation workflow

📅 October 29, 2024 · `Improvement`

---

### iOS 18 Offline Mode Compatibility

Fixed Progressive Web App compatibility issues with iOS 18's offline mode changes.

- Service worker fixes
- Better offline handling
- iOS Safari compatibility
- PWA manifest updates

📅 September 21, 2024 · `Bug Fix`

---

### Person to Notify Field

Award recommendations can now specify who should be notified when the award is given.

- New field on recommendations
- Included in exports
- Better communication workflow
- Integration with notifications

📅 September 12, 2024 · `New Feature`

---

### Recommendations Permission Separation

Separated viewing recommendations from creating recommendations for better access control.

- View-only permission option
- Create permission separate
- Better role granularity
- Improved security

📅 September 9, 2024 · `Security`

---

### Award Processing Reports

New reports for tracking awards through the processing pipeline.

- "To Be Processed" report
- "To Be Scheduled" report
- "To Be Given" report
- Export capabilities

📅 August 28, 2024 · `New Feature`

---

### Branch Links System

Branches can now have associated links for external resources and websites.

- Add multiple links per branch
- URL validation
- Display on branch pages
- Useful for kingdom websites

📅 August 13, 2024 · `New Feature`

---

### Stimulus.js Migration

Major frontend refactoring from jQuery to Stimulus.js for better maintainability.

- Removed jQuery dependency
- Modern JavaScript patterns
- Better code organization
- Improved testability

📅 July 27 - August 4, 2024 · `Improvement`

---

### Password Security Pattern

Implemented password complexity requirements and security patterns.

- Password strength validation
- Clear security messaging
- Better account protection
- Compliance with best practices

📅 July 23, 2024 · `Security`

---

### Modal Edit for Award Recommendations

Quick edit capability for award recommendations directly from index and board views.

- Modal popup editor
- Quick status changes
- Inline editing
- Improved workflow efficiency

📅 July 20, 2024 · `Improvement`

---

### Kanban Board for Awards

Visual kanban board interface for managing award recommendations through workflow stages.

- Drag-and-drop interface
- Status columns
- Quick actions
- Visual workflow management

📅 July 12, 2024 · `New Feature`

---

### Feature Flags System

Consistent feature flag implementation for enabling/disabling plugins and features.

- Per-plugin feature flags
- Configuration-based toggles
- Clean enable/disable logic
- Better deployment control

📅 July 11, 2024 · `Improvement`

---

### Member-Editable Additional Information

Members can now edit certain additional information fields themselves.

- Configurable editable fields
- Self-service updates
- Admin-controlled permissions
- Better data accuracy

📅 July 9, 2024 · `New Feature`

---

### View Your Submitted Awards

Members can view award recommendations they have submitted.

- Submitted awards tab
- View recommendations about you
- Better transparency
- Improved user experience

📅 July 9, 2024 · `New Feature`

---

### Email Debugging with Mailpit

Local development email testing using Mailpit for debugging email flows.

- Local SMTP capture
- Email preview interface
- Debug email templates
- Improved developer experience

📅 July 7, 2024 · `Improvement`

---

### Back Button Navigation Fix

Fixed browser back button behavior when using subdomains and AJAX navigation.

- Server-side history management
- Better state handling
- Cleaner navigation
- Improved user experience

📅 July 4-7, 2024 · `Bug Fix`

---

### Member Search Enhancement

Added search functionality to the members index for easier member lookup.

- Search input on members list
- Real-time filtering
- Multiple field search
- Improved performance

📅 May 2024 · `Improvement`

---

### Password Reset Flow

Complete password reset functionality with email integration.

- Reset request workflow
- Email notifications
- Secure token handling
- User-friendly process

📅 May 2024 · `New Feature`

---

### Multi-Step Approval Workflow

Support for authorization requests requiring multiple approvals before completion.

- Configurable approval counts
- Approval tracking
- Notification system
- Workflow visualization

📅 May 2024 · `New Feature`

---

### Member Registration Verification

Workflow for verifying newly registered users' memberships.

- Verification queue
- Admin review interface
- Status tracking
- Email notifications

📅 June 2024 · `New Feature`

---

### Mobile Member Cards

Progressive web app support for member cards on mobile devices.

- Mobile card interface
- PWA manifest support
- Offline-capable design
- QR code integration

📅 June 2024 · `New Feature`

---

### Officers Plugin

New plugin for managing organizational officers and their assignments.

- Officer CRUD operations
- Reporting structure
- Deputy management
- Term tracking

📅 June 2024 · `New Feature`

---

### Activities Plugin

Converted activities management into a standalone plugin for better organization.

- Independent plugin structure
- Activity management
- Integration with core
- Improved maintainability

📅 June 2024 · `Improvement`

---

### Reports System

Comprehensive reporting functionality with feature parity to legacy system.

- Multiple report types
- PDF generation
- Warrant reports
- Activity reports

📅 June 2024 · `New Feature`

---

### Asset Compilation Pipeline

Modern JavaScript and CSS build pipeline with webpack integration.

- JS/CSS compilation
- Asset versioning
- Lazy loading
- Build automation

📅 June 2024 · `Improvement`

---

### Tab Memory

Persistent tab selection memory so users return to their last viewed tab.

- Remember selected tabs
- Per-page memory
- Session persistence
- Better navigation

📅 June 2024 · `Improvement`

---

### Active Window Behavior

Database behavior for tracking active windows on records with start and end dates.

- Automatic status tracking
- Date-based activation
- Consistent behavior
- Multiple table support

📅 June 2024 · `New Feature`

---

### Initial Release

First production release of the Kingdom Management Portal with core functionality.

- Member management
- Role-based permissions
- Branch hierarchy
- Authorization workflows
- Award tracking
- Warrant management

📅 May 2024 · `Announcement`

---

*For technical details and complete commit history, see the [GitHub repository](https://github.com/Ansteorra/KMP).*
