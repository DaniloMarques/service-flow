import { notFound } from "next/navigation";

import {
  findPlaceholder,
  ForbiddenPage,
  PlaceholderPage,
} from "@/features/shell";

import { readSession } from "@/shared/session/server";

// Destinations of the menu whose screens do not exist yet render an honest placeholder inside the shell. Anything else
// is a 404 (SCR-23, inside the shell); a known destination that the role may not open is SCR-24 (FLW-14).
export default async function CatchAllPage({
  params,
}: PageProps<"/[...slug]">) {
  const { slug } = await params;
  const pathname = `/${slug.map(decodeURIComponent).join("/")}`;
  const placeholder = findPlaceholder(pathname);
  if (!placeholder) notFound();

  const session = await readSession();
  const role =
    session.status === "authenticated" ? session.me.membership.role_key : "";
  if (!(placeholder.roles as readonly string[]).includes(role))
    return <ForbiddenPage />;

  return <PlaceholderPage title={placeholder.title} />;
}
