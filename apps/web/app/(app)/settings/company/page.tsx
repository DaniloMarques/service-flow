import type { Metadata } from "next";

import { CompanyPage } from "@/features/company";

export const metadata: Metadata = { title: "Configurações da empresa" };

export default function Company() {
  return <CompanyPage />;
}
