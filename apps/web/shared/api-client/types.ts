import type { components, paths } from "./schema";

export type Schemas = components["schemas"];
export type Me = Schemas["Me"];
export type SessionInfo = Schemas["SessionInfo"];

export type HttpMethod = "get" | "post" | "put" | "patch" | "delete";

/** Paths of the generated contract that accept the method. */
export type PathsWith<M extends HttpMethod> = {
  [P in keyof paths]: NonNullable<paths[P][M]> extends never ? never : P;
}[keyof paths];

type Operation<P extends keyof paths, M extends HttpMethod> = NonNullable<
  paths[P][M]
>;

type JsonContent<T> = T extends { content: { "application/json": infer B } }
  ? B
  : undefined;

type SuccessStatus = 200 | 201 | 202 | 204;

/** Body of the success response (the envelope, as the contract defines it). */
export type ResponseBody<P extends keyof paths, M extends HttpMethod> =
  Operation<P, M> extends { responses: infer R }
    ? {
        [K in keyof R & SuccessStatus]: JsonContent<R[K]>;
      }[keyof R & SuccessStatus]
    : never;

export type RequestBody<P extends keyof paths, M extends HttpMethod> =
  Operation<P, M> extends { requestBody?: infer B }
    ? JsonContent<NonNullable<B>>
    : never;

type ParamsOf<
  P extends keyof paths,
  M extends HttpMethod,
  K extends "path" | "query",
> =
  Operation<P, M> extends { parameters: infer Params }
    ? Params extends { [Key in K]?: infer V }
      ? NonNullable<V>
      : never
    : never;

type OptionalIfEmpty<K extends string, V> = [V] extends [never]
  ? { [Key in K]?: undefined }
  : { [Key in K]: V };

export type RequestOptions<P extends keyof paths, M extends HttpMethod> = {
  headers?: Record<string, string>;
  signal?: AbortSignal;
  /** Reuse the same key when a form is sent again (conventions.md section 10). */
  idempotencyKey?: string;
} & ([RequestBody<P, M>] extends [never]
  ? object
  : { body: RequestBody<P, M> }) &
  ([ParamsOf<P, M, "path">] extends [never]
    ? object
    : OptionalIfEmpty<"path", ParamsOf<P, M, "path">>) &
  ([ParamsOf<P, M, "query">] extends [never]
    ? object
    : { query?: ParamsOf<P, M, "query"> });

export type ApiResult<T> = {
  status: number;
  data: T;
  /** `X-Request-Id`, for support */
  requestId: string | null;
  headers: Headers;
};
