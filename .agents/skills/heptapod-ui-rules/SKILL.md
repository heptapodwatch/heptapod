---
name: heptapod-ui-rules
description: Build or review Heptapod pages with the shared container, header, form, navigation, and list rules. Load before changing any UI pattern.
---

# Heptapod UI rules

Keep this skill high-level: state the rule and name the component; details live in the code. The shell, the shared components and the guards already decide layout and component choice; this skill holds only product wording, judgement calls and decision guides between valid components.

Reuse shared components; never invent per-page layout variants. A new pattern goes into this skill first, as one short rule. All copy goes through `lang/en/*.json` and `lang/de/*.json`; German uses formal "Sie", button labels stay infinitives.

## Enforced by code

The guards reject specific source patterns, not every equivalent; a passing guard is not a review. Read the rule and its named exceptions in the guard itself: `scripts/check-ui-primitives.php` (it runs `check-page-headers.mjs` and `check-form-selects.mjs`), `scripts/check-translations.php`, `tests/Arch/ListPagingTest.php`, and the `Button`/`Badge` types.

## Copy

One word per concept, in EN and DE (the glossary). State words (badges, filters, mail subject tags, counts) use the glossary word exactly; prose may inflect it.

| Concept | EN | DE |
|---|---|---|
| Uptime outage (state) | Down | Ausgefallen (noun: Ausfall) |
| Uptime OK (state) | Up | Erreichbar |
| Check result failed | Failed | Fehlgeschlagen |
| Failure (notification category) | Failure / failures | Fehlgeschlagen / fehlgeschlagene Prüfungen |
| Recovery alert | Recovery / Recovered | Entwarnung; "Behoben" only for a resolved incident |
| We could not check | Check error | Prüffehler |
| Warning | Warning | Warnung |
| Uptime | Uptime | Erreichbarkeit |
| Incident | Incident | Störung |
| Check | Check | Prüfung |
| Owner (role) | Owner | Inhaber |
| Backup | Backup | Sicherung |
| Queue worker | Worker | Hintergrundprozess |
| Coding agent | Coding agent | KI-Agent |
| Run one / all checks | Run check / Run all checks | Prüfung starten / Alle Prüfungen starten |
| Open a record | Open incident / Open check | Störung öffnen / Prüfung öffnen |
| Refresh | Refresh | Aktualisieren |
| System health | System health | Systemzustand |
| Routing | Routing | Routing (never "Weiterleitung", that is an HTTP redirect) |
| A paused site (sites only) | Paused / Pause site | Pausiert / Website pausieren |
| Alerts silenced, check keeps running | Snooze / Snoozed until … / End snooze | Stummschalten / Stummgeschaltet bis … / Stummschaltung beenden |
| A turned-off check | Turned off / Off / Turn check off / Turn on | Ausgeschaltet / Aus / Prüfung ausschalten / Einschalten |

- Never call a non-uptime failure "Down", and never call a check "paused". A technical endpoint that cannot be reached ("Health endpoint unreachable") is not the Down state.
- A page, section or sheet description is one sentence. More goes into the `detail` tooltip. A tooltip holds background only: the next step, the recovery, a required choice and the consequence of an action stay in the visible sentence.
- Prose about people is gender-neutral; role names appear only as labels or as "die Rolle Inhaber".
- No developer jargon in visible copy: show the human name and put the technical name (API scope, queue) in the tooltip. Never ask the user to type UTC.
- Every non-OK result has a specific headline with the concrete reason and numbers, worded from structured evidence through lang keys. No raw keys or empty placeholders.
- Every error or refusal says what happened and what to do or when to retry.
- Overflow reads "Show all N" or, in prose, "and N more".
- Copy that names a nav destination uses its nav label ("Systemzustand öffnen").

## Content width

Inside the page, everything lays out by the room it has, never by the window: the sidebar, the rail, a card, a sheet and a dialog all change that room. `PageContainer`, the rail's page column, `SheetContent` and `DialogContent` are the one `content` container: switch with `@…/content:` variants, a list with its own container. Prefer a container query, even with two copies of the markup (a `display:none` copy is outside the accessibility tree and the tab order). Measure only inside the one component whose choice depends on its content or whose controls own state and must render once: the filter bar (do its filters fit), page header and card toolbar actions (`useElementWidth`). Viewport breakpoints stay for app chrome, the size of a dialog or sheet, the phone's footer order and touch targets (`check-ui-primitives.php` names them).

## Foundation

- Geist Mono only for numbers, timestamps, URLs, IDs and evidence. Off-scale sizes round to the nearest existing size; never add a size for one page.
- Status is colour, shape and a translated word, through `StatusDot` / `StatusBadge`. The Down halo is for uptime only; system-health failures use the Check error shape. Runs never use the status marks (§ Runs).
- A snoozed check keeps its result in counts and attention; only its alerts are silenced.
- Charts show peaks, not averages that hide spikes.
- A usage share (RAM, disk) is a `ServerMeter` ink line: Failed while its alert is open, Warning while the level the alert holds is within 10 points of the threshold, neutral otherwise (never from a single sample); the threshold tick cuts the line and any non-neutral state is named in words. `ScoreRing` is for scores only.
- A newer Heptapod release shows only to Owners and Admins, on the resting mark's upper right stem (warning colour, danger for a security fix), and the mark's tooltip names it an update of Heptapod itself, never a site state.

## Tooltips

Use `TooltipHint` for a supplementary value (an exact time) and `TruncatedText` for text that may be cut off; they keep the value reachable by keyboard and screen reader. Tooltip content is never interactive.

## Dates and durations

- Lists, tables and history use `AbsoluteTime` in the viewer’s time zone, with one precision per list (including range endpoints); show seconds only where they distinguish events. Reserve `MonitoringTime` for status statements, with the exact instant in its tooltip.
- Table cells use `compactDuration`, so a German duration never widens a column.
- Weeks start on Monday.

## Pages

Every primary view answers one question; ordering, density and liveness follow from it.

| View | Question |
|---|---|
| Status | Does anything need me? |
| Sites | What do I watch, and how is each site? |
| Site | Is this site OK? |
| Check detail | What does this check see now, and what can I do about it? Its incident block: everything about one episode. |
| Incidents | What broke (a site check, a server, Heptapod itself), when, for how long, is it still going? |
| System health | Is Heptapod itself OK? |
| Runs | What is the system doing right now? |

- Live updates hold foreign structural changes behind "N new changes" while the user reads, or has a listbox, menu or dialog open; a closed control that only keeps focus does not hold them. The user's own action shows at once. The site page applies changes in place; the Runs board applies them live except while the user reads its history or has a menu open.
- The PageHeader description is one useful line, not boilerplate. Client and site context is plain text above the title; status and facts never repeat the title.
- Header actions are one cluster, always in this order: the one primary action · the gear (if any) · More (or, without a primary, the secondary buttons). A check also has Snooze, as a visible button before the primary: Snooze · Run check · gear · More. Never a lone More menu without a primary. Settings never sit in More.

### Status

Status answers "does anything need me?" for everything Heptapod watches: one box per kind (Sites, Servers, System) with a state ring, a sentence and one meta line, then one list per kind that holds only what needs attention; a kind with nothing to report takes one quiet line. A site's Why is one line: the headline of the first check under its site page's Needs attention, that check's name unless the headline names it, and since when. Warnings about monitoring or alerting itself (no alert route, nothing checked, a channel that needs attention, a stopped dispatcher) are notices on Status, each shown once. Sites is the inventory: a plain header and every site.

## Forms

- `SchemaFields` derives full-width lists and URLs, monospace URL entry, and syntax hints from field kinds and validation rules. Long check settings sheets declare groups in schema presentation and render them with `FormSection`.
- One page, one form, one bar. Every inline field on a page is a draft of that page's one form, saved through `FormActions`. No per-section or per-card Save, no inline edit that applies at once, never a second bar (move the second form into a sheet). Read-only controls are not drafts: a read-only step (Oh Dear import's Show plan) acts at once and saves nothing. A page that works only through sheets and dialogs has no bar.
- Everything outside the form is a button that names its effect: "Change…" opens a SheetForm, delete opens a ConfirmDialog, one-shot actions act at once.
- A setting that is edited in a sheet shows as one sentence with a Change… button (`SettingSummary`); someone who may not change it sees the sentence without the button.
- Choice controls, by case:
  - 2–4 fixed options: `RadioGroup`;
  - consequence-led options, or 5–8 stored options with descriptions: `RadioCards`;
  - 5–7 fixed options without descriptions, and fixed query or preview choices: `Select`;
  - data (sites, clients, tags, members, timezones, checks) or more than 7 fixed options, previews included: the `Combobox` family;
  - up to four fixed multi-choices: checkboxes.
- `CheckIntervalField` uses a bounded Select of schema-declared intervals and reveals the number and unit only for Custom.
- Language choice uses `LanguageSelect`.
- A short list of user-entered rows is `ReplicatorField`, never a comma-separated text field.
- Creating a related record from inside a flow opens a SheetForm and then selects the new record; the flow is never left.
- `FormSection` `preview` is for the one artefact the page exists to shape (a rendered email), rendered by the server from the draft.
- A change with consequences beyond the field (moving a site to another client) explains what changes before Save.
- Local drafts (Add site) never store secrets, request headers or bodies, or URL userinfo, query or fragment.

## Containers

Create and edit of a record use `SheetForm`: one job and one draft, never stacked editors. A centred `Dialog` is only for a confirmation, a shown-once secret or a read-only preview.

- Title a sheet “Add [thing]”, “[Thing] settings”, the record name, or a specific action such as “Invite teammate”. Use one consequence sentence or none; the create action repeats the title, and edits use “Save”.
- Enable Save only for a changed draft; if a known prerequisite or restriction disables it, say why. Leave validation to the server when it can show the error at the field rather than duplicating its rules in the sheet. Read-only sheets say why and offer only Close.
- Desktop puts confirmed Remove left and Cancel and the primary action right; phone puts the primary action first. Page-level destruction stays in the page menu.
- In a channel sheet, More → Edit expands the connection card in place; connection, delivery preferences and site exceptions share one draft and Save. Collapse retains the draft; Send test uses the connection shown, draft when expanded and saved when collapsed.

## Native controls

The branded primitives in `resources/js/components/ui/` own every native control and browser validation. Every field error is an `InputError` associated with its control.

## Callouts and page notices

Pick the `Alert` tone by meaning: `info` for neutral facts, `warning` for something that needs attention, `danger` for failed or irreversible. Page-level notices go into the PageHeader `notices`; a callout that belongs to one card, sheet or section stays inside it.

## Errors and refusals

Expected refusals (cooldown, conflict, stale tab, expired link, revoked permission) never show a raw framework page or an Inertia error modal; they throw `Heptapod\Exceptions\ExpectedRefusal`. Unexpected faults stay loud. Pick one channel:
- the page already knows the refusal: disable the control and say why in `ActionNoteSlot`, which never shifts the layout;
- a field, or a control inside an open sheet, dialog or card: inline next to it;
- a one-shot action that races: a toast;
- a signed-in GET dead end: the in-shell error page, so navigation stays reachable.

## Confirmations

The confirm button names the action with its record ("Delete window", "Revoke token"), never "Confirm". Irreversible actions are destructive; reversible ones (archive, pause, end a window) stay neutral. Typed-name confirmation is only for destroying data at scale (Delete site).

## Cards

`CardAction` holds the card's controls; a link there is a ghost button, never underlined text. Two or more card actions go into `CardToolbarActions`; an Export stays visible at every width.

## Exports

One `ExportButton` per surface, never inside a menu. Every format comes from the server; the browser never builds export text. CSV never drops rows: past the limit the export is refused with a hint to narrow the filters.

## Email previews

A mail the server rendered shows as `EmailPreview`: its subject, then its HTML in a sandboxed frame. Mail appearance alone draws its own frame: a mail client's From and Subject rows and a forced colour scheme.

## Runs

- A run is queued, running or just-finished work (check run, import, backup). Only `resources/js/components/run-family.tsx` draws one.
- Words: Queued / Running / Finished. "Late", "Done" and "Requested" are not run states. "Running now" is manual work, never scheduled runs.
- `YouMarker` marks who started a run, nothing more: no owner, assignee or acknowledgement.
- System › Runs shows two live lanes, Queued and Running, each as tall as its cards, then the attempt history; no Finished lane.
- A disabled Run check always names why. Unreported progress draws no bar, never a guessed fraction.

## Motion

Motion marks state transitions only, moves only transform and opacity, never animates layout, and is instant under reduced motion. Exits are shorter than entrances. Things used many times a day (the command palette) open without motion.

## Interaction states

- Clickable rows and cards use `rowTargetClass` (`resources/js/components/entity-link.tsx`) and have one keyboard target, never both the row and its name link.
- Touch targets stay usable on mobile; text keeps WCAG AA contrast on every surface.
- Every copy control is `CopyButton`: labelled "Copy" / "Copied", or icon-only with an accessible name inside an inline value (a server's IP pill). A refused clipboard is a note beneath a standalone button and a toast for one beside its value.
- A permission matrix (many independent grants, such as API token abilities) is `AbilityMatrix`, a form grid rather than the data `Table` (no header band, no row hover), where each checkbox carries its own word, the checked boxes are exactly the grant and starting points only fill them.

## Navigation

- One destination, one entry, one label: the nav title is also the PageHeader and document title. Settings has one entry, in the sidebar footer. The user menu holds identity, Theme, Source code and Log out only.
- `SectionTabs` is navigation between pages; `SegmentedControl` switches a filter or mode on one page.
- A `SegmentedControl` option that is unavailable stays visible and says why in its tooltip (`disabledReason`).

### Rail

The second level of a site, a client's settings, System and Settings is the one `Rail` (`resources/js/components/rail.tsx`): one width, one gap to the content, named groups of entries. Never build another side navigation.
- A rail entry for a watched thing has a leading mark: a check its status mark, the site row its avatar. A rail entry for a page (System, Settings) is text only, no icon.
- Comparable things get the comparable shape: a thing with a rail (site, client settings) has itself as the rail's first row, in medium weight, and that row leads to its page.
- The rail renders both forms and the content width shows one: the list while it leaves the page a readable column beside it; otherwise a rail of watched things (a site's checks) is a section picker (a button naming the current entry, or the site while its own page or its settings are open, that opens the entries in a drawer), and a rail of a few fixed pages (System, Settings, a client's settings) is a row of tabs under the thing's row.

### Settings of a thing

- The gear in the header cluster opens the settings of the thing you look at (site, check). On a site the rail stays beside the settings, so one click on the site row leads back.
- A client's settings open from the labelled **Client settings** button on its page. The settings area has a rail like a site's: the client row (avatar and name) on top leads back to the client, then Settings and Notifications.
- Instance settings are pages of Settings (group Instance), not of System.
- Settings never sit inside a More menu. Known exception: a server page still has **Settings…** under More actions.

## Icons

- Main nav entries have an icon. Rail entries have none; a check keeps its status mark (see Rail).
- One destination, one icon, from `lib/navigation.ts`; its empty state reuses it. One action, one icon: remove a form row is X, delete a stored record is the trash can.
- Status shapes (dots, rings, halo) mean monitoring state only: never a connection, an unsaved form or a probe result.
- The gear means "settings of what you look at": icon-only, with a tooltip. Global Settings is the labelled nav entry.
- Menus are text-only. A create button carries a plus and reads "Add [thing]"; a specific action keeps its verb ("Invite teammate").
- An icon-only control is `IconButton`: its label is the accessible name and the tooltip. Decorative icons are hidden from screen readers (Lucide does this unless the icon gets a name).
- A button's size sets its icon's size; callers never size an icon inside a `Button`.

### Navigation feels instant

A navigation shows the page's final above-the-fold content in one step: no skeleton, no data or plot popping in after it.
- Content a page always shows comes in the page response. A deferred prop is only for a measured-expensive extra below the fold, with the measured server time in a code comment.
- In-app links prefetch on hover through `Link` (`resources/js/components/link.tsx`); never import `Link` from `@inertiajs/react` (lint). A row body never prefetches, only its name link. A page whose response does outbound or expensive work (probes, remote storage) goes into `noHoverPrefetch` there.
- A lazy chunk shown above the fold loads with the page: plots use `lazyChart` and the page's `preload` export (app.tsx calls it on prefetch and resolve).

### Sidebar

The main navigation has four groups, one per question, with a line between them and no titles: Status · Sites, Servers, System · Clients · Incidents, Maintenance. Settings is in the footer. No entry carries a number: the Heptapod mark is the one live marker and leads to Status. Its digit counts the Status rows that are broken now (`ShellMarkData`: sites in Down, Failed or Check error, servers with an open issue, open system issues; never Warning), red while one is Down, amber while one has Failed, in the ink otherwise, with the shapes of the Status rings. The sidebar has no status rows; a warning that needs the user is a notice on Status.

## Site frame

Every `/sites/{site}` page renders in `SiteSectionsLayout` with the site rail: the site row on top (avatar, name, host; the whole row links to the site page and is highlighted while it is open), then "Needs attention · N" and "Other checks"; on a paused site or one in maintenance nothing needs attention, so every check is under "Checks" (`lib/attention.ts` is the one definition). The site page has no name of its own; its header states the site state. Site-wide actions live only in the site page header. The rail never re-sorts under the user: only this tab's own write moves the check it touched; refreshes change marks in place.

## Site page

The site page answers "Is this site OK?": the header states the site state, the rail lists every check, and the body starts with Needs attention (one row per check that needs the user, with its cause), then numbers worth a glance, then the site's newest incidents. Events and check tables live on their own pages. Where an alert goes is answered in Settings (the channels), not on site, check or incident pages.

## Check detail

- The header headline is the check's headline; no site state or site actions on a check page.
- A turned-off check says "This check is turned off", never "Paused".
- Evidence shows only what was recorded; never invent facts (a served IP, a chain trust) or a number guessed from generic parameters.
- Alert sensitivity choices are `RadioCards`; the "What you would receive" preview derives from the actual timing, never fixed lengths. The custom fields and the preview sit behind one disclosure, open while Custom is saved or a field has an error.

## Incidents

Incidents is the one history of site incidents, server issues and system issues, newest first with open ones on top. Every incidents table, the client page's included, is `IncidentsTable`: State is Open or Resolved, only a site incident shows its number (`#12`), and each type keeps its own cause words (a server issue is never worded Down or Failed). A viewer sees only the types they may open.

## Incident block

A site incident lives in its check page: `/sites/{site}/checks/{check}?incident={id}` shows that incident's block (`IncidentBlock`) between the evidence and the history; without `?incident=` the block shows the check's open incident. `/incidents/{id}` is only the permalink of mails, webhooks and search and redirects there; in-app links go to the check address directly. The block holds what the check page does not already show: the episode's state and times, Snooze reminders, Send incident to client, the timeline, the internal note and other notifications. A resolved incident shows only evidence from its own episode, never the check's latest findings. Never infer a suppression reason from current settings. Server and system issues have no block; their rows open their own pages.

## Lists

- A short summary list inside a card (what needs attention, open issues, the newest incidents) is `SummaryList` with `SummaryRow`: state badge, text, time, and the whole row opens the thing. Never hand-build such a row.
- `Table` for aligned columns, `ListHeader` / `ListRow` for responsive rows with rich actions. A data table never scrolls sideways: fold a short value into the primary cell or switch to cards by container width.
- A list switches between cards and columns by its own width: `ListTable` by its `breakpoint`, `ListHeader` / `ListRow` by `columns` and `from` inside `@container/table`.
- `EmptyState`: first-run copy says what the list holds and offers the create action; the filtered variant points to Clear filters. A control that only widens the list is not a filter.
- Row emphasis is only for rows that need action now; never for Warning.
- Row actions are `RowActions`; never mix ghost and outline buttons in a row.
- At most one avatar per row, for the row's primary object; trails stay text. Avatars are resolved on the server, never fetched or classified in the browser.

### Lists and paging

Every list is one of three classes; a new list starts as Page it:
- **Page it**: a list a user may need to walk; it pages through `Heptapod\Contracts\ListPaging`.
- **Preview + link**: a teaser of a list with its own page; the footer says so and links to the filtered list.
- **Bounded by nature**: a small fixed set.

Admin-curated configuration lists (members, tokens, channels) show in full. Never cap a list silently.

## Filters

- Declare list filters once on the server; `ListFilterBar` renders the resulting controls. Keep paging and sorting in their existing helpers.
- `FilterBar`: search first, then selects, then the segmented control. Its `actions` slot holds filter actions only, never page actions.
- A list with more filters than its primary cuts keeps the search and those cuts in the bar and declares the rest in the `menu` slot: one Filters button opens them (a popover, a bottom sheet on the phone), and each active one shows in the bar as a `FilterChip`. The bar keeps its filters in one row while they fit its width and otherwise folds them behind Filters too. Adopting it is more than tagging filters: a segmented filter still stays outside the sheet, a chip for a server-searched combobox (Client) needs its label, not the ID, and a page that keys anything on the `bar` slot (Runs' live scope) must include `menu`.
- Filters apply live (no submit button), push to browser history and survive Back.
- An active select or combobox filter shows that it is active and has its own clear button; a search or segmented control shows its value.
- Use `FilterChip` for an active filter that can be cleared but is not changed from the bar.
- A sortable list sorts by its table headers; below the table breakpoint, where the cards have no headers, the FilterBar's `ListSortSelect` offers the same sorts and their reverse. A list without a FilterBar (a client's Sites, a findings table) shows that `ListSortSelect` right above its cards.
