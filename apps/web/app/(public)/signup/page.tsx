import type { Metadata } from "next";

import { SignupForm } from "@/features/auth";

export const metadata: Metadata = { title: "Criar conta" };

export default function SignupPage() {
  return <SignupForm />;
}
