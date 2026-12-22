import { api } from "./request";
import type { Schemas, PathsWith, RequestOptions, ResponseBody } from "./types";

// Typed readers for the two kinds of list of the contract (conventions.md 4): the offset page of the cadastros and the
// order list, and the cursor page of the timelines, comments and board columns. The path decides the item type.

type Body<P extends PathsWith<"get">> = ResponseBody<P, "get">;

/** Paths of the contract whose success body is an offset page (`data`, `meta.page`, `links`). */
export type PagedPath = {
  [P in PathsWith<"get">]: Body<P> extends {
    data: unknown[];
    meta: { page: number };
  }
    ? P
    : never;
}[PathsWith<"get">];

/** Paths whose success body is a cursor page (`data`, `meta.has_more`). */
export type CursorPath = {
  [P in PathsWith<"get">]: Body<P> extends {
    data: unknown[];
    meta: { has_more: boolean };
  }
    ? P
    : never;
}[PathsWith<"get">];

type ItemOf<P extends PathsWith<"get">> =
  Body<P> extends { data: (infer Item)[] } ? Item : never;

type QueryOf<P extends PathsWith<"get">> =
  RequestOptions<P, "get"> extends { query?: infer Q } ? Q : never;

type PathParamsOf<P extends PathsWith<"get">> =
  RequestOptions<P, "get"> extends { path: infer V } ? { path: V } : object;

export type ListRequest<P extends PathsWith<"get">> = {
  query?: QueryOf<P>;
  signal?: AbortSignal;
} & PathParamsOf<P>;

export type PageResult<P extends PagedPath> = {
  items: ItemOf<P>[];
  meta: Schemas["PageMeta"];
  links: Schemas["PageLinks"];
  requestId: string | null;
};

export type CursorResult<P extends CursorPath> = {
  items: ItemOf<P>[];
  meta: Schemas["CursorMeta"];
  requestId: string | null;
};

// One loose door to the typed client: the generics above already tie the path to the body, the call itself only moves bytes
const get = api.get as unknown as (
  path: string,
  options?: unknown,
) => Promise<{ data: unknown; requestId: string | null }>;

/** GET of an offset list: `page`, `per_page`, `sort` and the filters go in `query`. Errors are ApiError (see errors.ts). */
export async function fetchPage<P extends PagedPath>(
  path: P,
  request: ListRequest<P> = {} as ListRequest<P>,
): Promise<PageResult<P>> {
  const { data, requestId } = await get(path, request);
  const body = data as {
    data: ItemOf<P>[];
    meta: Schemas["PageMeta"];
    links: Schemas["PageLinks"];
  };
  return { items: body.data, meta: body.meta, links: body.links, requestId };
}

/** GET of a cursor list: `limit` and `cursor` go in `query`; the next page is `meta.next_cursor`. */
export async function fetchCursorPage<P extends CursorPath>(
  path: P,
  request: ListRequest<P> = {} as ListRequest<P>,
): Promise<CursorResult<P>> {
  const { data, requestId } = await get(path, request);
  const body = data as { data: ItemOf<P>[]; meta: Schemas["CursorMeta"] };
  return { items: body.data, meta: body.meta, requestId };
}
