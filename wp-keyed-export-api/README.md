# Keyed export API for a WordPress portal

A small authenticated REST API that lets a client's data team pull uploaded agreement documents out of a WordPress portal in bulk, with API keys managed from WP-CLI. Single file, no dependencies beyond WordPress.

## Context

Partners report sales through a form on a WordPress portal and attach a signed agreement (PDF or image). The files land in a protected uploads folder named `{sale_id}-{customer}.{ext}`. The client's data team needed a way to fetch "every agreement for sales reported in Q3" into their own system without someone downloading files one by one from wp-admin, and without giving a third-party tool a WordPress login.

The portal also runs a force-login plugin that rejects every unauthenticated REST request, which this API has to coexist with.

## What it does

Three routes under `reports/v1`, all `GET`, all behind a bearer key:

| Route | Returns |
|---|---|
| `/documents?start=&end=` (or `?year=`) | JSON: resolved range, summary counts, and one record per sale with its files and per-file download URLs |
| `/documents/download?start=&end=` | A ZIP of every file in the range plus `manifest.csv` |
| `/documents/file?name=` | One file |

Key management is a WP-CLI command, because the only people who should ever mint a key are the ones with shell access to the server:

```
wp reports-api-key create --label="Data team"   # prints the key once
wp reports-api-key list                         # never shows keys, only ids/labels/last_used
wp reports-api-key revoke <id>
wp reports-api-key log --count=50               # recent access log
```

## Design decisions and tradeoffs

**Hashed keys in an option.** Only a SHA-256 hash of each key is stored; the plaintext is shown once at creation. Lookup is a `hash_equals` loop over a handful of keys, which is fine at this scale and avoids a custom table for something that will never hold more than a few rows. Each key records `last_used`, so an unused key is easy to spot and revoke.

**Answer the auth question before the force-login plugin does.** `rest_authentication_errors` runs at priority 50 (the force-login plugin uses 99), scoped to this namespace only. A valid key returns `true` (authenticated), anything else returns a clear 401 with the exact header the caller should send. Every other route on the site keeps its existing behavior.

**Date range resolution is explicit and documented in one place.** `start` only means "start to today", `end` only means "Jan 1 of that year to end", `year` means that calendar year, nothing means year to date. The data team's first question was "what happens if I only pass one date", so the answer lives in a docblock next to the code that implements it.

**ZIP has hard limits and a useful 413.** 1,500 files or 2 GB, whichever comes first. Over the limit, the response says how many files and MB the range has and tells the caller to narrow the range or use the list route and fetch files individually. PDFs and images are stored uncompressed in the ZIP (`CM_STORE`) because recompressing them is slow and gains nothing. The temp file is cleaned up by a shutdown function even if the request dies partway.

**The manifest ships with a UTF-8 BOM.** The data team opens it in Excel. Without the BOM, accented customer names come out mangled.

**File route is traversal-safe twice.** The filename must be a bare name matching `^\d+-`, and the resolved `realpath()` must sit inside the documents directory. Either check alone would do; both together mean a future loosening of the regex does not open the door.

**Storage location is a constant, not a setting.** The host's Nginx serves static files directly, so `.htaccess` cannot protect the uploads folder. Defining `DXA_DOCUMENTS_DIR` in `wp-config.php` moves the files out of the web root entirely (the upload handler honors the same constant). That belongs in config managed by whoever has server access, not in a settings page an admin could change by accident.

**Access log as a capped option.** The last 500 calls are kept in a single option (autoload off). It is enough to answer "who pulled what, when" for an audit without a table, and the WP-CLI `log` subcommand makes it readable from the shell.

## What I would change today

- If more than one or two consumers ever used this, I would move keys and the log to custom tables and add per-key rate limits.
- `dxa_submission_method()` normalizes a free-text column that historically held either a filename or a translated button label in English, Spanish or French. The right fix is a proper enum column populated at write time; this function exists because the data already existed in that shape and the export could not wait for a migration.
- The `download` route builds the ZIP on disk before streaming. For ranges near the 2 GB limit on a small host, streaming entries directly would be kinder to disk.

## Files

```
documents-api.php   routes, auth, helpers, WP-CLI command (one file, included by the portal plugin)
```
