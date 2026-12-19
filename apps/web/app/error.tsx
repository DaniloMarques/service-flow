"use client";

import { m } from "@/shared/i18n";
import { StatusPage } from "@/shared/patterns";
import { Button } from "@/shared/ui/button";

// SCR-25: unexpected error. The digest is the code the user can quote to support.
export default function ErrorPage({
  error,
  reset,
}: {
  error: Error & { digest?: string };
  reset: () => void;
}) {
  return (
    <main className="mx-auto max-w-(--size-layout-page-default) p-6">
      <StatusPage
        title={m.errors.unexpectedTitle}
        code={error.digest}
        action={
          <Button variant="primary" onClick={reset}>
            {m.common.retry}
          </Button>
        }
      >
        {m.errors.unexpectedBody}
      </StatusPage>
    </main>
  );
}
