import type { Metadata } from "next";

import { PlaceholderPage } from "@/features/shell";
import { ApiStatus } from "@/features/system-status";
import { m } from "@/shared/i18n";

export const metadata: Metadata = { title: "Painel" };

// SCR-07 comes later; until then the page says so and shows the API state, which is real.
export default function DashboardPage() {
  return (
    <PlaceholderPage title={m.home.dashboardTitle}>
      <ApiStatus />
    </PlaceholderPage>
  );
}
