import type { Metadata } from "next";

import { OnboardingPage } from "@/features/onboarding";

export const metadata: Metadata = { title: "Configuração inicial" };

export default function Onboarding() {
  return <OnboardingPage />;
}
