import type { Metadata } from "next";

import { CatalogPage } from "@/features/catalog";

export const metadata: Metadata = { title: "Serviços" };

export default function Services() {
  return <CatalogPage />;
}
