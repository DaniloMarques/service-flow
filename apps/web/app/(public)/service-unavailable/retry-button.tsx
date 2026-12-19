"use client";

import { m } from "@/shared/i18n";
import { Button } from "@/shared/ui/button";

export function RetryButton() {
  return (
    <Button variant="primary" onClick={() => window.location.reload()}>
      {m.common.retry}
    </Button>
  );
}
