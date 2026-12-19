import { m } from "@/shared/i18n";
import { PageHeader } from "@/shared/patterns";
import { Card, CardTitle } from "@/shared/ui/card";

/** Honest placeholder for a destination whose screen comes in a later phase (nothing is faked). */
export function PlaceholderPage({
  title,
  children,
}: {
  title: string;
  children?: React.ReactNode;
}) {
  return (
    <>
      <PageHeader title={title} />
      <Card>
        <CardTitle>{m.home.placeholderTitle}</CardTitle>
        <p className="mt-3 max-w-prose type-body-md text-text-secondary">
          {m.home.placeholderBody}
        </p>
        {children ? <div className="mt-4">{children}</div> : null}
      </Card>
    </>
  );
}
