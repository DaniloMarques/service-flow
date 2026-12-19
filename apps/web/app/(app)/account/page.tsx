import type { Metadata } from "next";

import { AccountPage } from "@/features/account";

export const metadata: Metadata = { title: "Meu perfil" };

export default function Account() {
  return <AccountPage />;
}
