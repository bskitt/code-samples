# Code samples

Hi, I'm Billy Skitt. I run [Shompton](https://shompton.com), a small web agency in Denver, and I've built client sites, portals, and integrations there since 2005. Most of my production code lives in private repos, so here are a few sanitized excerpts of real, deployed work. I'm happy to screen-share the private repos and walk through them.

| Sample | What it shows |
|---|---|
| [`wp-rest-api-hardening/`](wp-rest-api-hardening/) | Public WordPress REST API feeding a marketing site, hardened against scrapers: validation, rate limiting, caching, logging, alerts |
| [`wp-keyed-export-api/`](wp-keyed-export-api/) | Keyed bulk export of portal documents: hashed bearer keys via WP-CLI, ZIP + CSV manifest |
| [`marketing-site-locator-and-geo/`](marketing-site-locator-and-geo/) | Salesforce-backed find-a-provider map, plus country routing for international visitors |
| [`nextjs-passwordless-otp/`](nextjs-passwordless-otp/) | Passwordless email/SMS login for a members-only community app, with tests |

Each folder's README covers the context, design decisions, and what I would change today.

Shared for review; not licensed for reuse.
