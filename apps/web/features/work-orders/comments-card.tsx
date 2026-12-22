"use client";

import * as React from "react";
import {
  useInfiniteQuery,
  useMutation,
  useQueryClient,
} from "@tanstack/react-query";

import { ApiError } from "@/shared/api-client";
import { m } from "@/shared/i18n";
import { DateTime, errorMessage, LoadingRegion } from "@/shared/patterns";
import { Alert } from "@/shared/ui/alert";
import { Button } from "@/shared/ui/button";
import { Card, CardTitle } from "@/shared/ui/card";
import { Skeleton } from "@/shared/ui/skeleton";
import { Textarea } from "@/shared/ui/textarea";

import type { WorkOrder } from "./api";
import { createComment, listComments } from "./cards-api";

const MAX = 5000;

/**
 * The comments of the order (US-WO-25, BR-WO-40, BR-WO-41): oldest first, by cursor ("Carregar mais comentários"), with a form when the order
 * allows one (`allowed_actions` has `comment`). They are plain text: the text is put on the screen as text, with the line breaks kept, never as
 * markup. There is no edit and no removal in the MVP. A closed or cancelled order is read only and says so.
 */
export function CommentsCard({
  order,
  large,
}: {
  order: WorkOrder;
  /** The field variant (SCR-13): bigger targets */
  large: boolean;
}) {
  const queryClient = useQueryClient();
  const canComment = order.allowed_actions.includes("comment");
  const locked = order.status === "closed" || order.status === "cancelled";
  const [text, setText] = React.useState("");
  const [error, setError] = React.useState<string | null>(null);
  const [announcement, setAnnouncement] = React.useState("");
  const field = React.useRef<HTMLTextAreaElement>(null);
  const key = ["work-orders", "comments", order.id];

  const query = useInfiniteQuery({
    queryKey: key,
    queryFn: ({ pageParam }) => listComments(order.id, pageParam),
    initialPageParam: null as string | null,
    getNextPageParam: (last) => last.nextCursor,
  });
  const comments = React.useMemo(
    () => query.data?.pages.flatMap((page) => page.items) ?? [],
    [query.data],
  );
  const total = query.data && !query.hasNextPage ? comments.length : null;

  const mutation = useMutation({
    mutationFn: (body: string) => createComment(order.id, body),
  });

  async function submit(event: React.FormEvent) {
    event.preventDefault();
    const body = text.trim();
    if (body === "") {
      setError(m.orderCards.commentRequired);
      field.current?.focus();
      return;
    }
    if (body.length > MAX) {
      setError(m.orderCards.commentTooLong);
      field.current?.focus();
      return;
    }
    setError(null);
    try {
      await mutation.mutateAsync(body);
      setText("");
      setAnnouncement(m.orderCards.commentAdded);
      // The new comment is the last: read the pages again up to the end, and the order (its count and its state) too
      await queryClient.invalidateQueries({ queryKey: key });
      void queryClient.invalidateQueries({
        queryKey: ["work-orders", "detail", order.id],
      });
      void queryClient.invalidateQueries({
        queryKey: ["work-orders", "history", order.id],
      });
      field.current?.focus();
    } catch (failure) {
      if (failure instanceof ApiError && failure.code === "work_order_locked") {
        void queryClient.invalidateQueries({
          queryKey: ["work-orders", "detail", order.id],
        });
        setError(m.orderCards.readOnly);
      } else {
        setError(errorMessage(failure));
      }
      field.current?.focus();
    }
  }

  return (
    <Card
      role="region"
      aria-labelledby="comments-title"
      className="flex flex-col gap-3"
    >
      <CardTitle id="comments-title">
        {m.orderCards.commentsTitle}
        <span className="ml-1 font-regular text-text-secondary">
          ({total ?? order.counts.comments})
        </span>
      </CardTitle>
      <p role="status" className="sr-only">
        {announcement}
      </p>

      {query.isPending ? (
        <LoadingRegion label={m.orderCards.commentsLoading}>
          <div className="flex flex-col gap-3">
            {[0, 1].map((item) => (
              <Skeleton key={item} className="h-12 w-full" />
            ))}
          </div>
        </LoadingRegion>
      ) : query.error ? (
        <Alert tone="critical" role="alert" title={m.orderCards.commentsError}>
          {errorMessage(query.error)}
          <div className="mt-2">
            <Button size="sm" onClick={() => void query.refetch()}>
              {m.common.retry}
            </Button>
          </div>
        </Alert>
      ) : comments.length === 0 ? (
        <p className="type-body-md text-text-secondary">
          {m.orderCards.commentsEmpty}
        </p>
      ) : (
        <>
          <ul className="flex flex-col gap-3">
            {comments.map((comment) => (
              <li
                key={comment.id}
                className="flex flex-col gap-0.5 border-b border-border-default pb-3 last:border-b-0 last:pb-0"
              >
                <p className="type-body-sm text-text-secondary">
                  <span className="font-medium text-text-default">
                    {comment.author.name}
                  </span>
                  {" · "}
                  {m.orderCards.commentRole[comment.author.role_key] ??
                    comment.author.role_key}
                  {" · "}
                  <DateTime value={comment.created_at} style="sentence" />
                </p>
                <p className="type-body-md [overflow-wrap:anywhere] whitespace-pre-wrap">
                  {comment.body}
                </p>
              </li>
            ))}
          </ul>
          {query.hasNextPage ? (
            <Button
              variant="secondary"
              size={large ? "lg" : "md"}
              loading={query.isFetchingNextPage}
              onClick={() => void query.fetchNextPage()}
            >
              {query.isFetchingNextPage
                ? m.list.loadingMore
                : m.orderCards.commentsMore}
            </Button>
          ) : null}
        </>
      )}

      {canComment ? (
        <form onSubmit={submit} noValidate className="flex flex-col gap-2">
          <label htmlFor={`comment-${order.id}`} className="type-label">
            {m.orderCards.commentLabel}
          </label>
          <Textarea
            id={`comment-${order.id}`}
            ref={field}
            rows={large ? 4 : 3}
            value={text}
            onChange={(event) => setText(event.target.value)}
            aria-invalid={error ? true : undefined}
            aria-describedby={`comment-${order.id}-help`}
          />
          <div
            id={`comment-${order.id}-help`}
            className="flex flex-wrap items-center justify-between gap-2"
          >
            <span
              className={
                text.length > MAX
                  ? "type-body-sm text-text-critical"
                  : "type-body-sm text-text-secondary"
              }
            >
              {m.orderCards.commentCount(text.length, MAX)}
            </span>
            {error ? (
              <span role="alert" className="type-body-sm text-text-critical">
                {error}
              </span>
            ) : null}
          </div>
          <div>
            <Button
              type="submit"
              variant="primary"
              size={large ? "lg" : "md"}
              loading={mutation.isPending}
              disabled={mutation.isPending}
              className={large ? "max-md:w-full" : undefined}
            >
              {mutation.isPending
                ? m.orderCards.commentSending
                : m.orderCards.commentSubmit}
            </Button>
          </div>
        </form>
      ) : locked ? (
        <p className="type-body-sm text-text-secondary">
          {m.orderCards.readOnly}
        </p>
      ) : null}
    </Card>
  );
}
