import type { Metadata } from "next";

import { UsersPage } from "@/features/users";

export const metadata: Metadata = { title: "Usuários e permissões" };

export default function Users() {
  return <UsersPage />;
}
