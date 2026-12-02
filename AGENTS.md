# AGENTS.md — Embargo development guide

For humans and coding agents working *on* this module (using it? read the
[README](README.md) instead).

## What this is

A single-file ProcessWire 3.x autoload module with no build step and no
dependencies outside the core (LazyCron is core):

```
Embargo.module.php   save guard (Pages::saveReady / saveFieldReady / savedField),
                     edit-form hint (ProcessPageEdit::buildForm), LazyCron release,
                     CLI (`php index.php embargo run`), install (creates the field),
                     module config with status panel
README.md / AGENTS.md / LICENSE (MIT)
```

It runs in production on lowcarbrezepte.de, where a copy lives in
`site/modules/Embargo/` of that site's repo. Keep the shared files identical
and port changes both ways.

## Conventions

- ProcessWire style, `namespace ProcessWire`, 4-space indent.
- English source strings, always through `$this->_()` / `__()`.
- No tests in-repo. Minimum gate: `php -l` plus the manual recipe below.
- Versioning: bump `version` in `getModuleInfo()` on behavioral changes, tag `vX.Y.Z`.

## Invariants (do not break these)

1. **Never block a save.** A page that must be locked is switched to
   `statusUnpublished` — the guard throws nothing. Editors can always save.
2. **The state is unambiguous.** Any save (normal or field-only) of a page whose
   template carries `embargo_date` and whose date is in the future must end
   unpublished. `saveField()` cannot persist status, so the page is remembered in
   `$pendingFieldSave` and corrected right after `Pages::savedField`.
3. **Today counts as released.** The boundary is `strtotime('today')` (00:00 site
   time): `embargo_date <= today` → releasable, `> today` → locked. Guard and cron
   must use the same boundary; don't replace it with `time()`.
4. **Read the date unformatted.** Formatted `FieldtypeDatetime` values are strings.
   Always `(int) $page->getUnformatted(self::FIELD)`.
5. **Cron is defensive.** Hidden pages stay hidden, trash/deleted pages and drafts
   are skipped, at most `MAX_PER_RUN` pages and `MAX_RUN_SECONDS` per run, failures
   are logged, never thrown. A release is a normal `$pages->save()` so site hooks
   (ProCache, IndexNow, sitemaps) fire.
6. **Install is additive.** `___install()`/`___upgrade()` create the field if
   missing and never touch template assignments. Uninstall keeps field and data.
7. **Bypass is request-scoped.** `setBypass()` affects only the current process —
   including CLI requests, where autoload modules run too.

## Manual test recipe

1. Attach `embargo_date` to a test template. Save a page with tomorrow's date →
   the page is unpublished, the editor shows a session warning, `embargo.txt`
   has the "locked" line.
2. `$pages->saveField($page, 'embargo_date', strtotime('tomorrow'))` → the page
   ends up unpublished as well (status corrected after the field save).
3. Set the date to today, run `php index.php embargo run` → the page is
   published; a hidden page with an old date stays hidden.
4. `$embargo->setBypass(true)` → saving a future-dated page keeps it published.
5. The edit form shows the hint below the date field (active until when /
   expired since when).
6. An unpublished (embargoed) page disappears from `$pages->find()` front-end
   selectors and listings automatically.
