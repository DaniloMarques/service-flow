"use client";

import * as React from "react";
import { X } from "lucide-react";
import { Dialog as DialogPrimitive } from "radix-ui";

import { cn } from "@/shared/lib/utils";

export const Dialog = DialogPrimitive.Root;
export const DialogTrigger = DialogPrimitive.Trigger;
export const DialogClose = DialogPrimitive.Close;

/** Modal: 400 px wide, radius 12, scrim, focus trap and Esc come from Radix. */
export function DialogContent({
  className,
  children,
  title,
  description,
  showClose = true,
  ...props
}: Omit<React.ComponentProps<typeof DialogPrimitive.Content>, "title"> & {
  title: string;
  description?: string;
  showClose?: boolean;
}) {
  return (
    <DialogPrimitive.Portal>
      <DialogPrimitive.Overlay className="fixed inset-0 z-(--z-index-scrim) bg-bg-scrim" />
      <DialogPrimitive.Content
        className={cn(
          "fixed top-1/2 left-1/2 z-(--z-index-modal) w-[calc(100%-2rem)] max-w-(--size-modal-sm) -translate-x-1/2 -translate-y-1/2 rounded-modal bg-bg-surface-default shadow-modal max-md:inset-0 max-md:top-0 max-md:left-0 max-md:h-dvh max-md:w-full max-md:max-w-none max-md:translate-x-0 max-md:translate-y-0 max-md:rounded-none",
          className,
        )}
        {...props}
      >
        <div className="flex items-center justify-between gap-2 border-b border-border-default p-4">
          <DialogPrimitive.Title className="type-heading-md">
            {title}
          </DialogPrimitive.Title>
          {showClose ? (
            <DialogPrimitive.Close
              aria-label="Fechar"
              className="flex size-7 items-center justify-center rounded-control text-icon-default hover:bg-action-tertiary-bg-hover max-md:size-11"
            >
              <X className="size-4" aria-hidden="true" />
            </DialogPrimitive.Close>
          ) : null}
        </div>
        <div className="p-4">
          {description ? (
            <DialogPrimitive.Description className="type-body-md text-text-default">
              {description}
            </DialogPrimitive.Description>
          ) : null}
          {children}
        </div>
      </DialogPrimitive.Content>
    </DialogPrimitive.Portal>
  );
}

export function DialogFooter({
  className,
  ...props
}: React.ComponentProps<"div">) {
  return (
    <div
      className={cn(
        "flex justify-end gap-2 border-t border-border-default px-4 py-3 max-md:flex-col-reverse",
        className,
      )}
      {...props}
    />
  );
}
