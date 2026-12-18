import { describe, it, expect, beforeAll } from "vitest";
import {
  normalizeEmail,
  isEmail,
  normalizePhone,
  classifyIdentifier,
  generateOtp,
  hashOtp,
  evaluateOtp,
  OTP_MAX_ATTEMPTS,
  type StoredOtp,
} from "./otp";

describe("normalizePhone", () => {
  it("normalizes dashed US number to E.164", () => {
    expect(normalizePhone("720-555-0147")).toBe("+17205550147");
  });
  it("normalizes parenthesized/spaced US number", () => {
    expect(normalizePhone("(602) 555 0183")).toBe("+16025550183");
  });
  it("normalizes bare 10-digit number", () => {
    expect(normalizePhone("6025550183")).toBe("+16025550183");
  });
  it("keeps an already-normalized +1 E.164 number", () => {
    expect(normalizePhone("+16025550183")).toBe("+16025550183");
  });
  it("returns null for too-short input", () => {
    expect(normalizePhone("12345")).toBeNull();
  });
  it("keeps a valid international +E.164 number", () => {
    expect(normalizePhone("+442079460958")).toBe("+442079460958");
  });
});

describe("normalizePhone - Real-world input formats all → same E.164", () => {
  // Every way a neighbor might type the same number must land on one canonical
  // E.164 string, so the OTP goes to the right place and login can't fail on
  // formatting. Uses a fake 720-444-1111 number.
  const CANON = "+17204441111";
  const variants = [
    "720-444-1111",
    "(720) 444-1111",
    "(720)-444-1111",
    "(720)444-1111",
    "720.444.1111",
    "720 444 1111",
    "7204441111",
    " 7204441111 ",
    "1-720-444-1111",
    "17204441111",
    "+1 (720) 444-1111",
    "+1 720-444-1111",
    "+17204441111",
  ];
  for (const v of variants) {
    it(`normalizes ${JSON.stringify(v)} → ${CANON}`, () => {
      expect(normalizePhone(v)).toBe(CANON);
    });
  }
});

describe("isEmail", () => {
  it("accepts a valid email", () => {
    expect(isEmail("someone@example.com")).toBe(true);
  });
  it("rejects a non-email", () => {
    expect(isEmail("not-an-email")).toBe(false);
  });
  it("trims before checking", () => {
    expect(isEmail("  a@b.co  ")).toBe(true);
  });
});

describe("normalizeEmail", () => {
  it("lowercases and trims", () => {
    expect(normalizeEmail("  Someone@Example.COM ")).toBe("someone@example.com");
  });
});

describe("classifyIdentifier", () => {
  it("classifies a valid email (lowercased/trimmed)", () => {
    expect(classifyIdentifier("  Someone@Example.COM ")).toEqual({
      channel: "email",
      value: "someone@example.com",
    });
  });
  it("classifies a valid phone as sms in E.164", () => {
    expect(classifyIdentifier("720-555-0147")).toEqual({
      channel: "sms",
      value: "+17205550147",
    });
  });
  it("returns null for garbage", () => {
    expect(classifyIdentifier("nonsense")).toBeNull();
  });
});

describe("hashOtp", () => {
  beforeAll(() => {
    process.env.AUTH_SECRET = "test-secret";
  });
  it("is deterministic for the same code + secret", () => {
    expect(hashOtp("123456")).toBe(hashOtp("123456"));
  });
  it("differs for different codes", () => {
    expect(hashOtp("123456")).not.toBe(hashOtp("654321"));
  });
});

describe("generateOtp", () => {
  it("always returns a 6-digit zero-padded string", () => {
    for (let i = 0; i < 1000; i++) {
      const code = generateOtp();
      expect(code).toMatch(/^\d{6}$/);
    }
  });
});

describe("evaluateOtp (verify-flow edge cases)", () => {
  beforeAll(() => {
    process.env.AUTH_SECRET = "test-secret";
  });

  const CODE = "123456";
  const now = new Date("2026-08-25T12:00:00Z");

  /** Build a live, correct stored row that verifies OK by default. */
  function liveOtp(overrides: Partial<StoredOtp> = {}): StoredOtp {
    return {
      codeHash: hashOtp(CODE),
      attempts: 0,
      expiresAt: new Date(now.getTime() + 5 * 60 * 1000), // 5 min ahead
      consumedAt: null,
      ...overrides,
    };
  }

  it("accepts a correct, live, unconsumed code", () => {
    expect(evaluateOtp(CODE, liveOtp(), now)).toEqual({ status: "ok" });
  });

  it("strips non-digits from the submitted code before comparing", () => {
    expect(evaluateOtp("123-456", liveOtp(), now)).toEqual({ status: "ok" });
  });

  it("rejects a non-6-digit code as bad_format (no DB row needed)", () => {
    expect(evaluateOtp("123", liveOtp(), now).status).toBe("bad_format");
    expect(evaluateOtp("1234567", liveOtp(), now).status).toBe("bad_format");
    expect(evaluateOtp("", liveOtp(), now).status).toBe("bad_format");
  });

  it("treats a missing row as expired", () => {
    expect(evaluateOtp(CODE, null, now).status).toBe("expired");
    expect(evaluateOtp(CODE, undefined, now).status).toBe("expired");
  });

  it("treats an already-consumed code as expired (no reuse)", () => {
    const consumed = liveOtp({ consumedAt: new Date(now.getTime() - 60_000) });
    expect(evaluateOtp(CODE, consumed, now).status).toBe("expired");
  });

  it("treats a past-TTL code as expired even if otherwise correct", () => {
    const expired = liveOtp({ expiresAt: new Date(now.getTime() - 1000) });
    expect(evaluateOtp(CODE, expired, now).status).toBe("expired");
  });

  it("returns wrong for an incorrect code on a live row", () => {
    const res = evaluateOtp("000000", liveOtp(), now);
    expect(res.status).toBe("wrong");
  });

  it("locks out once attempts reach OTP_MAX_ATTEMPTS, before checking the code", () => {
    // Even the CORRECT code is refused once the counter hits the cap.
    const maxed = liveOtp({ attempts: OTP_MAX_ATTEMPTS });
    expect(evaluateOtp(CODE, maxed, now).status).toBe("locked");
  });

  it("still allows the correct code on the attempt just before the cap", () => {
    const almost = liveOtp({ attempts: OTP_MAX_ATTEMPTS - 1 });
    expect(evaluateOtp(CODE, almost, now).status).toBe("ok");
  });

  it("checks lockout before expiry (locked row past TTL reports locked)", () => {
    const lockedAndExpired = liveOtp({
      attempts: OTP_MAX_ATTEMPTS,
      expiresAt: new Date(now.getTime() - 1000),
    });
    expect(evaluateOtp(CODE, lockedAndExpired, now).status).toBe("locked");
  });

  it("checks consumed before lockout (consumed maxed row reports expired)", () => {
    const consumedMaxed = liveOtp({
      attempts: OTP_MAX_ATTEMPTS,
      consumedAt: new Date(now.getTime() - 60_000),
    });
    expect(evaluateOtp(CODE, consumedMaxed, now).status).toBe("expired");
  });
});
