// @vitest-environment node
import { afterEach, describe, expect, it, vi } from "vitest";

import { publicOrigin } from "./public-origin";

describe("publicOrigin", () => {
  afterEach(() => {
    vi.unstubAllEnvs();
  });

  it("picks the configured origin that matches the scheme and host the edge reported", () => {
    vi.stubEnv(
      "WEB_PUBLIC_ORIGINS",
      "http://localhost:8088, https://localhost:8443/",
    );

    expect(publicOrigin("https", "localhost:8443")).toBe(
      "https://localhost:8443",
    );
    expect(publicOrigin("http", "localhost:8088")).toBe(
      "http://localhost:8088",
    );
  });

  it("an unknown host never becomes the origin", () => {
    vi.stubEnv(
      "WEB_PUBLIC_ORIGINS",
      "http://localhost:8088,https://localhost:8443",
    );

    expect(publicOrigin("https", "evil.example")).toBe(
      "https://localhost:8443",
    );
    expect(publicOrigin("http", "evil.example")).toBe("http://localhost:8088");
    expect(publicOrigin(null, null)).toBe("http://localhost:8088");
  });

  it("fails without configuration", () => {
    vi.stubEnv("WEB_PUBLIC_ORIGINS", "");

    expect(() => publicOrigin("http", "localhost")).toThrow(
      /WEB_PUBLIC_ORIGINS/,
    );
  });
});
