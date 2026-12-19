"use client";

import { useEffect, useState } from "react";

import { Badge } from "@/shared/ui/badge";

type Status = "loading" | "ready" | "unavailable";

const labels: Record<Status, string> = {
  loading: "Verificando",
  ready: "API pronta",
  unavailable: "API indisponível",
};

const tones = {
  loading: "neutral",
  ready: "success",
  unavailable: "critical",
} as const;

export function ApiStatus() {
  const [status, setStatus] = useState<Status>("loading");

  useEffect(() => {
    const controller = new AbortController();

    fetch("/api/health/ready", {
      headers: { Accept: "application/json" },
      cache: "no-store",
      signal: controller.signal,
    })
      .then((response) => setStatus(response.ok ? "ready" : "unavailable"))
      .catch((error: unknown) => {
        if (!(error instanceof DOMException && error.name === "AbortError")) {
          setStatus("unavailable");
        }
      });

    return () => controller.abort();
  }, []);

  return (
    <div className="flex items-center gap-3">
      <span className="type-body-sm text-text-secondary">
        Estado do servidor
      </span>
      <Badge tone={tones[status]} role="status">
        {labels[status]}
      </Badge>
    </div>
  );
}
