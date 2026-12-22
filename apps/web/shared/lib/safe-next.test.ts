import { describe, expect, it } from "vitest";

import { safeNextPath } from "./safe-next";

describe("safeNextPath (the way back after signing in)", () => {
  it.each([
    "/dashboard",
    "/account",
    "/work-orders?view=board",
    "/work-orders/0193a5c2?tab=history#top",
    "/settings/users",
  ])("accepts the internal path %s", (path) => {
    expect(safeNextPath(path)).toBe(path);
  });

  it.each([
    ["scheme relative", "//evil.example"],
    ["absolute http", "http://evil.example/x"],
    ["absolute https", "https://evil.example"],
    ["javascript scheme", "javascript:alert(1)"],
    ["backslash host", "/\\evil.example"],
    ["tab inside", "/\t/evil.example"],
    ["newline inside", "/\n/evil.example"],
    ["no leading slash", "dashboard"],
    ["empty", ""],
    ["too long", `/${"a".repeat(600)}`],
    ["back to the login", "/login"],
    ["back to the login with a query", "/login?next=/x"],
    ["back to the expired screen", "/session-expired"],
    ["back to the reset screen", "/reset-password/abc"],
    ["back to an invitation link", "/invite/abc"],
  ])("drops %s", (_label, value) => {
    expect(safeNextPath(value)).toBeNull();
  });

  it("drops anything that is not a string", () => {
    expect(safeNextPath(undefined)).toBeNull();
    expect(safeNextPath(null)).toBeNull();
    expect(safeNextPath(["/a"])).toBeNull();
  });
});
