"use client";

import * as React from "react";
import { useMutation, useQueryClient } from "@tanstack/react-query";

import { ApiError } from "@/shared/api-client";
import { m } from "@/shared/i18n";
import { ConfirmDialog, errorMessage } from "@/shared/patterns";
import { Alert } from "@/shared/ui/alert";
import { Button } from "@/shared/ui/button";
import { useToast } from "@/shared/ui/toast";

import { removeLogo, uploadLogo, type Company } from "./api";
import { LOGO_MAX_BYTES, LOGO_TYPES } from "./options";

/**
 * The logo of SCR-21: the image (read through the API, which authorizes and hands it to the proxy), "Enviar" or "Trocar", and
 * "Remover" after a confirmation. The file is checked here only for a quick answer (type and 10 MB); the API checks the stored
 * object itself, whatever the browser says.
 */
export function LogoCard({
  company,
  canEdit,
  onChanged,
}: {
  company: Company;
  canEdit: boolean;
  onChanged: (company: Company) => void;
}) {
  const toast = useToast();
  const queryClient = useQueryClient();
  const input = React.useRef<HTMLInputElement>(null);
  const [problem, setProblem] = React.useState<string | null>(null);
  const [confirming, setConfirming] = React.useState(false);
  // The address of the image never changes, so a new logo needs a new query string to be read again
  const [version, setVersion] = React.useState(0);

  const upload = useMutation({ mutationFn: uploadLogo });

  async function onFile(event: React.ChangeEvent<HTMLInputElement>) {
    const file = event.target.files?.[0];
    event.target.value = "";
    if (!file) return;
    setProblem(null);

    if (!(LOGO_TYPES as readonly string[]).includes(file.type)) {
      setProblem(m.company.logoWrongType);
      return;
    }
    if (file.size > LOGO_MAX_BYTES) {
      setProblem(m.company.logoTooBig);
      return;
    }

    try {
      const next = await upload.mutateAsync(file);
      setVersion((current) => current + 1);
      onChanged(next);
      void queryClient.invalidateQueries({ queryKey: ["session", "me"] });
      toast.show(m.company.logoSaved);
    } catch (error) {
      setProblem(
        error instanceof ApiError ? errorMessage(error) : m.company.logoFailed,
      );
    }
  }

  async function remove() {
    await removeLogo();
    setVersion((current) => current + 1);
    onChanged({ ...company, has_logo: false });
    void queryClient.invalidateQueries({ queryKey: ["session", "me"] });
    toast.show(m.company.logoRemoved);
  }

  return (
    <div className="flex flex-col gap-3">
      <p className="type-label">{m.company.logo}</p>
      <div className="flex flex-wrap items-center gap-4">
        <div className="flex size-20 items-center justify-center overflow-hidden rounded-control border border-border-default bg-bg-surface-secondary">
          {company.has_logo ? (
            // eslint-disable-next-line @next/next/no-img-element -- the image is served by the API (authorized, same origin), not a static asset
            <img
              src={`/api/v1/companies/current/logo?v=${version}`}
              alt={m.company.logoAlt(company.name)}
              className="max-h-full max-w-full object-contain"
            />
          ) : (
            <span className="px-1 text-center type-body-sm text-text-secondary">
              {m.company.logoEmpty}
            </span>
          )}
        </div>
        {canEdit ? (
          <div className="flex flex-wrap items-center gap-2">
            <input
              ref={input}
              type="file"
              accept={LOGO_TYPES.join(",")}
              className="sr-only"
              tabIndex={-1}
              aria-label={m.company.logo}
              onChange={(event) => void onFile(event)}
            />
            <Button
              onClick={() => input.current?.click()}
              loading={upload.isPending}
              disabled={upload.isPending}
            >
              {upload.isPending
                ? m.company.logoSending
                : company.has_logo
                  ? m.company.logoChange
                  : m.company.logoSend}
            </Button>
            {company.has_logo ? (
              <Button
                variant="critical-secondary"
                disabled={upload.isPending}
                onClick={() => setConfirming(true)}
              >
                {m.company.logoRemove}
              </Button>
            ) : null}
          </div>
        ) : null}
      </div>
      <p className="type-body-sm text-text-secondary">{m.company.logoHint}</p>
      {problem ? (
        <Alert tone="critical" role="alert">
          {problem}
        </Alert>
      ) : null}
      <ConfirmDialog
        open={confirming}
        onOpenChange={setConfirming}
        title={m.company.logoRemoveTitle}
        description={m.company.logoRemoveBody}
        confirmLabel={m.company.logoRemove}
        destructive
        onConfirm={remove}
      />
    </div>
  );
}
