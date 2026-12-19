import { render, screen } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";

import { ApiStatus } from "./api-status";

function mockFetch(implementation: () => Promise<Response>) {
  const fetchMock = vi.fn(implementation);
  vi.stubGlobal("fetch", fetchMock);
  return fetchMock;
}

describe("ApiStatus", () => {
  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it("shows the ready state when /api/health/ready answers 200", async () => {
    const fetchMock = mockFetch(() =>
      Promise.resolve(Response.json({ data: { status: "ok" } })),
    );

    render(<ApiStatus />);

    expect(await screen.findByText("API pronta")).toBeInTheDocument();
    expect(fetchMock).toHaveBeenCalledWith(
      "/api/health/ready",
      expect.objectContaining({ cache: "no-store" }),
    );
  });

  it("shows the unavailable state on a 503", async () => {
    mockFetch(() => Promise.resolve(new Response(null, { status: 503 })));

    render(<ApiStatus />);

    expect(await screen.findByText("API indisponível")).toBeInTheDocument();
  });

  it("shows the unavailable state when the network fails", async () => {
    mockFetch(() => Promise.reject(new TypeError("network down")));

    render(<ApiStatus />);

    expect(await screen.findByText("API indisponível")).toBeInTheDocument();
  });

  it("starts in the checking state", () => {
    mockFetch(() => new Promise<Response>(() => {}));

    render(<ApiStatus />);

    expect(screen.getByRole("status")).toHaveTextContent("Verificando");
  });
});
