import type { Metadata } from "next";

import { TechniciansPage } from "@/features/workforce";

export const metadata: Metadata = { title: "Técnicos" };

export default function Technicians() {
  return <TechniciansPage />;
}
