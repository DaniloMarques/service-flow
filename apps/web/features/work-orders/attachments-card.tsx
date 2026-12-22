"use client";

import * as React from "react";
import { FileText, ImageOff } from "lucide-react";
import { useQuery, useQueryClient } from "@tanstack/react-query";

import { ApiError } from "@/shared/api-client";
import { m } from "@/shared/i18n";
import {
  DateTime,
  ConfirmDialog,
  errorMessage,
  LoadingRegion,
} from "@/shared/patterns";
import { useSession } from "@/shared/session";
import { Alert } from "@/shared/ui/alert";
import { Button } from "@/shared/ui/button";
import { Card, CardTitle } from "@/shared/ui/card";
import { Skeleton } from "@/shared/ui/skeleton";

import type { WorkOrder } from "./api";
import {
  ACCEPT,
  checkFile,
  formatBytes,
  isImage,
  newKey,
  safeName,
  type AttachmentType,
} from "./attachments";
import {
  attachmentContentUrl,
  confirmUpload,
  listAttachments,
  putFile,
  removeAttachment,
  requestUpload,
  StorageUploadError,
  type Attachment,
} from "./cards-api";

/** One file that this browser is sending (or failed to send): it lives only on this screen until the confirmation, then the server list takes over. */
type Upload = {
  id: string;
  file: File;
  name: string;
  type: AttachmentType;
  /** Same key on every retry: the API gives back the same attachment with a new URL */
  key: string;
  step: "asking" | "uploading" | "confirming" | "failed";
  percent: number;
  error: string | null;
};

const POLL_MS = 3000;
// The verification is a job of seconds: 60 answers (three minutes) after the last thing the person did, the card stops asking
const POLL_LIMIT = 60;

function failureText(error: unknown): string {
  if (error instanceof StorageUploadError) {
    return error.status === 0
      ? m.orderCards.attachNetwork
      : m.orderCards.attachPutRefused;
  }
  if (error instanceof ApiError) {
    if (error.code === "work_order_locked") return m.orderCards.attachLocked;
    if (error.status === 403) return m.orderCards.attachForbidden;
    if (error.status === 404) return m.orderCards.attachGone;
    if (error.fieldErrors.filename?.[0]?.code === "limit_reached")
      return m.orderCards.attachLimit;
  }
  return errorMessage(error);
}

/**
 * The attachments of the order (SCR-10, SCR-13, US-WO-27 to 30, BR-WO-42, BR-WO-43): the list with the state of each file, and, when the order allows
 * (`allowed_actions` has `attach`), the upload in the three steps of the contract: the API signs a PUT, THIS browser sends the file straight to the storage
 * (progress, cancel, retry), and the API is told to confirm, after which a job verifies the object and the card asks again every few seconds until it is
 * decided. Pictures are shown by `<img>` through the authorized endpoint (the cookie travels, the API checks tenant, order and state on every request);
 * a PDF is a link. File names are text, never markup. The remove button is there only for who may remove that file.
 */
export function AttachmentsCard({
  order,
  large,
}: {
  order: WorkOrder;
  large: boolean;
}) {
  const { me } = useSession();
  const queryClient = useQueryClient();
  const canAttach = order.allowed_actions.includes("attach");
  const canManage = order.allowed_actions.includes("manage_attachments");
  const locked = order.status === "closed" || order.status === "cancelled";
  const [uploads, setUploads] = React.useState<Upload[]>([]);
  const [problems, setProblems] = React.useState<string[]>([]);
  const [announcement, setAnnouncement] = React.useState("");
  const [removing, setRemoving] = React.useState<Attachment | null>(null);
  const aborts = React.useRef(new Map<string, AbortController>());
  // How many answers the list had when the person last did something: the card asks again for a while after that, and then stops
  const askedAt = React.useRef(0);
  const known = React.useRef(new Map<string, string>());
  const key = ["work-orders", "attachments", order.id];

  const query = useQuery({
    queryKey: key,
    queryFn: () => listAttachments(order.id),
    refetchInterval: (current) => {
      const waiting = current.state.data?.some(
        (item) => item.stage === "verifying" || item.stage === "uploading",
      );
      // an attachment still "uploading" belongs to a browser that left, or to this one (then it is in `uploads`): only `verifying` is worth asking about
      const verifying = current.state.data?.some(
        (item) => item.stage === "verifying",
      );
      if (!waiting || !verifying) return false;
      return current.state.dataUpdateCount - askedAt.current < POLL_LIMIT
        ? POLL_MS
        : false;
    },
  });
  const items = React.useMemo(() => query.data ?? [], [query.data]);

  // A change of state that the screen sees happen is said once
  React.useEffect(() => {
    for (const item of items) {
      const before = known.current.get(item.id);
      if (before === "verifying" && item.stage === "available")
        setAnnouncement(m.orderCards.becameAvailable(item.original_filename));
      if (before === "verifying" && item.stage === "rejected")
        setAnnouncement(m.orderCards.becameRejected(item.original_filename));
      known.current.set(item.id, item.stage);
    }
  }, [items]);

  function refresh() {
    askedAt.current = queryClient.getQueryState(key)?.dataUpdateCount ?? 0;
    void queryClient.invalidateQueries({ queryKey: key });
    void queryClient.invalidateQueries({
      queryKey: ["work-orders", "detail", order.id],
    });
    void queryClient.invalidateQueries({
      queryKey: ["work-orders", "history", order.id],
    });
  }

  function patch(id: string, change: Partial<Upload>) {
    setUploads((current) =>
      current.map((upload) =>
        upload.id === id ? { ...upload, ...change } : upload,
      ),
    );
  }

  async function run(upload: Upload) {
    const controller = new AbortController();
    aborts.current.set(upload.id, controller);
    patch(upload.id, { step: "asking", percent: 0, error: null });
    let attachmentId: string | null = null;
    try {
      const created = await requestUpload(
        order.id,
        {
          filename: upload.name,
          content_type: upload.type,
          size_bytes: upload.file.size,
          visibility: "internal",
        },
        upload.key,
      );
      attachmentId = created.attachment.id;
      patch(upload.id, { step: "uploading" });
      await putFile(created.upload, upload.file, {
        signal: controller.signal,
        onProgress: (percent) => patch(upload.id, { percent }),
      });
      patch(upload.id, { step: "confirming", percent: 100 });
      await confirmUpload(order.id, attachmentId);
      setUploads((current) => current.filter((item) => item.id !== upload.id));
      setAnnouncement(m.orderCards.uploaded(upload.name));
      refresh();
    } catch (error) {
      if (error instanceof StorageUploadError && error.aborted) {
        // cancelled: the place that was asked for is given back, and nothing stays on the screen
        setUploads((current) =>
          current.filter((item) => item.id !== upload.id),
        );
        if (attachmentId !== null)
          void removeAttachment(order.id, attachmentId).catch(() => undefined);
        return;
      }
      patch(upload.id, { step: "failed", error: failureText(error) });
      if (error instanceof ApiError && error.code === "work_order_locked")
        refresh();
    } finally {
      aborts.current.delete(upload.id);
    }
  }

  function choose(files: FileList | null) {
    if (!files) return;
    const added: Upload[] = [];
    const refused: string[] = [];
    for (const file of Array.from(files)) {
      const checked = checkFile(file);
      if (!checked.ok) {
        refused.push(
          checked.problem === "type"
            ? m.orderCards.attachTypeNotAllowed(file.name)
            : checked.problem === "too_large"
              ? m.orderCards.attachTooLarge(file.name)
              : m.orderCards.attachEmpty(file.name),
        );
        continue;
      }
      added.push({
        id: newKey(),
        file,
        name: safeName(file.name, checked.type),
        type: checked.type,
        key: newKey(),
        step: "asking",
        percent: 0,
        error: null,
      });
    }
    setProblems(refused);
    if (refused.length > 0) setAnnouncement(refused.join(" "));
    setUploads((current) => [...current, ...added]);
    // One at a time keeps a phone on a bad connection from fighting itself: each starts when the previous one is out of the way
    void (async () => {
      for (const upload of added) await run(upload);
    })();
  }

  function cancel(upload: Upload) {
    aborts.current.get(upload.id)?.abort();
  }

  const total = query.data ? items.length : order.counts.attachments;
  const size = large ? "lg" : "md";

  return (
    <Card
      role="region"
      aria-labelledby="attachments-title"
      className="flex flex-col gap-3"
    >
      <CardTitle id="attachments-title">
        {m.orderCards.attachmentsTitle}
        <span className="ml-1 font-regular text-text-secondary">({total})</span>
      </CardTitle>
      <p role="status" className="sr-only">
        {announcement}
      </p>

      {canAttach ? (
        <div className="flex flex-col gap-2">
          <div className="flex flex-wrap gap-2">
            <FilePicker
              label={m.orderCards.attachPick}
              size={size}
              onFiles={choose}
              accept={ACCEPT}
              multiple
            />
            {/* The camera of the phone: where the browser has none, it is the same chooser */}
            <FilePicker
              label={m.orderCards.attachCamera}
              size={size}
              onFiles={choose}
              accept="image/*"
              capture="environment"
            />
          </div>
          <p className="type-body-sm text-text-secondary">
            {m.orderCards.attachmentsHint}
          </p>
        </div>
      ) : locked ? (
        <p className="type-body-sm text-text-secondary">
          {m.orderCards.readOnly}
        </p>
      ) : null}

      {problems.length > 0 ? (
        <Alert tone="critical" role="alert">
          <ul>
            {problems.map((problem) => (
              <li key={problem} className="[overflow-wrap:anywhere]">
                {problem}
              </li>
            ))}
          </ul>
        </Alert>
      ) : null}

      {uploads.length > 0 ? (
        <ul
          className="flex flex-col gap-2"
          aria-label={m.orderCards.stageUploading}
        >
          {uploads.map((upload) => (
            <li
              key={upload.id}
              className="flex flex-col gap-1.5 rounded-control border border-border-default p-3"
            >
              <span className="type-body-md font-medium [overflow-wrap:anywhere]">
                {upload.name}
              </span>
              <span className="type-body-sm text-text-secondary">
                {formatBytes(upload.file.size)}
                {" · "}
                {upload.step === "failed"
                  ? m.orderCards.stageFailed
                  : upload.step === "asking"
                    ? m.orderCards.stageAsking
                    : upload.step === "confirming"
                      ? m.orderCards.stageConfirming
                      : `${m.orderCards.stageUploading} ${upload.percent}%`}
              </span>
              {upload.step === "uploading" ||
              upload.step === "asking" ||
              upload.step === "confirming" ? (
                <div
                  role="progressbar"
                  aria-label={m.orderCards.progressLabel(upload.name)}
                  aria-valuemin={0}
                  aria-valuemax={100}
                  aria-valuenow={upload.percent}
                  className="h-2 w-full overflow-hidden rounded-full bg-bg-surface-secondary"
                >
                  <div
                    className="h-full bg-action-primary-bg transition-[width] duration-100"
                    style={{ width: `${upload.percent}%` }}
                  />
                </div>
              ) : null}
              {upload.error ? (
                <p
                  role="alert"
                  className="type-body-sm [overflow-wrap:anywhere] text-text-critical"
                >
                  {upload.error}
                </p>
              ) : null}
              <div className="flex flex-wrap gap-2">
                {upload.step === "failed" ? (
                  <>
                    <Button size={size} onClick={() => void run(upload)}>
                      {m.orderCards.retry}
                    </Button>
                    <Button
                      size={size}
                      variant="tertiary"
                      onClick={() =>
                        setUploads((current) =>
                          current.filter((item) => item.id !== upload.id),
                        )
                      }
                    >
                      {m.orderCards.dismiss}
                    </Button>
                  </>
                ) : upload.step === "uploading" ? (
                  <Button
                    size={size}
                    variant="tertiary"
                    onClick={() => cancel(upload)}
                  >
                    {m.orderCards.cancelUpload}
                  </Button>
                ) : null}
              </div>
            </li>
          ))}
        </ul>
      ) : null}

      {query.isPending ? (
        <LoadingRegion label={m.orderCards.attachmentsLoading}>
          <div className="flex flex-col gap-2">
            {[0, 1].map((item) => (
              <Skeleton key={item} className="h-14 w-full" />
            ))}
          </div>
        </LoadingRegion>
      ) : query.error ? (
        <Alert
          tone="critical"
          role="alert"
          title={m.orderCards.attachmentsError}
        >
          {errorMessage(query.error)}
          <div className="mt-2">
            <Button size="sm" onClick={() => void query.refetch()}>
              {m.common.retry}
            </Button>
          </div>
        </Alert>
      ) : items.length === 0 && uploads.length === 0 ? (
        <p className="type-body-md text-text-secondary">
          {m.orderCards.attachmentsEmpty}
        </p>
      ) : (
        <ul className="flex flex-col gap-2">
          {items.map((item) => {
            const mine = item.uploaded_by.id === me.user.id;
            const canRemove = canManage || (canAttach && mine);
            return (
              <AttachmentRow
                key={item.id}
                orderId={order.id}
                item={item}
                size={size}
                onRemove={canRemove ? () => setRemoving(item) : null}
              />
            );
          })}
        </ul>
      )}

      <ConfirmDialog
        open={removing !== null}
        onOpenChange={(open) => !open && setRemoving(null)}
        title={m.orderCards.removeTitle}
        description={m.orderCards.removeBody}
        confirmLabel={m.orderCards.removeConfirm}
        confirmingLabel={m.orderCards.removing}
        destructive
        onReload={refresh}
        onConfirm={async () => {
          if (removing === null) return;
          await removeAttachment(order.id, removing.id);
          setAnnouncement(m.orderCards.removedNote);
          refresh();
        }}
      />
    </Card>
  );
}

/** A button that opens the file chooser: the input is hidden, the button is the control (a real `<button>`, 44 px on a phone). */
function FilePicker({
  label,
  size,
  onFiles,
  accept,
  multiple,
  capture,
}: {
  label: string;
  size: "md" | "lg";
  onFiles: (files: FileList | null) => void;
  accept: string;
  multiple?: boolean;
  capture?: "environment";
}) {
  const input = React.useRef<HTMLInputElement>(null);
  return (
    <>
      <Button
        size={size}
        variant="secondary"
        onClick={() => input.current?.click()}
      >
        {label}
      </Button>
      <input
        ref={input}
        type="file"
        className="sr-only"
        tabIndex={-1}
        aria-hidden="true"
        accept={accept}
        multiple={multiple}
        capture={capture}
        data-testid={`file-${label}`}
        onChange={(event) => {
          onFiles(event.target.files);
          // the same file chosen again must fire again
          event.target.value = "";
        }}
      />
    </>
  );
}

function AttachmentRow({
  orderId,
  item,
  size,
  onRemove,
}: {
  orderId: string;
  item: Attachment;
  size: "md" | "lg";
  onRemove: (() => void) | null;
}) {
  const [broken, setBroken] = React.useState(false);
  const url = attachmentContentUrl(orderId, item.id);
  const available = item.stage === "available";
  const image = isImage(item.content_type);

  const state =
    item.stage === "available"
      ? m.orderCards.stageAvailable
      : item.stage === "verifying"
        ? m.orderCards.stageVerifying
        : item.stage === "uploading"
          ? m.orderCards.stageUploading
          : m.orderCards.stageRejected;

  return (
    <li className="flex items-start gap-3 rounded-control border border-border-default p-3">
      <div className="flex size-14 shrink-0 items-center justify-center overflow-hidden rounded-control bg-bg-surface-secondary">
        {available && image && !broken ? (
          <a
            href={url}
            target="_blank"
            rel="noopener"
            aria-label={`${m.orderCards.openFile} ${item.original_filename}`}
          >
            {/* eslint-disable-next-line @next/next/no-img-element -- the authorized endpoint answers the bytes, there is nothing for next/image to optimize */}
            <img
              src={url}
              alt={m.orderCards.thumbAlt(item.original_filename)}
              loading="lazy"
              className="size-14 object-cover"
              onError={() => setBroken(true)}
            />
          </a>
        ) : image ? (
          <ImageOff aria-hidden="true" className="size-6 text-icon-default" />
        ) : (
          <FileText aria-hidden="true" className="size-6 text-icon-default" />
        )}
      </div>
      <div className="flex min-w-0 flex-1 flex-col gap-0.5">
        <span className="type-body-md font-medium [overflow-wrap:anywhere]">
          {item.original_filename}
        </span>
        <span className="type-body-sm text-text-secondary">
          {formatBytes(item.size_bytes)}
          {" · "}
          {state}
          {" · "}
          {m.orderCards.sentBy(item.uploaded_by.name)}
          {" · "}
          <DateTime value={item.created_at} style="sentence" />
        </span>
        {item.stage === "rejected" && item.rejection_reason ? (
          <span className="type-body-sm text-text-critical">
            {m.orderCards.rejection[item.rejection_reason] ??
              m.orderCards.stageRejected}
          </span>
        ) : null}
        <div className="mt-1 flex flex-wrap gap-x-4 gap-y-1">
          {available && !image ? (
            <Button asChild variant="plain" size={size}>
              <a href={url}>{m.orderCards.downloadPdf}</a>
            </Button>
          ) : null}
          {onRemove ? (
            <Button
              variant="plain"
              size={size}
              onClick={onRemove}
              aria-label={m.orderCards.removeAttachmentFor(
                item.original_filename,
              )}
            >
              {m.orderCards.removeAttachment}
            </Button>
          ) : null}
        </div>
      </div>
    </li>
  );
}
