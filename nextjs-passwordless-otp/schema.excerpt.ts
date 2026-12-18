// Excerpt from src/db/schema.ts (Drizzle ORM, Postgres). Only the OTP table is shown.
import { pgTable, pgEnum, uuid, text, timestamp, integer, index } from "drizzle-orm/pg-core";
import { users } from "./schema";

export const otpChannelEnum = pgEnum("otp_channel", ["email", "sms"]);

// OTP codes (short-lived login codes, hashed)
// ---------------------------------------------------------------------------
export const otpCodes = pgTable(
  "otp_codes",
  {
    id: uuid("id").primaryKey().defaultRandom(),
    userId: uuid("user_id")
      .notNull()
      .references(() => users.id, { onDelete: "cascade" }),
    channel: otpChannelEnum("channel").notNull(),
    codeHash: text("code_hash").notNull(), // never store the plaintext code
    expiresAt: timestamp("expires_at", { withTimezone: true }).notNull(),
    consumedAt: timestamp("consumed_at", { withTimezone: true }),
    attempts: integer("attempts").notNull().default(0),
    createdAt: timestamp("created_at", { withTimezone: true }).notNull().defaultNow(),
  },
  (t) => [index("otp_user_idx").on(t.userId)],
);
