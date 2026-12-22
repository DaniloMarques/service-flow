"use client";

import * as React from "react";
import { AlertDialog as AlertDialogPrimitive } from "radix-ui";

import { cn } from "@/shared/lib/utils";

export const AlertDialog = AlertDialogPrimitive.Root;
export const AlertDialogTrigger = AlertDialogPrimitive.Trigger;
export const AlertDialogCancel = AlertDialogPrimitive.Cancel;

/**
 * Confirmation of a destructive or irreversible action: `role="alertdialog"`,
 * focus trapped, Esc and the cancel button close it. Clicking outside never closes it (Radix does not allow it for an
 * alert dialog). The caller decides where the first focus goes (`onOpenAutoFocus`): not on the destructive button.
 */
export function AlertDialogContent({
  className,
  children,
  title,
  description,
  ...props
}: Omit<React.ComponentProps<typeof AlertDialogPrimitive.Content>, "title"> & {
  title: string;
  description?: string;
}) {
  return (
    <AlertDialogPrimitive.Portal>
      <AlertDialogPrimitive.Overlay className="fixed inset-0 z-(--z-index-scrim) bg-bg-scrim" />
      <AlertDialogPrimitive.Content
        className={cn(
          "fixed top-1/2 left-1/2 z-(--z-index-modal) w-[calc(100%-2rem)] max-w-(--size-modal-sm) -translate-x-1/2 -translate-y-1/2 rounded-modal bg-bg-surface-default shadow-modal max-md:inset-0 max-md:top-0 max-md:left-0 max-md:h-dvh max-md:w-full max-md:max-w-none max-md:translate-x-0 max-md:translate-y-0 max-md:rounded-none",
          className,
        )}
        {...props}
      >
        <div className="border-b border-border-default p-4">
          <AlertDialogPrimitive.Title className="type-heading-md">
            {title}
          </AlertDialogPrimitive.Title>
        </div>
        <div className="p-4">
          <AlertDialogPrimitive.Description
            className={cn(
              "type-body-md text-text-default",
              !description && "sr-only",
            )}
          >
            {description ?? title}
          </AlertDialogPrimitive.Description>
          {children}
        </div>
      </AlertDialogPrimitive.Content>
    </AlertDialogPrimitive.Portal>
  );
}
