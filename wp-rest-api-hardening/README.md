# WordPress REST API hardening

A public, read-only REST API on a WordPress portal that feeds a separate public marketing site. This sample is the guard layer plus one endpoint.

## Context

Close to 300 partners maintain their own profiles (bio, photos, contact details, testimonials) in a WordPress portal. A separate WordPress multisite marketing site renders a page per partner and per region by calling this API at request time. The API has to be public: the data it returns is exactly what the marketing site shows to any visitor.

The first version was just `register_rest_route` plus a `get_user_meta` dump. It worked for years until the portal server started showing CPU and memory spikes. Digging into the logs showed thousands of automated requests against the API: blank and malformed calls, plus systematic A-to-Z harvesting of every profile slug. Nothing limited any of it, and nothing was watching. The portal slowed down for the partners actually using it and the marketing site's partner pages slowed with it. This code is what I added in response, alongside a companion plugin on the marketing site that watches for the same patterns at the page level.

## What it does

`includes/class-api-guard.php` (`NPA_Api_Guard`)

- **Validation.** Slugs must match `[a-zA-Z0-9\-_]+`. Anything else is rejected with a 400 before touching the database.
- **Rate limiting, two windows.** 20 requests per minute per user agent, and 5 per minute for an identical endpoint + params combination. The second window catches a client hammering one slug regardless of what else it sends. Blocked requests get a 429 with a `Retry-After` header.
- **Whitelisting.** Requests from the marketing site itself (by referer or a custom user agent on server-side fetches), the server's own IP, loopback and private ranges are never limited.
- **Caching.** Responses are stored in transients: 60 seconds for a single profile, 5 minutes for list endpoints. An `X-Cache: HIT|MISS` header makes cache behavior visible from curl.
- **Write-through invalidation.** Hooks on `updated_user_meta` / `added_user_meta` / `deleted_user_meta` drop the cached response for that partner (and the list caches) the moment a profile field is saved. Partners expect their edits to appear on the public site immediately, and this gives them that without giving up caching.
- **Logging and alerting.** Every request is appended as a JSON line to a log file, rotated and gzipped daily by WP-Cron after 30 days. Blocked requests are counted per hour in a transient and an email goes out once when the count crosses 100, so a new attack is noticed without a flood of alerts. The full plugin also has a small admin dashboard that reads the log; it is not included here.

`endpoints/profile.php`

- Validate, rate limit, check cache, load user, strip WordPress internals and plugin bookkeeping from the meta, normalize a few fields partners type inconsistently, cache, respond.
- `permission_callback` is `__return_true` on purpose and the comment says so. Abuse control is the guard's job, not auth's.

## Design decisions and tradeoffs

**Transients instead of an object cache or a WAF rule.** The host is a managed WordPress platform without Redis, and the client did not want another vendor. Transients live in `wp_options` (or in the object cache if one is present later), which means the rate limiter does a read and a write per request. That was acceptable for this traffic level and it meant the whole fix shipped in one plugin update, with no infrastructure change.

**Per user agent, not per IP, as the primary key.** The marketing site's own fetches come from a small set of known user agents that are whitelisted anyway, and per-IP limits punish real visitors behind shared corporate NATs, which this audience has a lot of. A user agent is trivially spoofable, so this is not a security boundary; it is a cheap first filter, and the per-pattern window and the companion page-level plugin (per IP, with scrape-pattern detection) cover what it misses.

**Short TTL plus invalidation, not long TTL.** 60 seconds is short for a cache, but it bounds staleness for the cases invalidation misses (for example, profile data edited directly in the database), while invalidation handles the normal case of a partner editing their own profile.

**Log to a file, not the database.** The point of the change was to take load off the database. Appending JSON lines with `LOCK_EX` is cheap, and the admin dashboard tails the file. The downside is that the log is per server, which is fine on a single-server host.

## What I would change today

- The transient-based rate limiter is not atomic. Two requests landing in the same millisecond can both read the same count and both pass. For this threat model it did not matter, but with an object cache available I would use `wp_cache_incr` on a fixed window key, or move rate limiting to the edge (Cloudflare rules) and keep the application layer for the pattern check only.
- `clear_bulk_caches()` knows the list of region slugs. A cache-group version number that bumps on any profile write would remove that coupling.
- The profile endpoint returns every non-excluded user meta key. An allowlist would be safer than a denylist as plugins get added to the portal. I kept the denylist here because that is what shipped, and because it is the honest version of the tradeoff: the public site needed new fields to appear without an API change.
- `date()` should be `gmdate()` or `wp_date()` so log timestamps do not depend on server timezone.

## Files

```
network-profile-api.php        plugin bootstrap
includes/class-api-guard.php   validation, rate limiting, caching, logging, alerts
endpoints/profile.php          GET /wp-json/network/v1/profile/{slug}
```
