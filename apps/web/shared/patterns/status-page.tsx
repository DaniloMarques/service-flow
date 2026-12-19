import * as React from "react";

import { Card } from "@/shared/ui/card";

/**
 * SCR-23, SCR-24, SCR-25 and the other full-page states (wireframes 9): a narrow card with a title, one sentence and
 * one action. The h1 takes focus when the page opens.
 */
export function StatusPage({
  title,
  children,
  action,
  code,
}: {
  title: string;
  children?: React.ReactNode;
  action?: React.ReactNode;
  /** The request id, shown so the user can quote it to support (SCR-25) */
  code?: string | null;
}) {
  return (
    <Card className="mx-auto mt-10 max-w-(--size-layout-page-narrow) p-6">
      <h1 tabIndex={-1} className="type-heading-lg outline-none">
        {title}
      </h1>
      {children ? (
        <p className="mt-2 max-w-prose type-body-md text-text-secondary">
          {children}
        </p>
      ) : null}
      {code ? (
        <p className="mt-2 type-body-sm text-text-secondary">Código: {code}</p>
      ) : null}
      {action ? <div className="mt-4">{action}</div> : null}
    </Card>
  );
}
