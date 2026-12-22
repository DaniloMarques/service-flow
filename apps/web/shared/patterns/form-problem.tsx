"use client";

import * as React from "react";
import Link from "next/link";

import { ApiError } from "@/shared/api-client";
import { formatWait, m } from "@/shared/i18n";
import { Alert } from "@/shared/ui/alert";
import { Button } from "@/shared/ui/button";

/** An order that keeps a technician from being deactivated or changed of role (BlockedByOrdersProblem, BR-TEC-03). */
export type BlockingOrder = { id: string; number: string; status: string };

/** A failure that is not a field error: the form shows it as a banner at the top and keeps what the user typed. */
export type Problem =
  | { kind: "rate_limited"; seconds: number }
  | { kind: "network" }
  | { kind: "forbidden" }
  | { kind: "not_found" }
  | { kind: "conflict" }
  | {
      kind: "blocked";
      /** What is blocked: a technician (deactivate) or a customer (archive) */
      subject: "technician" | "customer";
      orders: BlockingOrder[];
      total: number;
    }
  | { kind: "unexpected"; requestId: string | null }
  | { kind: "custom"; title: string; body?: string };

/** 429 with a long wait is the progressive lock of BR-SEC-02 (10 failures in 15 minutes): worded as a block. */
const LOCK_THRESHOLD_SECONDS = 300;

export function toProblem(error: unknown): Problem {
  if (error instanceof ApiError) {
    if (error.isNetwork) return { kind: "network" };
    if (error.isRateLimited)
      return { kind: "rate_limited", seconds: error.retryAfterSeconds ?? 60 };
    // A 403, 404 or 409 on a save has its own sentence (conventions.md 7.1): nothing is shown that the person cannot act on
    if (error.kind === "forbidden") return { kind: "forbidden" };
    if (error.kind === "not_found") return { kind: "not_found" };
    if (
      error.code === "technician_has_active_orders" ||
      error.code === "customer_has_open_orders"
    ) {
      const orders = error.extensions.blocking_orders;
      const total = error.extensions.blocking_orders_total;
      return {
        kind: "blocked",
        subject:
          error.code === "customer_has_open_orders" ? "customer" : "technician",
        orders: Array.isArray(orders) ? (orders as BlockingOrder[]) : [],
        total: typeof total === "number" ? total : 0,
      };
    }
    // A category that still has active services: the person can act on it (archive or inactivate the services), so it has its own sentence
    if (error.code === "service_category_has_active_services")
      return {
        kind: "custom",
        title: m.catalog.categoryBlockedTitle,
        body: m.catalog.categoryBlockedBody,
      };
    // The user of the profile is not a technician any more: the person can act on it, so it has its own sentence
    if (error.code === "technician_role_mismatch")
      return {
        kind: "custom",
        title: m.workforce.roleMismatchTitle,
        body: m.workforce.roleMismatchBody,
      };
    if (error.kind === "conflict") return { kind: "conflict" };
    return { kind: "unexpected", requestId: error.requestId };
  }
  return { kind: "unexpected", requestId: null };
}

/** Seconds left of a 429 wait (0 when the problem is not a rate limit). Restarts when a new problem object arrives. */
export function useCountdown(problem: Problem | null): number {
  const seconds = problem?.kind === "rate_limited" ? problem.seconds : null;
  const [state, setState] = React.useState({
    problem,
    remaining: seconds ?? 0,
  });
  if (state.problem !== problem) setState({ problem, remaining: seconds ?? 0 });

  React.useEffect(() => {
    if (seconds === null) return;
    const end = Date.now() + seconds * 1000;
    const timer = setInterval(() => {
      const remaining = Math.max(0, Math.ceil((end - Date.now()) / 1000));
      setState((current) =>
        current.problem === problem ? { problem, remaining } : current,
      );
    }, 1000);
    return () => clearInterval(timer);
  }, [problem, seconds]);

  return seconds === null ? 0 : state.remaining;
}

/** True while a 429 asks the user to wait: the submit button stays disabled until the time passes. */
export function useBlocked(problem: Problem | null): boolean {
  return useCountdown(problem) > 0;
}

export function FormProblemAlert({
  problem,
  id,
  onReload,
}: {
  problem: Problem | null;
  id?: string;
  /** The action of the conflict banner ("A ordem mudou enquanto você a via." [Recarregar]) */
  onReload?: () => void;
}) {
  const remaining = useCountdown(problem);
  if (!problem) return null;

  switch (problem.kind) {
    case "rate_limited": {
      const locked = problem.seconds >= LOCK_THRESHOLD_SECONDS;
      return (
        <Alert
          id={id}
          tabIndex={-1}
          tone="warning"
          role="alert"
          title={m.problems.rateLimitedTitle}
        >
          {remaining > 0 ? (
            <>
              {locked ? `${m.problems.lockedBody} ` : null}
              Tente de novo em{" "}
              <span aria-live="off">{formatWait(remaining)}</span>.
            </>
          ) : (
            m.problems.rateLimitedReady
          )}
        </Alert>
      );
    }
    case "network":
      return (
        <Alert id={id} tabIndex={-1} tone="critical" role="alert">
          {m.problems.network}
        </Alert>
      );
    case "forbidden":
      return (
        <Alert id={id} tabIndex={-1} tone="critical" role="alert">
          {m.failure.forbidden}
        </Alert>
      );
    case "not_found":
      return (
        <Alert id={id} tabIndex={-1} tone="critical" role="alert">
          {m.failure.notFound}
        </Alert>
      );
    case "conflict":
      return (
        <Alert id={id} tabIndex={-1} tone="warning" role="alert">
          {m.failure.conflict}
          {onReload ? (
            <div className="mt-2">
              <Button size="sm" onClick={onReload}>
                {m.failure.reload}
              </Button>
            </div>
          ) : null}
        </Alert>
      );
    case "blocked":
      return (
        <Alert
          id={id}
          tabIndex={-1}
          tone="warning"
          role="alert"
          title={
            problem.subject === "customer"
              ? m.customers.blockedTitle
              : m.users.blockedTitle
          }
        >
          {problem.subject === "customer"
            ? m.customers.blockedBody
            : m.users.blockedBody}
          <ul className="mt-2 list-disc pl-5">
            {problem.orders.map((order) => (
              <li key={order.id}>
                <Link
                  href={`/work-orders/${order.id}`}
                  className="text-text-link hover:underline"
                >
                  {order.number}
                </Link>
                {`: ${m.status[order.status as keyof typeof m.status] ?? order.status}`}
              </li>
            ))}
          </ul>
          {problem.total > problem.orders.length ? (
            <p className="mt-1">
              {m.users.blockedMore(problem.total - problem.orders.length)}
            </p>
          ) : null}
        </Alert>
      );
    case "unexpected":
      return (
        <Alert
          id={id}
          tabIndex={-1}
          tone="critical"
          role="alert"
          title={m.problems.unexpectedTitle}
        >
          {m.problems.unexpectedBody}
          {problem.requestId
            ? ` ${m.problems.requestCode}: ${problem.requestId}`
            : ""}
        </Alert>
      );
    case "custom":
      return (
        <Alert
          id={id}
          tabIndex={-1}
          tone="critical"
          role="alert"
          title={problem.title}
        >
          {problem.body}
        </Alert>
      );
  }
}
