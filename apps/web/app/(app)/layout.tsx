import { redirect } from "next/navigation";
import { headers } from "next/headers";

import { AppShell } from "@/features/shell";
import { authScreenPath, SessionProvider } from "@/shared/session";
import { PATHNAME_HEADER } from "@/shared/session/server-constants";
import { readSession } from "@/shared/session/server";
import { StatusPage } from "@/shared/patterns";
import { m } from "@/shared/i18n";

// The access guard lives in proxy.ts (it redirects before this renders). This layout reads the session that the proxy
// resolved, hands it to the client provider and renders the shell in the server HTML: no flash of protected content.
export default async function AppLayout({ children }: LayoutProps<"/">) {
  const session = await readSession();

  if (session.status === "anonymous") {
    const pathname = (await headers()).get(PATHNAME_HEADER) ?? "/";
    redirect(authScreenPath(session.reason, pathname));
  }
  if (session.status === "unavailable") {
    return (
      <main className="mx-auto max-w-(--size-layout-page-default) p-6">
        <StatusPage title={m.errors.unavailableTitle} code={session.requestId}>
          {m.errors.unavailableBody}
        </StatusPage>
      </main>
    );
  }

  return (
    <SessionProvider
      bootstrap={{ me: session.me, serverNow: session.serverNow }}
    >
      <AppShell>{children}</AppShell>
    </SessionProvider>
  );
}
