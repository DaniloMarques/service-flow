import { describe, expect, it } from "vitest";

import {
  listStateToApiQuery,
  listStateToSearch,
  nextSort,
  parseListState,
  patchListState,
  sortDirection,
  type ListConfig,
} from "./list-params";

const config: ListConfig = {
  filters: ["search", "status", "include_archived"],
  sorts: ["number", "created_at", "priority"],
  defaultSort: "-created_at",
};

const parse = (query: string) =>
  parseListState(new URLSearchParams(query), config);

describe("the list state is read from the URL and defaults when it is missing or wrong", () => {
  it("an empty URL is page 1, 25 per page, the default sort, no filters", () => {
    expect(parse("")).toEqual({
      page: 1,
      perPage: 25,
      sort: "-created_at",
      filters: {},
    });
  });

  it("reads page, per_page, sort and the declared filters", () => {
    expect(
      parse(
        "page=3&per_page=50&sort=number&status=open,assigned&search=%20padaria%20",
      ),
    ).toEqual({
      page: 3,
      perPage: 50,
      sort: "number",
      filters: { status: "open,assigned", search: "padaria" },
    });
  });

  it("a descending sort of an allowed field is kept", () => {
    expect(parse("sort=-priority").sort).toBe("-priority");
  });

  it("ignores what the list does not accept instead of trusting the URL", () => {
    const state = parse(
      "page=0&per_page=7&sort=secret&unknown=1&status=&include_archived=true",
    );
    expect(state).toEqual({
      page: 1,
      perPage: 25,
      sort: "-created_at",
      filters: { include_archived: "true" },
    });
    expect(parse("page=-2").page).toBe(1);
    expect(parse("page=1.5").page).toBe(1);
    expect(parse("page=abc").page).toBe(1);
    expect(parse("page=99999999").page).toBe(1);
    expect(parse("per_page=101").perPage).toBe(25);
    expect(parse("sort=-secret").sort).toBe("-created_at");
  });
});

describe("the URL is written without the defaults and keeps what is not the list's", () => {
  it("the default state is the plain URL", () => {
    expect(listStateToSearch(parse(""), config)).toBe("");
  });

  it("writes only what differs from the defaults", () => {
    const state = patchListState(parse(""), {
      page: 2,
      perPage: 50,
      sort: "number",
      filters: { status: "open" },
    });
    // a new page size, sort and filters reset the page unless it is given with them
    expect(listStateToSearch(state, config)).toBe(
      "?page=2&per_page=50&sort=number&status=open",
    );
  });

  it("keeps parameters that the list does not manage (the board view) and drops its own old ones", () => {
    const current = new URLSearchParams("view=board&status=open&page=4");
    const state = patchListState(parseListState(current, config), {
      filters: { status: null },
    });
    expect(listStateToSearch(state, config, current)).toBe("?view=board");
  });

  it("round trips: what is written is read back as the same state", () => {
    const state = patchListState(parse(""), {
      sort: "-priority",
      filters: { search: "ar condicionado", include_archived: "true" },
    });
    const search = listStateToSearch(state, config);
    expect(parseListState(new URLSearchParams(search), config)).toEqual(state);
  });
});

describe("changing the view sends the user back to page 1", () => {
  const onPage3 = parse("page=3");

  it("a filter, a sort or a page size change resets the page", () => {
    expect(patchListState(onPage3, { filters: { status: "open" } }).page).toBe(
      1,
    );
    expect(patchListState(onPage3, { sort: "number" }).page).toBe(1);
    expect(patchListState(onPage3, { perPage: 50 }).page).toBe(1);
  });

  it("a page change keeps the rest", () => {
    const next = patchListState(parse("status=open&sort=number"), { page: 4 });
    expect(next).toMatchObject({
      page: 4,
      sort: "number",
      filters: { status: "open" },
    });
  });

  it("an empty or null filter removes it", () => {
    const next = patchListState(parse("status=open&search=ana"), {
      filters: { status: "", search: null },
    });
    expect(next.filters).toEqual({});
  });
});

describe("the query of the API call and the sort cycle", () => {
  it("sends page, per_page, sort and the filters that have a value", () => {
    expect(listStateToApiQuery(parse("status=open&page=2"))).toEqual({
      page: 2,
      per_page: 25,
      sort: "-created_at",
      status: "open",
    });
  });

  it("a header click goes ascending, then descending, then ascending", () => {
    expect(nextSort("-created_at", "number")).toBe("number");
    expect(nextSort("number", "number")).toBe("-number");
    expect(nextSort("-number", "number")).toBe("number");
  });

  it("reads aria-sort from the sort", () => {
    expect(sortDirection("number", "number")).toBe("ascending");
    expect(sortDirection("-number", "number")).toBe("descending");
    expect(sortDirection("number", "created_at")).toBeNull();
  });
});
