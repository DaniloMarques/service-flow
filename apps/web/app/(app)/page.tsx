import { redirect } from "next/navigation";

import { homeFor } from "@/shared/lib/routes";
import { readSession } from "@/shared/session/server";

// "/" is not a screen: it sends the user to the first screen of the role
export default async function RootPage() {
  const session = await readSession();
  redirect(
    session.status === "authenticated"
      ? homeFor(session.me.membership.role_key)
      : "/login",
  );
}
