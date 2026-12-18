# Marketing site: CRM-backed provider locator and country routing

Two components from the marketing sites of a medical aesthetics manufacturer with brands sold in the US and Canada. Both are the kind of thing a marketing team asks for in one sentence ("add a find-a-provider map", "send Canadian visitors to the .ca site") and that then has to hold up in production.

## 1. Provider locator (`provider-locator/`)

A drop-in "find a provider near you" component: address autocomplete or browser geolocation, a radius selector, a Google Map with numbered markers, and a results sidebar. Providers come live from the client's Salesforce.

### Flow

1. `provider-locator.php` is included on a page. It reads `config.json` (brand, country, units, default radius, keys) and renders the markup, a small config object for the JS, and the Maps script tag.
2. `provider-locator.js` handles Places autocomplete, `navigator.geolocation`, and a "fit the map to the chosen radius" calculation using spherical geometry rather than a fixed zoom level. Moving or zooming the map re-queries after a 500 ms debounce. Marker colors are read from the host site's CSS variables so the same component matches each brand's theme without a build step.
3. `ajax.php` is the thin backend: gets a Salesforce OAuth token (client credentials grant), calls an Apex REST endpoint with lat/lng/radius/brand/country, normalizes the CRM's field names into a plain `{name, address, lat, lng, website, phone}` shape, and returns ready-to-insert HTML for the sidebar and the marker popups.

### Design decisions and tradeoffs

**The browser never sees Salesforce.** Credentials and the Apex endpoint live server-side in `config.json`, which belongs in `.gitignore` (the example file here is the committed pattern). The front end only knows about `ajax.php`.

**Config-driven, one codebase for every brand and country.** The same files are meant to be dropped onto each brand's US and Canadian site unchanged. `brand`, `cc` and `unit` in `config.json` change the Salesforce query, the Places country restriction, and whether the radius options read 40/80/160 km or 25/50/100 miles. Nothing is forked.

**The server returns HTML, not JSON records.** A deliberate choice for a marketing site maintained by non-engineers: escaping happens in one place (PHP, `htmlspecialchars`), the JS stays small, and the markup for a result lives next to the normalization code that feeds it. The cost is a less reusable API, which did not matter because nothing else consumes it.

**Salesforce field normalization is isolated.** `normalizeResult()` is the only function that knows the CRM calls a website `Display_Website__c` or that coordinates live under `ShippingAddress`. If the CRM schema changes, that is the only function that does.

**Salesforce returns double-encoded JSON.** The Apex endpoint serializes a string that is itself JSON. `json_decode(json_decode(...))` is ugly and it is also correct; the comment says why so nobody "fixes" it.

### What I would change today

- `ajax.php` requests a new OAuth token on every search. Caching it for its lifetime (in APCu or a file with a short TTL) would cut Salesforce round trips in half.
- `brand` and `country` are taken from POST and forwarded to the CRM. They should be read from the server-side config instead, with POST values validated against it; the current approach trusts the browser more than it needs to.
- No rate limiting on `ajax.php`. For a public endpoint that triggers a CRM call, the same guard pattern as the [REST API hardening sample](../wp-rest-api-hardening/) belongs here.
- Marker DOM is built with a long run of `element.style.x = ...` assignments. A CSS class per marker type would be cleaner now that `AdvancedMarkerElement` accepts arbitrary content.

## 2. Geolocation and country routing (`geolocation/`)

A WordPress plugin that sends international visitors to a country selector page on their first visit, remembers the choice, and otherwise stays out of the way. Three of the plugin's five classes are included; the admin settings page and a debug dashboard are omitted.

### How it works

- `class-geolocation-handler.php` hooks `template_redirect` at priority 1. If the visitor has no selection cookie, it resolves the client IP (Cloudflare and proxy headers first, with private ranges rejected), asks MaxMind's country endpoint with a 5-second timeout, and redirects non-US visitors to `/select-your-country?country=XX`. US visitors get a session cookie and never hit the lookup again. Any failure (timeout, bad credentials, unknown IP) defaults to US access: the site must never be blocked by its own geolocation.
- `class-country-selector.php` serves `/select-your-country` as a virtual page inside the active theme's header and footer, shows "we detected you are visiting from ...", and handles the nonce-protected form that sets the cookie and redirects to the US or international site (both URLs editable in wp-admin).
- `class-cookie-manager.php` is the one place that knows the cookie names. It also centralizes the bypass rules: admin, AJAX, and REST requests are never redirected.
- `?country=US` on any URL sets the selection cookie and cleans itself out of the address bar, so a marketing email can deep-link a US visitor straight past the selector.

### Design decisions and tradeoffs

**Fail open.** A geolocation outage should cost nothing but a missed redirect. Every failure path returns an empty country code, which the handler treats as US.

**Session cookie, not persistent.** The selection is remembered for the browser session only. That keeps it out of consent-banner territory and means a visitor who travels or uses a VPN is re-evaluated next time; the cost is one extra lookup per session, which is the first thing I would revisit (below).

**A test cookie overrides detection.** Anyone testing can set it from the plugin's debug dashboard to see the site as a Canadian or French visitor without a VPN. Cheap to build, and it makes the redirect behavior demonstrable to a client in a screen-share.

**Virtual page instead of a WordPress page.** The selector cannot be accidentally deleted, unpublished, or redirected by someone editing pages, and it renders inside the current theme so it never looks foreign.

### What I would change today

- The MaxMind lookup runs on every uncookied request, including bots that never keep cookies. A short transient cache keyed by IP (or using Cloudflare's `CF-IPCountry` header when present, which costs nothing) would remove most of the API calls.
- The test cookie is client-controlled, so anyone can set it. The stakes are nil (you can only route yourself to a public country page), but it should still require the debug dashboard's nonce or be restricted to logged-in editors.
- `is_country_selector_page()` matches by `strpos($uri, 'select-your-country') === 0`, which would also match `/select-your-country-foo`. A rewrite rule or an exact-match check is the right tool.
- The redirect reads `$_GET['country']` into the detected-country notice via `sanitize_text_field`, then validates it only downstream. It should be checked against the known-country list before display.

## Files

```
provider-locator/
  provider-locator.php     include this on a page: reads config, renders markup + scripts
  provider-locator.js      autocomplete, geolocation, map, radius-to-bounds, markers
  ajax.php                 Salesforce OAuth + Apex REST call, normalization, HTML response
  provider-locator.css     component styles, themed via CSS variables
  config.example.json      per-site settings (the real config.json is never committed)
geolocation/
  class-geolocation-handler.php   IP resolution, MaxMind lookup, redirect decision
  class-country-selector.php      virtual /select-your-country page + form handling
  class-cookie-manager.php        cookie names, bypass rules, test override
```
