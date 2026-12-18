# Code samples

Hi, I'm Billy Skitt. I run [Shompton](https://shompton.com), a small web agency in Denver, and I have been the engineer behind client marketing sites, portals and integrations there since 2005. Almost all of my production code lives in private client repositories, so this repo holds a few sanitized excerpts of real, deployed code that I can share publicly.

Nothing here is a toy. Each sample ran (or still runs) in production on a client WordPress install. I have renamed identifiers, removed client names, domains and credentials, and in a couple of places trimmed fields that only made sense for that client. The logic, structure and comments are what shipped.

I am happy to screen-share any of the private repos and walk through them live.

## What is here

| Sample | What it shows | Stack |
|---|---|---|
| [`wp-rest-api-hardening/`](wp-rest-api-hardening/) | Public, read-only WordPress REST API that feeds a separate marketing site, with input validation, two-layer rate limiting, response caching with write-through invalidation, logging and abuse alerts. Added after bot traffic and systematic profile scraping started overloading the server. | WordPress REST API, transients, cron |
| [`wp-keyed-export-api/`](wp-keyed-export-api/) | Authenticated export API on a client portal: hashed bearer keys managed from WP-CLI, date-range resolution, streamed ZIP + CSV manifest, path-traversal-safe file route, and a compatibility shim for a force-login plugin. | WordPress REST API, WP-CLI, ZipArchive |
| [`marketing-site-locator-and-geo/`](marketing-site-locator-and-geo/) | Two marketing-site components for a manufacturer with US and Canadian brands: a config-driven find-a-provider map backed by Salesforce (OAuth + Apex REST, normalization, Google Maps), and a WordPress plugin that routes international visitors to a country selector with fail-open geolocation. | PHP, vanilla JS, Google Maps, Salesforce, MaxMind |
| [`nextjs-passwordless-otp/`](nextjs-passwordless-otp/) | The auth core of a members-only community app for a homeowners association: passwordless 6-digit codes by email or SMS, a pure decision function with its edge cases pinned in 40 tests, server actions, an SMS consent gate, and the Drizzle schema. | Next.js 16, TypeScript, Drizzle/Postgres, Twilio, Vitest |

Each folder has its own README covering the context, the design decisions and what I would change today.

## How these relate to the rest of my work

The two WordPress API samples come from the same client system: a WordPress portal where close to 300 franchise partners manage their own profiles and report sales, and a public WordPress multisite marketing site that renders those profiles as trainer and location pages. The portal exposes the data over REST, the public site consumes it. The architecture is described on the Shompton site: [franchise websites](https://shompton.com/franchise-websites.php).

The locator and geolocation components come from a different client's marketing sites, and the OTP sample is the login layer of a Next.js community app I built and host.

Other things I have built that are not in this repo because they are fully private: Stripe subscription billing at point of sale with multi-party notifications, Ninja Forms customizations on a submissions portal with per-territory quotas, and a config-driven PHP framework for building small-business sites quickly with AI-assisted tooling.

## License

Shared for review. These excerpts are derived from client work and are not licensed for reuse.
