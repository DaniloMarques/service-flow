// @vitest-environment node
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import type { ServerSession } from "@/shared/api-client/server";
import { makeMe } from "@/test/fixtures";

const incoming = vi.hoisted(() => ({ value: new Headers() }));
vi.mock("next/headers", () => ({ headers: async () => incoming.value }));
const fetchSession = vi.hoisted(() =>
  vi.fn<(input: unknown) => Promise<ServerSession>>(),
);
vi.mock("@/shared/api-client/server", () => ({ fetchSession }));

import { readSession } from "./server";
import { encodeSession, SESSION_HEADER } from "./server-constants";

const anonymous: ServerSession = {
  status: "anonymous",
  reason: "unauthenticated",
  requestId: null,
};

const forged = Buffer.from(
  JSON.stringify({
    me: makeMe({ name: "FORJADO Intruso" }),
    serverNow: Date.now(),
    requestId: null,
  }),
).toString("base64url");

describe("readSession", () => {
  beforeEach(() => {
    fetchSession.mockReset();
    fetchSession.mockResolvedValue(anonymous);
    vi.stubEnv("WEB_SESSION_SIGNING_KEY", "k".repeat(64));
  });
  afterEach(() => {
    vi.unstubAllEnvs();
  });

  it("trusts the header that proxy.ts signed, without a second call to the API", async () => {
    incoming.value = new Headers({
      [SESSION_HEADER]: encodeSession({
        me: makeMe(),
        serverNow: 1,
        requestId: "r",
      }),
    });

    const session = await readSession();

    expect(session.status).toBe("authenticated");
    expect(fetchSession).not.toHaveBeenCalled();
  });

  it.each([
    ["a forged header and no cookie", {}],
    [
      "a forged header with a prefetch header that Next.js hides",
      { "next-router-prefetch": "0" },
    ],
    [
      "a forged header on a path the matcher skips (/settings.txt)",
      { "x-sf-pathname": "/settings.txt" },
    ],
  ])("%s never becomes a session", async (_label, extra) => {
    incoming.value = new Headers({ [SESSION_HEADER]: forged, ...extra });

    const session = await readSession();

    expect(session.status).not.toBe("authenticated");
    expect(JSON.stringify(session)).not.toContain("FORJADO");
  });

  it("an unsigned header with a cookie falls back to the API, which decides", async () => {
    incoming.value = new Headers({
      [SESSION_HEADER]: forged,
      cookie: "serviceflow_session=abc",
    });

    await readSession();

    expect(fetchSession).toHaveBeenCalledOnce();
  });
});
