import type { Metadata } from "next";

import { InvitePage } from "@/features/invite";

export const metadata: Metadata = {
  title: "Aceitar convite",
  // The token is in the URL: never send it as a referrer, never index it
  referrer: "no-referrer",
  robots: { index: false },
};

export default async function InviteRoute({
  params,
}: PageProps<"/invite/[token]">) {
  const { token } = await params;

  return <InvitePage token={token} />;
}
