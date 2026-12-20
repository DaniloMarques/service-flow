// @vitest-environment node
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { makeMe } from "@/test/fixtures";

import {
  decodeSession,
  encodeSession,
  type SessionPayload,
} from "./server-constants";

const payload = (name = "Marta Oliveira"): SessionPayload => ({
  me: makeMe({ name }),
  serverNow: 1_800_000_000_000,
  requestId: "req-1",
});

describe("signed session header", () => {
  beforeEach(() => {
    vi.stubEnv("WEB_SESSION_SIGNING_KEY", "a".repeat(64));
  });
  afterEach(() => {
    vi.unstubAllEnvs();
  });

  it("round trips a payload signed by this server", () => {
    const decoded = decodeSession(encodeSession(payload()));

    expect(decoded?.me.user.name).toBe("Marta Oliveira");
    expect(decoded?.requestId).toBe("req-1");
  });

  it("a header with no signature, as a client would forge it, is ignored", () => {
    const forged = Buffer.from(JSON.stringify(payload("FORJADO"))).toString(
      "base64url",
    );

    expect(decodeSession(forged)).toBeNull();
    expect(decodeSession(`${forged}.`)).toBeNull();
    expect(decodeSession(`${forged}.AAAA`)).toBeNull();
  });

  it("a payload swapped under a valid signature is ignored", () => {
    const [, signature] = encodeSession(payload()).split(".");
    const swapped = Buffer.from(JSON.stringify(payload("FORJADO"))).toString(
      "base64url",
    );

    expect(decodeSession(`${swapped}.${signature}`)).toBeNull();
  });

  it("a header signed with another key is ignored", () => {
    const header = encodeSession(payload());
    vi.stubEnv("WEB_SESSION_SIGNING_KEY", "b".repeat(64));

    expect(decodeSession(header)).toBeNull();
  });

  it("without a key nothing is trusted and nothing is signed", () => {
    const header = encodeSession(payload());
    vi.stubEnv("WEB_SESSION_SIGNING_KEY", "");

    expect(decodeSession(header)).toBeNull();
    expect(() => encodeSession(payload())).toThrow(/WEB_SESSION_SIGNING_KEY/);
  });

  it("a short key is refused", () => {
    vi.stubEnv("WEB_SESSION_SIGNING_KEY", "short");

    expect(() => encodeSession(payload())).toThrow(/WEB_SESSION_SIGNING_KEY/);
  });
});
