"use client";

import * as React from "react";

import { cn } from "@/shared/lib/utils";
import { controlClasses } from "@/shared/ui/input";

/** Password field with the "Mostrar" toggle of the design; pasting and password managers keep working. */
export function PasswordInput({
  className,
  ...props
}: Omit<React.ComponentProps<"input">, "type">) {
  const [visible, setVisible] = React.useState(false);

  return (
    <div className="relative">
      <input
        type={visible ? "text" : "password"}
        className={cn(controlClasses, "pr-20", className)}
        {...props}
      />
      <button
        type="button"
        onClick={() => setVisible((v) => !v)}
        aria-pressed={visible}
        aria-label={visible ? "Ocultar senha" : "Mostrar senha"}
        className="absolute inset-y-0 right-0 flex items-center rounded-control px-3 type-button text-text-link hover:text-text-link-hover"
      >
        {visible ? "Ocultar" : "Mostrar"}
      </button>
    </div>
  );
}
