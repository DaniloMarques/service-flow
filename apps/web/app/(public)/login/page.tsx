import type { Metadata } from "next";

import { LoginForm, type LoginNotice } from "@/features/auth";
import { m } from "@/shared/i18n";
import { safeNextPath } from "@/shared/lib/safe-next";

export const metadata: Metadata = { title: "Entrar" };

export default async function LoginPage({ searchParams }: PageProps<"/login">) {
  const query = await searchParams;
  const next = safeNextPath(
    typeof query.next === "string" ? query.next : undefined,
  );
  const notice: LoginNotice | undefined =
    query.reset === "done"
      ? {
          tone: "success",
          title: m.login.resetDoneTitle,
          body: m.login.resetDoneBody,
        }
      : undefined;

  return <LoginForm next={next} notice={notice} />;
}
