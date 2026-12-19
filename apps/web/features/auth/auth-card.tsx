import * as React from "react";

import { Card } from "@/shared/ui/card";

/** The 400 px card of the entry screens (wireframes SCR-01 to SCR-04): title as the h1, content below. */
export function AuthCard({
  title,
  children,
  titleRef,
}: {
  title: string;
  children: React.ReactNode;
  titleRef?: React.Ref<HTMLHeadingElement>;
}) {
  return (
    <Card className="w-full p-6">
      <h1
        ref={titleRef}
        tabIndex={-1}
        className="mb-4 type-heading-lg outline-none"
      >
        {title}
      </h1>
      <div className="flex flex-col gap-4">{children}</div>
    </Card>
  );
}
