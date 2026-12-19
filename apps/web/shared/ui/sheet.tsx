"use client";

import * as React from "react";
import { X } from "lucide-react";
import { Dialog as DialogPrimitive } from "radix-ui";

import { cn } from "@/shared/lib/utils";

export const Sheet = DialogPrimitive.Root;
export const SheetTrigger = DialogPrimitive.Trigger;
export const SheetClose = DialogPrimitive.Close;

/** Navigation drawer below 1024 px: 280 px wide, from the left. */
export function SheetContent({
  className,
  children,
  title,
  ...props
}: Omit<React.ComponentProps<typeof DialogPrimitive.Content>, "title"> & {
  title: string;
}) {
  return (
    <DialogPrimitive.Portal>
      <DialogPrimitive.Overlay className="fixed inset-0 z-(--z-index-scrim) bg-bg-scrim" />
      <DialogPrimitive.Content
        aria-describedby={undefined}
        className={cn(
          "fixed inset-y-0 left-0 z-(--z-index-modal) flex w-(--size-layout-drawer) max-w-[85vw] flex-col bg-nav-bg shadow-modal",
          className,
        )}
        {...props}
      >
        <div className="flex h-(--size-layout-header) items-center justify-between px-4">
          <DialogPrimitive.Title className="type-button-lg text-text-default">
            {title}
          </DialogPrimitive.Title>
          <DialogPrimitive.Close
            aria-label="Fechar menu"
            className="flex size-11 items-center justify-center rounded-control text-icon-default hover:bg-nav-bg-hover"
          >
            <X className="size-5" aria-hidden="true" />
          </DialogPrimitive.Close>
        </div>
        {children}
      </DialogPrimitive.Content>
    </DialogPrimitive.Portal>
  );
}
