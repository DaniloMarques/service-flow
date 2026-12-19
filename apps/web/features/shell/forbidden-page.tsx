import Link from "next/link";

import { m } from "@/shared/i18n";
import { StatusPage } from "@/shared/patterns";
import { Button } from "@/shared/ui/button";

/** SCR-24: the route is visible to the user but not allowed to the role. */
export function ForbiddenPage() {
  return (
    <StatusPage
      title={m.errors.forbiddenTitle}
      action={
        <Button asChild variant="primary">
          <Link href="/">{m.common.goHome}</Link>
        </Button>
      }
    >
      {m.errors.forbiddenBody}
    </StatusPage>
  );
}
