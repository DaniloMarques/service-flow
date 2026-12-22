import type { Metadata } from "next";

import { CustomersPage } from "@/features/customers";

export const metadata: Metadata = { title: "Clientes" };

export default function Customers() {
  return <CustomersPage />;
}
