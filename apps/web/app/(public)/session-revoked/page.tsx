import type { Metadata } from "next";

import { LoginForm } from "@/features/auth";
import { m } from "@/shared/i18n";
import { safeNextPath } from "@/shared/lib/safe-next";

export const metadata: Metadata = { title: "Sessão encerrada" };

// FLW-14: the access was removed or the password changed elsewhere. A different message from the expired session.
export default async function SessionRevokedPage({
  searchParams,
}: PageProps<"/session-revoked">) {
  const query = await searchParams;
  const next = safeNextPath(
    typeof query.next === "string" ? query.next : undefined,
  );

  return (
    <LoginForm
      next={next}
      notice={{
        tone: "warning",
        title: m.login.revokedTitle,
        body: m.login.revokedBody,
      }}
    />
  );
}
