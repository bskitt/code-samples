import { createHash, randomInt } from "crypto";

/** Normalize an email to lowercase trimmed form. */
export function normalizeEmail(email: string): string {
  return email.trim().toLowerCase();
}

/** Very light email shape check. */
export function isEmail(value: string): boolean {
  return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value.trim());
}

/**
 * Normalize a US phone number to E.164 (+1XXXXXXXXXX).
 * Accepts "720-555-0147", "(720) 555 0147", "7205550147", "+17205550147".
 * Returns null if it can't be normalized to a plausible number.
 */
export function normalizePhone(input: string): string | null {
  const digits = input.replace(/[^\d+]/g, "");
  const d = digits.replace(/\+/g, "");
  if (d.length === 10) return `+1${d}`;
  if (d.length === 11 && d.startsWith("1")) return `+${d}`;
  if (digits.startsWith("+") && d.length >= 11 && d.length <= 15) return `+${d}`;
  return null;
}

/** Decide whether an identifier is an email or phone; return normalized value + channel. */
export function classifyIdentifier(
  raw: string,
): { channel: "email"; value: string } | { channel: "sms"; value: string } | null {
  const trimmed = raw.trim();
  if (isEmail(trimmed)) return { channel: "email", value: normalizeEmail(trimmed) };
  const phone = normalizePhone(trimmed);
  if (phone) return { channel: "sms", value: phone };
  return null;
}

/** Generate a 6-digit numeric OTP code as a string (zero-padded). */
export function generateOtp(): string {
  return randomInt(0, 1_000_000).toString().padStart(6, "0");
}

/** Hash an OTP with the app secret so plaintext codes are never stored. */
export function hashOtp(code: string): string {
  const secret = process.env.AUTH_SECRET ?? "";
  return createHash("sha256").update(`${code}:${secret}`).digest("hex");
}

export const OTP_TTL_MINUTES = 10;
export const OTP_MAX_ATTEMPTS = 5;

/** Minimal shape of a stored OTP row needed to make a verify decision. */
export interface StoredOtp {
  codeHash: string;
  attempts: number;
  expiresAt: Date;
  consumedAt: Date | null;
}

/**
 * Outcome of evaluating a submitted code against a stored OTP row.
 * - "ok": code is correct, unexpired, unconsumed, under the attempt cap. Caller
 *   should consume the code + issue a session.
 * - "wrong": code is wrong but the row is still live. Caller should increment
 *   the attempt counter.
 * - "expired": no live code (missing, already consumed, or past TTL).
 * - "locked": attempt cap already reached.
 * - "bad_format": submitted code isn't 6 digits.
 */
export type OtpDecision =
  | { status: "ok" }
  | { status: "wrong"; error: string }
  | { status: "expired"; error: string }
  | { status: "locked"; error: string }
  | { status: "bad_format"; error: string };

/**
 * Pure decision function for verifying a submitted OTP against a stored row.
 * No DB / no side effects - the caller performs the consume/increment writes
 * based on the returned status. `otp` is the most-recent code row for the
 * user+channel (or null/undefined if none exists).
 */
export function evaluateOtp(
  submittedCode: string,
  otp: StoredOtp | null | undefined,
  now: Date = new Date(),
): OtpDecision {
  const cleanCode = (submittedCode || "").replace(/\D/g, "");
  if (cleanCode.length !== 6) {
    return { status: "bad_format", error: "Enter the 6-digit code we sent you." };
  }
  if (!otp || otp.consumedAt) {
    return { status: "expired", error: "That code has expired. Request a new one." };
  }
  if (otp.attempts >= OTP_MAX_ATTEMPTS) {
    return { status: "locked", error: "Too many attempts. Request a new code." };
  }
  if (otp.expiresAt.getTime() < now.getTime()) {
    return { status: "expired", error: "That code has expired. Request a new one." };
  }
  if (hashOtp(cleanCode) !== otp.codeHash) {
    return { status: "wrong", error: "That code isn't right. Try again." };
  }
  return { status: "ok" };
}
