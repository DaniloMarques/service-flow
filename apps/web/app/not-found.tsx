import Link from "next/link";

import { m } from "@/shared/i18n";
import { StatusPage } from "@/shared/patterns";
import { Button } from "@/shared/ui/button";

export default function RootNotFound() {
  return (
    <main className="mx-auto max-w-(--size-layout-page-default) p-6">
      <StatusPage
        title={m.errors.notFoundTitle}
        action={
          <Button asChild variant="primary">
            <Link href="/">{m.common.goHome}</Link>
          </Button>
        }
      >
        {m.errors.notFoundBody}
      </StatusPage>
    </main>
  );
}
