"use client";

import * as React from "react";
import { X } from "lucide-react";

type ToastItem = { id: number; message: string };
type ToastApi = { show: (message: string) => void };

const ToastContext = React.createContext<ToastApi | null>(null);

const DISMISS_AFTER_MS = 5000;

/** Short confirmations only ("Senha alterada"); an error that needs an action is a banner (design-system 10.11). */
export function ToastProvider({ children }: { children: React.ReactNode }) {
  const [items, setItems] = React.useState<ToastItem[]>([]);
  const nextId = React.useRef(0);

  const dismiss = React.useCallback((id: number) => {
    setItems((current) => current.filter((item) => item.id !== id));
  }, []);

  const api = React.useMemo<ToastApi>(
    () => ({
      show: (message) => {
        nextId.current += 1;
        const id = nextId.current;
        setItems((current) => [...current, { id, message }]);
      },
    }),
    [],
  );

  return (
    <ToastContext value={api}>
      {children}
      <div
        role="region"
        aria-label="Notificações"
        className="pointer-events-none fixed inset-x-0 bottom-4 z-(--z-index-toast) flex flex-col items-center gap-2 px-4 max-lg:bottom-[calc(var(--size-layout-bottom-bar)+1rem)]"
      >
        {items.map((item) => (
          <ToastView key={item.id} item={item} onDismiss={dismiss} />
        ))}
      </div>
    </ToastContext>
  );
}

function ToastView({
  item,
  onDismiss,
}: {
  item: ToastItem;
  onDismiss: (id: number) => void;
}) {
  const [paused, setPaused] = React.useState(false);

  React.useEffect(() => {
    if (paused) return;
    const timer = setTimeout(() => onDismiss(item.id), DISMISS_AFTER_MS);
    return () => clearTimeout(timer);
  }, [paused, item.id, onDismiss]);

  return (
    <div
      role="status"
      onMouseEnter={() => setPaused(true)}
      onMouseLeave={() => setPaused(false)}
      onFocus={() => setPaused(true)}
      onBlur={() => setPaused(false)}
      className="pointer-events-auto flex max-w-(--size-toast-max-width) items-center gap-2 rounded-card bg-toast-bg py-2 pr-1 pl-3 type-body-sm text-toast-fg shadow-toast"
    >
      <span>{item.message}</span>
      <button
        type="button"
        aria-label="Fechar notificação"
        onClick={() => onDismiss(item.id)}
        className="flex size-7 items-center justify-center rounded-control text-toast-fg hover:bg-neutral-800"
      >
        <X className="size-4" aria-hidden="true" />
      </button>
    </div>
  );
}

export function useToast(): ToastApi {
  const context = React.useContext(ToastContext);
  if (!context) throw new Error("useToast must be used inside ToastProvider");
  return context;
}
