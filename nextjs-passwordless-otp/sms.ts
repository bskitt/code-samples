import twilio from "twilio";

/** Whether SMS OTP is enabled (flip via SMS_OTP_ENABLED once A2P 10DLC clears). */
export function smsEnabled(): boolean {
  return process.env.SMS_OTP_ENABLED === "true";
}

/**
 * The SINGLE source of truth for "are we allowed to text this person right now".
 * Every SMS send site (login OTP today; discussion notifications later) MUST
 * route through this - do NOT text off the mere presence of `user.phone`.
 *
 * A phone can be stored purely as contact info (member directory) without SMS
 * consent, so "has phone" != "may text". Requires all of:
 *   1. SMS feature globally enabled (A2P 10DLC cleared), and
 *   2. a phone on file, and
 *   3. recorded first-party consent (smsConsentAt set).
 */
export function canReceiveSms(user: {
  phone: string | null;
  smsConsentAt: Date | null;
}): boolean {
  return smsEnabled() && Boolean(user.phone) && Boolean(user.smsConsentAt);
}

/**
 * Send an SMS. Returns true on success. If SMS is disabled or unconfigured,
 * logs in dev and returns false so callers can fall back / surface a message.
 */
export async function sendSms(to: string, body: string): Promise<boolean> {
  const sid = process.env.TWILIO_ACCOUNT_SID;
  const token = process.env.TWILIO_AUTH_TOKEN;
  const from = process.env.TWILIO_PHONE_NUMBER;
  const messagingService = process.env.TWILIO_MESSAGING_SERVICE_SID;

  if (!smsEnabled()) {
    console.log(`[sms:disabled] would send to=${to}: ${body}`);
    return false;
  }
  if (!sid || !token || (!from && !messagingService)) {
    console.warn("[sms] Twilio not fully configured");
    return false;
  }

  try {
    const client = twilio(sid, token);
    const opts: Record<string, string> = { to, body };
    if (messagingService) opts.messagingServiceSid = messagingService;
    else if (from) opts.from = from;
    await client.messages.create(opts as never);
    return true;
  } catch (err) {
    console.error("[sms] send failed:", err);
    return false;
  }
}

export function otpSms(code: string): string {
  return `Example HOA: Your sign-in code is ${code}. It expires in 10 minutes. Reply STOP to opt out, HELP for help. Msg & data rates may apply.`;
}
