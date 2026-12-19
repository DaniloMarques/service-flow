import Link from "next/link";

import { m } from "@/shared/i18n";
import { StatusPage } from "@/shared/patterns";
import { Button } from "@/shared/ui/button";

// SCR-23: the same text for a page that does not exist, one of another company and one outside the visibility
export default function NotFound() {
  return (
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
  );
}
