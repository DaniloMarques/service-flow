import type { Metadata } from "next";

import { m } from "@/shared/i18n";
import { StatusPage } from "@/shared/patterns";

import { RetryButton } from "./retry-button";

export const metadata: Metadata = { title: "Serviço indisponível" };

// The access guard cannot reach the API (proxy.ts rewrites here with status 503). The user is not sent to the login:
// being unable to check the session is not the same as having no session.
export default function ServiceUnavailablePage() {
  return (
    <StatusPage title={m.errors.unavailableTitle} action={<RetryButton />}>
      {m.errors.unavailableBody}
    </StatusPage>
  );
}
