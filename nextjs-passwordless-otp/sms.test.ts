import { describe, it, expect, afterEach } from "vitest";
import { otpSms, canReceiveSms } from "./sms";

describe("otpSms compliance", () => {
  const msg = otpSms("123456");

  it("includes the code", () => {
    expect(msg).toContain("123456");
  });

  it("identifies the brand", () => {
    expect(msg).toContain("Example HOA");
  });

  it("includes STOP opt-out and HELP", () => {
    expect(msg).toMatch(/reply STOP/i);
    expect(msg).toMatch(/HELP/);
  });

  it("includes the rates disclosure", () => {
    expect(msg).toMatch(/msg ?& ?data rates may apply/i);
  });

  it("stays within a single SMS-friendly length", () => {
    // Keep OTP texts reasonably short; well under multi-segment concerns.
    expect(msg.length).toBeLessThanOrEqual(160);
  });
});

describe("canReceiveSms gate", () => {
  const orig = process.env.SMS_OTP_ENABLED;
  afterEach(() => {
    if (orig === undefined) delete process.env.SMS_OTP_ENABLED;
    else process.env.SMS_OTP_ENABLED = orig;
  });

  const consented = { phone: "+13035551234", smsConsentAt: new Date() };
  const contactOnly = { phone: "+13035551234", smsConsentAt: null };
  const noPhone = { phone: null, smsConsentAt: null };

  it("blocks everyone when the SMS feature is disabled", () => {
    process.env.SMS_OTP_ENABLED = "false";
    expect(canReceiveSms(consented)).toBe(false);
    expect(canReceiveSms(contactOnly)).toBe(false);
    expect(canReceiveSms(noPhone)).toBe(false);
  });

  describe("with the SMS feature enabled", () => {
    it("allows a member with a phone AND recorded consent", () => {
      process.env.SMS_OTP_ENABLED = "true";
      expect(canReceiveSms(consented)).toBe(true);
    });

    it("blocks a phone stored as contact info without consent", () => {
      process.env.SMS_OTP_ENABLED = "true";
      expect(canReceiveSms(contactOnly)).toBe(false);
    });

    it("blocks a member with consent flag but no phone", () => {
      process.env.SMS_OTP_ENABLED = "true";
      expect(canReceiveSms({ phone: null, smsConsentAt: new Date() })).toBe(false);
    });
  });
});
