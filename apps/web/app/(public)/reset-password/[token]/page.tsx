import type { Metadata } from "next";

import { ResetPasswordForm } from "@/features/auth";

export const metadata: Metadata = {
  title: "Definir nova senha",
  // The token is in the URL: never send it as a referrer, never index it
  referrer: "no-referrer",
  robots: { index: false },
};

export default async function ResetPasswordPage({
  params,
  searchParams,
}: PageProps<"/reset-password/[token]">) {
  const { token } = await params;
  const query = await searchParams;
  const email =
    typeof query.email === "string" && query.email !== "" ? query.email : null;

  return <ResetPasswordForm token={token} email={email} />;
}
