import { act, screen } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";

import { api } from "@/shared/api-client";
import { json, makeMe } from "@/test/fixtures";
import { renderSession } from "@/test/render";

import { resetAuthRedirect } from "./auth-redirect";
import { useSession } from "./session-provider";

const hardNavigate = vi.hoisted(() => vi.fn());
vi.mock("@/shared/lib/navigate", () => ({ hardNavigate }));
vi.mock("next/navigation", () => ({
  usePathname: () => "/account",
  useSearchParams: () => new URLSearchParams(),
}));

afterEach(() => {
  vi.unstubAllGlobals();
  hardNavigate.mockReset();
  resetAuthRedirect();
});

function Probe() {
  const { me, can } = useSession();
  return (
    <p>
      {me.user.name} | {me.membership.role_key} |{" "}
      {String(can("customers.view"))} | {String(can("users.manage"))}
    </p>
  );
}

describe("session provider", () => {
  it("gives the bootstrap data and the permission helper to the client components, without calling the API", () => {
    const fetchMock = vi.fn();
    vi.stubGlobal("fetch", fetchMock);

    renderSession(
      <Probe />,
      makeMe({ role: "dispatcher", permissions: { "customers.view": "all" } }),
    );

    expect(
      screen.getByText("Marta Oliveira | dispatcher | true | false"),
    ).toBeInTheDocument();
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it("a 401 session_expired from any call sends the user to the expired screen with the way back", async () => {
    vi.stubGlobal(
      "fetch",
      vi.fn(
        async () =>
          new Response(JSON.stringify({ code: "session_expired" }), {
            status: 401,
            headers: { "content-type": "application/problem+json" },
          }),
      ),
    );
    renderSession(<Probe />);

    await act(async () => {
      await api.get("/auth/me").catch(() => undefined);
    });

    expect(hardNavigate).toHaveBeenCalledTimes(1);
    const target = hardNavigate.mock.calls[0]?.[0] as string;
    expect(target.startsWith("/session-expired?next=")).toBe(true);
  });

  it("a plain unauthenticated inside the shell is shown as an expired session (the 419 then 401 case)", async () => {
    vi.stubGlobal(
      "fetch",
      vi.fn(async () =>
        json(
          401,
          { code: "unauthenticated" },
          { "content-type": "application/problem+json" },
        ),
      ),
    );
    renderSession(<Probe />);

    await act(async () => {
      await api.get("/auth/me").catch(() => undefined);
    });

    expect(
      (hardNavigate.mock.calls[0]?.[0] as string).startsWith(
        "/session-expired?next=",
      ),
    ).toBe(true);
  });

  it("does not redirect twice when several calls fail together", async () => {
    vi.stubGlobal(
      "fetch",
      vi.fn(async () =>
        json(
          401,
          { code: "session_revoked" },
          { "content-type": "application/problem+json" },
        ),
      ),
    );
    renderSession(<Probe />);

    await act(async () => {
      await Promise.all([
        api.get("/auth/me").catch(() => undefined),
        api.get("/auth/me").catch(() => undefined),
      ]);
    });

    expect(hardNavigate).toHaveBeenCalledTimes(1);
    expect(
      (hardNavigate.mock.calls[0]?.[0] as string).startsWith(
        "/session-revoked?next=",
      ),
    ).toBe(true);
  });
});
