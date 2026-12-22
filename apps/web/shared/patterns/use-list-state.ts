"use client";

import * as React from "react";
import { usePathname, useRouter, useSearchParams } from "next/navigation";

import {
  listStateToApiQuery,
  listStateToSearch,
  parseListState,
  patchListState,
  type ListConfig,
  type ListState,
} from "./list-params";

/**
 * The state of a list, read from and written to the URL. `update` replaces the history entry (a keystroke in the search
 * box must not fill the back button) and keeps the scroll position.
 */
export function useListState(config: ListConfig) {
  const router = useRouter();
  const pathname = usePathname();
  const params = useSearchParams();

  const state = React.useMemo(
    () => parseListState(new URLSearchParams(params.toString()), config),
    [params, config],
  );

  const update = React.useCallback(
    (patch: Parameters<typeof patchListState>[1]) => {
      const next = patchListState(state, patch);
      router.replace(
        `${pathname}${listStateToSearch(next, config, new URLSearchParams(params.toString()))}`,
        { scroll: false },
      );
    },
    [state, router, pathname, config, params],
  );

  const clearFilters = React.useCallback(() => {
    update({
      filters: Object.fromEntries(
        Object.keys(state.filters).map((name) => [name, null]),
      ),
    });
  }, [state.filters, update]);

  return {
    state,
    apiQuery: React.useMemo(() => listStateToApiQuery(state), [state]),
    update,
    clearFilters,
    hasFilters: Object.keys(state.filters).length > 0,
  };
}

export type { ListState };
