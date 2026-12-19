import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { render, type RenderResult } from "@testing-library/react";
import * as React from "react";

import type { Me } from "@/shared/api-client";
import { SessionProvider } from "@/shared/session";
import { ToastProvider } from "@/shared/ui/toast";

import { makeMe } from "./fixtures";

function Providers({ children }: { children: React.ReactNode }) {
  const [client] = React.useState(
    () =>
      new QueryClient({
        defaultOptions: {
          queries: { retry: false },
          mutations: { retry: false },
        },
      }),
  );
  return (
    <QueryClientProvider client={client}>
      <ToastProvider>{children}</ToastProvider>
    </QueryClientProvider>
  );
}

/** Public screens: query client and toasts, as in app/providers.tsx. */
export function renderScreen(ui: React.ReactElement): RenderResult {
  return render(ui, { wrapper: Providers });
}

/** Authenticated screens: the same plus the session provider the layout of (app) renders. */
export function renderSession(
  ui: React.ReactElement,
  me: Me = makeMe(),
): RenderResult {
  return render(
    <Providers>
      <SessionProvider bootstrap={{ me, serverNow: Date.now() }}>
        {ui}
      </SessionProvider>
    </Providers>,
  );
}
