import type { Metadata } from "next";

import { LoginForm } from "@/features/auth";
import { m } from "@/shared/i18n";
import { safeNextPath } from "@/shared/lib/safe-next";

export const metadata: Metadata = { title: "Sessão expirada" };

// FLW-14: inactivity or the absolute limit ended the session. The login form comes with the way back to the page.
export default async function SessionExpiredPage({
  searchParams,
}: PageProps<"/session-expired">) {
  const query = await searchParams;
  const next = safeNextPath(
    typeof query.next === "string" ? query.next : undefined,
  );

  return (
    <LoginForm
      next={next}
      notice={{
        tone: "info",
        title: m.login.expiredTitle,
        body: m.login.expiredBody,
      }}
    />
  );
}
