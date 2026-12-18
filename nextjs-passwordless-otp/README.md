# Passwordless OTP login (Next.js 16, TypeScript, Drizzle)

The authentication core of a members-only community app I built for a homeowners association: no passwords, a 6-digit code by email or SMS, accounts provisioned by an admin. These files are the pure logic, the server actions that use it, the Twilio gate, and the tests.

## Context

A small association with an older, mostly non-technical membership using the site on their phones. The spec's design rule was that if a task takes more than one obvious tap, it is wrong, and passwords fail that test (resets, managers, support calls). So: type your email or phone, get a code, you're in. Membership is closed, so there is no sign-up flow: an admin loads the roster, and the login screen must not reveal whether an identifier is on it.

Stack: Next.js 16 (App Router, server actions), TypeScript, Drizzle ORM on Postgres (Neon), Resend for email, Twilio for SMS, Vercel. Tests run with Vitest.

## What is here

| File | Role |
|---|---|
| `otp.ts` | Pure functions: identifier normalization (email vs US phone to E.164), code generation and hashing, and `evaluateOtp()`, a side-effect-free decision function that returns `ok / wrong / expired / locked / bad_format`. |
| `otp.test.ts` | 40 tests. Every phone format a member has actually typed collapses to one E.164 string; every ordering edge case in `evaluateOtp` (consumed before locked, locked before expired, correct code refused once the attempt cap is hit) is pinned. |
| `actions.ts` | The two server actions. `requestOtp` looks up the user, enforces a 3-codes-per-15-minutes limit per user, inserts a hashed code, sends it. `verifyOtp` loads the latest code, calls `evaluateOtp`, and performs the one write the decision calls for (increment attempts, or consume + issue session). |
| `sms.ts` / `sms.test.ts` | `canReceiveSms()` is the single gate for texting anyone: feature flag on, phone on file, and recorded first-party consent. A phone stored as directory contact info is not consent to text. The OTP message body is tested for carrier compliance (brand, STOP/HELP, rates line, under 160 chars). |
| `schema.excerpt.ts` | The `otp_codes` table: hashed code, expiry, consumed timestamp, attempt counter, cascade on user delete. |

## Design decisions and tradeoffs

**Decision logic is a pure function; the server action does the I/O.** `evaluateOtp(code, row, now)` takes the submitted code, the stored row and a clock, and returns a status. It touches nothing. That is why the edge cases are cheap to test (no database, no mocks, a fake `now`), and why the server action is short: it fetches, asks, and performs exactly one write. The ordering rules (consumed is checked before locked, locked before expired) are the kind of thing that drifts if it lives inline in a handler; here each one is a named test.

**Codes are stored hashed with the app secret.** A leaked database dump should not contain usable login codes, even 10-minute ones. `hashOtp` is a salted SHA-256 with `AUTH_SECRET`; bcrypt would be overkill for a 6-digit code that is only valid for ten minutes and five attempts.

**Attempt cap on the row, request cap per user.** Five wrong guesses lock the code (1 in 200,000 odds of brute forcing a 6-digit code in five tries). Three code requests per 15 minutes per user stops someone using the login form to spam a member's phone. These are two different abuse cases and they live in two different places on purpose.

**The login form never confirms membership.** An unknown identifier gets the same generic "unrecognized" message whether the email is wrong, the account is inactive, or the person was never a member. Members are told to contact the association, which is the right answer for all three.

**SMS consent is modeled, not assumed.** The roster import brings phone numbers in as contact info. Texting them without opt-in would violate carrier rules (and annoy neighbors). `smsConsentAt` is set only by an explicit action, `canReceiveSms` checks it, and the request flow routes non-consented phones to email with a clear message rather than failing silently. The whole SMS channel sits behind an environment flag so it could ship dark while the A2P 10DLC registration was pending.

**Phone normalization is deliberately US-centric with an E.164 escape hatch.** Members are in the US. Ten digits means +1; anything that already starts with `+` and is 11 to 15 digits is passed through. A general libphonenumber dependency would be heavier than the problem.

## What I would change today

- `verifyOtp` duplicates the 6-digit format check that `evaluateOtp` already performs. It was belt-and-suspenders when the pure function was extracted and should just go.
- The request rate limit counts rows in `otp_codes` with a `createdAt` window. Fine at this scale; at a larger one I would keep a counter in Redis or Postgres `UNLOGGED` table rather than scanning.
- `hashOtp` reads `process.env.AUTH_SECRET` on every call. Reading it once at module load and failing loudly if it is missing would be safer than an empty-string fallback.

## Running the tests

These files are excerpted from a larger app, so they are not runnable in isolation here. Inside the project, `npx vitest run src/lib/auth src/lib/sms.test.ts` runs the 49 tests in these two files; the full suite is 67.
