import { renderHook } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";

import type { ListConfig } from "./list-params";
import { useListState } from "./use-list-state";

const nav = vi.hoisted(() => ({
  replace: vi.fn(),
  pathname: "/work-orders",
  search: "",
}));
vi.mock("next/navigation", () => ({
  useRouter: () => ({ replace: nav.replace }),
  usePathname: () => nav.pathname,
  useSearchParams: () => new URLSearchParams(nav.search),
}));

const config: ListConfig = {
  filters: ["search", "status"],
  sorts: ["number", "created_at"],
  defaultSort: "-created_at",
};

beforeEach(() => {
  nav.replace.mockReset();
  nav.pathname = "/work-orders";
  nav.search = "";
});

describe("useListState", () => {
  it("reads the state and the API query from the URL", () => {
    nav.search = "page=2&status=open,waiting&sort=number";
    const { result } = renderHook(() => useListState(config));

    expect(result.current.state).toMatchObject({
      page: 2,
      sort: "number",
      filters: { status: "open,waiting" },
    });
    expect(result.current.apiQuery).toEqual({
      page: 2,
      per_page: 25,
      sort: "number",
      status: "open,waiting",
    });
    expect(result.current.hasFilters).toBe(true);
  });

  it("writes a change to the URL with replace, without scrolling, resetting the page and keeping view=board", () => {
    nav.search = "view=board&page=3";
    const { result } = renderHook(() => useListState(config));

    result.current.update({ filters: { search: "padaria" } });

    expect(nav.replace).toHaveBeenCalledWith(
      "/work-orders?view=board&search=padaria",
      { scroll: false },
    );
  });

  it("clears every filter and goes back to the plain URL", () => {
    nav.search = "status=open&search=ana&page=2";
    const { result } = renderHook(() => useListState(config));

    result.current.clearFilters();

    expect(nav.replace).toHaveBeenCalledWith("/work-orders", { scroll: false });
  });
});
