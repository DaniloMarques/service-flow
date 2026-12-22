import type { Metadata } from "next";

import { CustomerFormPage } from "@/features/customers";

export const metadata: Metadata = { title: "Novo cliente" };

export default function NewCustomer() {
  return <CustomerFormPage />;
}
