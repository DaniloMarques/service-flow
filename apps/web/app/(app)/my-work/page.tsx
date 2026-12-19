import type { Metadata } from "next";

import { PlaceholderPage } from "@/features/shell";
import { m } from "@/shared/i18n";

export const metadata: Metadata = { title: "Minhas ordens" };

// SCR-12 is the first screen of the technician and comes later
export default function MyWorkPage() {
  return <PlaceholderPage title={m.home.myWorkTitle} />;
}
