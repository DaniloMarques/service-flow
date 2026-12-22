// The state of a list lives in the URL: a link
// can be shared, the back button works, and a reload keeps the view. These are the pure functions; use-list-state.ts is
// the hook over next/navigation. A value in the URL that the list does not accept is ignored, never trusted.

export type ListConfig = {
  /** Names of the flat filters of the list (conventions.md 5): "search", "status", "include_archived"... */
  filters: readonly string[];
  /** Fields `sort` may name, as the contract lists them for the operation */
  sorts: readonly string[];
  /** Default `sort`, for example "-created_at" */
  defaultSort: string;
  perPageOptions?: readonly number[];
};

export type ListState = {
  page: number;
  perPage: number;
  /** "field" or "-field" */
  sort: string;
  filters: Record<string, string>;
};

export const DEFAULT_PER_PAGE_OPTIONS = [25, 50, 100] as const;

const MAX_PAGE = 1_000_000;

export function perPageOptions(config: ListConfig): readonly number[] {
  return config.perPageOptions ?? DEFAULT_PER_PAGE_OPTIONS;
}

export function defaultListState(config: ListConfig): ListState {
  return {
    page: 1,
    perPage: perPageOptions(config)[0] ?? 25,
    sort: config.defaultSort,
    filters: {},
  };
}

function positiveInt(value: string | null): number | null {
  if (value === null || !/^\d+$/.test(value)) return null;
  const number = Number(value);
  return number >= 1 && number <= MAX_PAGE ? number : null;
}

export function parseListState(
  params: URLSearchParams,
  config: ListConfig,
): ListState {
  const initial = defaultListState(config);

  const perPage = positiveInt(params.get("per_page"));
  const sort = params.get("sort");
  const sortField = sort?.replace(/^-/, "") ?? "";

  const filters: Record<string, string> = {};
  for (const name of config.filters) {
    const value = params.get(name)?.trim();
    if (value) filters[name] = value;
  }

  return {
    page: positiveInt(params.get("page")) ?? initial.page,
    perPage:
      perPage !== null && perPageOptions(config).includes(perPage)
        ? perPage
        : initial.perPage,
    sort: sort && config.sorts.includes(sortField) ? sort : initial.sort,
    filters,
  };
}

/**
 * The query string for the URL: the state over the parameters that are not the list's own (`view=board` stays), with the
 * defaults left out so that the plain list has the plain URL.
 */
export function listStateToSearch(
  state: ListState,
  config: ListConfig,
  current: URLSearchParams = new URLSearchParams(),
): string {
  const initial = defaultListState(config);
  const next = new URLSearchParams(current);
  for (const name of ["page", "per_page", "sort", ...config.filters])
    next.delete(name);

  if (state.page !== initial.page) next.set("page", String(state.page));
  if (state.perPage !== initial.perPage)
    next.set("per_page", String(state.perPage));
  if (state.sort !== initial.sort) next.set("sort", state.sort);
  for (const name of config.filters) {
    const value = state.filters[name];
    if (value) next.set(name, value);
  }

  const text = next.toString();
  return text ? `?${text}` : "";
}

/** The query of the API call (conventions.md 4 and 5): always page, per_page and sort, the filters that have a value. */
export function listStateToApiQuery(
  state: ListState,
): Record<string, string | number> {
  return {
    page: state.page,
    per_page: state.perPage,
    sort: state.sort,
    ...state.filters,
  };
}

/** Changing the filters, the order or the page size sends the user back to page 1 (the old page may not exist anymore). */
export function patchListState(
  state: ListState,
  patch: Partial<Omit<ListState, "filters">> & {
    filters?: Record<string, string | null | undefined>;
  },
): ListState {
  const filters = { ...state.filters };
  for (const [name, value] of Object.entries(patch.filters ?? {})) {
    if (value) filters[name] = value;
    else delete filters[name];
  }

  const resets =
    patch.filters !== undefined ||
    patch.sort !== undefined ||
    patch.perPage !== undefined;

  return {
    page: patch.page ?? (resets ? 1 : state.page),
    perPage: patch.perPage ?? state.perPage,
    sort: patch.sort ?? state.sort,
    filters,
  };
}

/** Next `sort` after a click on a column header: ascending first, then descending, then ascending again. */
export function nextSort(current: string, field: string): string {
  return current === field ? `-${field}` : field;
}

export function sortDirection(
  current: string,
  field: string,
): "ascending" | "descending" | null {
  if (current === field) return "ascending";
  if (current === `-${field}`) return "descending";
  return null;
}
