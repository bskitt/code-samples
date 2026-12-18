"use server";

import { db } from "@/db";
import { users, otpCodes } from "@/db/schema";
import { and, eq, desc, gte, count } from "drizzle-orm";
import {
  classifyIdentifier,
  generateOtp,
  hashOtp,
  evaluateOtp,
  OTP_TTL_MINUTES,
} from "@/lib/auth/otp";
import { createSessionToken, setSessionCookie, clearSessionCookie } from "@/lib/auth/session";
import { sendEmail, otpEmail } from "@/lib/email";
import { sendSms, otpSms, smsEnabled, canReceiveSms } from "@/lib/sms";

const UNRECOGNIZED =
  "Email or Mobile Number unrecognized. Contact the association for access.";

export interface RequestResult {
  ok: boolean;
  error?: string;
  channel?: "email" | "sms";
  identifier?: string;
}

/** Step 1: user submits email or phone -> send an OTP if the account exists. */
export async function requestOtp(rawIdentifier: string): Promise<RequestResult> {
  const classified = classifyIdentifier(rawIdentifier || "");
  if (!classified) {
    return { ok: false, error: "Please enter a valid email or mobile number." };
  }

  const { channel, value } = classified;

  // Look up the user by the matching channel.
  const found =
    channel === "email"
      ? await db.select().from(users).where(eq(users.email, value)).limit(1)
      : await db.select().from(users).where(eq(users.phone, value)).limit(1);

  const user = found[0];
  if (!user || !user.isActive) {
    return { ok: false, error: UNRECOGNIZED };
  }

  // If SMS requested but not enabled yet, guide them to email.
  if (channel === "sms" && !smsEnabled()) {
    return {
      ok: false,
      error:
        "Text-message sign-in isn't available yet. Please sign in with your email address for now.",
    };
  }

  // A phone can be on file as contact info without SMS consent. If this member
  // hasn't opted in to texts, don't send a code - route them to email instead.
  if (channel === "sms" && !canReceiveSms(user)) {
    return {
      ok: false,
      error:
        "This number isn't set up for text sign-in. Please sign in with your email address instead.",
    };
  }

  // Rate limit: no more than 3 code requests per user in the last 15 minutes.
  const since = new Date(Date.now() - 15 * 60 * 1000);
  const recent = await db
    .select({ value: count() })
    .from(otpCodes)
    .where(and(eq(otpCodes.userId, user.id), gte(otpCodes.createdAt, since)));
  if ((recent[0]?.value ?? 0) >= 3) {
    return {
      ok: false,
      error: "Too many code requests. Please wait a few minutes and try again.",
    };
  }

  const code = generateOtp();
  const codeHash = hashOtp(code);
  const expiresAt = new Date(Date.now() + OTP_TTL_MINUTES * 60 * 1000);

  await db.insert(otpCodes).values({
    userId: user.id,
    channel,
    codeHash,
    expiresAt,
  });

  if (channel === "email") {
    const { subject, html, text } = otpEmail(code);
    await sendEmail({ to: user.email, subject, html, text });
  } else {
    await sendSms(user.phone!, otpSms(code));
  }

  return { ok: true, channel, identifier: value };
}

export interface VerifyResult {
  ok: boolean;
  error?: string;
}

/** Step 2: user submits the code -> verify + create session. */
export async function verifyOtp(
  channel: "email" | "sms",
  identifier: string,
  code: string,
  remember: boolean = true,
): Promise<VerifyResult> {
  const cleanCode = (code || "").replace(/\D/g, "");
  if (cleanCode.length !== 6) {
    return { ok: false, error: "Enter the 6-digit code we sent you." };
  }

  const found =
    channel === "email"
      ? await db.select().from(users).where(eq(users.email, identifier)).limit(1)
      : await db.select().from(users).where(eq(users.phone, identifier)).limit(1);
  const user = found[0];
  if (!user || !user.isActive) {
    return { ok: false, error: UNRECOGNIZED };
  }

  // Most recent unconsumed code for this user + channel.
  const codes = await db
    .select()
    .from(otpCodes)
    .where(and(eq(otpCodes.userId, user.id), eq(otpCodes.channel, channel)))
    .orderBy(desc(otpCodes.createdAt))
    .limit(1);
  const otp = codes[0];

  const decision = evaluateOtp(cleanCode, otp, new Date());

  if (decision.status === "wrong") {
    await db
      .update(otpCodes)
      .set({ attempts: otp!.attempts + 1 })
      .where(eq(otpCodes.id, otp!.id));
    return { ok: false, error: decision.error };
  }
  if (decision.status !== "ok") {
    return { ok: false, error: decision.error };
  }

  // Success: consume the code + issue session.
  await db.update(otpCodes).set({ consumedAt: new Date() }).where(eq(otpCodes.id, otp!.id));
  const token = await createSessionToken({ userId: user.id, isAdmin: user.isAdmin }, remember);
  await setSessionCookie(token, remember);
  return { ok: true };
}

export async function logout(): Promise<void> {
  await clearSessionCookie();
}
