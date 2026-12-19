"use client";

import * as React from "react";
import { useQuery } from "@tanstack/react-query";
import { usePathname } from "next/navigation";

import { api, configureApiClient, type Me } from "@/shared/api-client";

import { goToAuthScreen } from "./auth-redirect";
import { createSessionStore, type SessionStore } from "./store";
import { SessionWarning } from "./session-warning";

export type SessionBootstrap = {
  me: Me;
  /** Server clock when `me` was read (ms), so the timer ignores a wrong computer clock */
  serverNow: number;
};

type SessionContextValue = {
  me: Me;
  store: SessionStore;
  /** BR-PER-01: hides what the API would refuse; the API still decides */
  can: (permission: string) => boolean;
};

const SessionContext = React.createContext<SessionContextValue | null>(null);

export const SESSION_QUERY_KEY = ["session", "me"] as const;

/**
 * Holds the user, company, role and permissions read by the access guard on the server (the bootstrap of ADR-0013
 * D-C) and the timer of the session warning. No refetch on focus or reconnect: GET /auth/me renews the inactivity time,
 * so it is never polled.
 */
export function SessionProvider({
  bootstrap,
  children,
}: {
  bootstrap: SessionBootstrap;
  children: React.ReactNode;
}) {
  const [store] = React.useState(() =>
    createSessionStore(bootstrap.me.session, bootstrap.serverNow),
  );

  const { data: me } = useQuery({
    queryKey: SESSION_QUERY_KEY,
    queryFn: async () => (await api.get("/auth/me")).data.data,
    initialData: bootstrap.me,
    staleTime: Number.POSITIVE_INFINITY,
    refetchOnWindowFocus: false,
    refetchOnReconnect: false,
    retry: false,
  });

  React.useEffect(
    () =>
      configureApiClient({
        onSessionHeaders: (headers) =>
          store.applyHeaders(headers.idleExpiresAt, headers.absoluteExpiresAt),
        // Inside the signed in shell a plain `unauthenticated` means the session ended: a mutation sent after the
        // server lost the session is answered 419 first (CSRF before auth), the client renews the cookie and
        // repeats, and the repeat finds no session and no `session_expired` left to report (it is answered once).
        onAuthFailure: (code) =>
          goToAuthScreen(code === "unauthenticated" ? "session_expired" : code),
      }),
    [store],
  );

  // Each navigation passes through the guard, which renews the inactivity time on the server
  const pathname = usePathname();
  const lastPathname = React.useRef(pathname);
  React.useEffect(() => {
    if (lastPathname.current === pathname) return;
    lastPathname.current = pathname;
    store.touchActivity();
  }, [pathname, store]);

  const value = React.useMemo<SessionContextValue>(
    () => ({ me, store, can: (permission) => permission in me.permissions }),
    [me, store],
  );

  return (
    <SessionContext value={value}>
      {children}
      <SessionWarning store={store} />
    </SessionContext>
  );
}

export function useSession(): SessionContextValue {
  const context = React.useContext(SessionContext);
  if (!context)
    throw new Error("useSession must be used inside SessionProvider");
  return context;
}
