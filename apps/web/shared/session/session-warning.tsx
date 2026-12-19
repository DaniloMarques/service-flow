"use client";

import * as React from "react";

import { api, ApiError } from "@/shared/api-client";
import { m } from "@/shared/i18n";
import { Alert } from "@/shared/ui/alert";
import { Button } from "@/shared/ui/button";
import { Dialog, DialogContent, DialogFooter } from "@/shared/ui/dialog";

import { SESSION_WARNING, type SessionWarningConfig } from "./config";
import type { SessionStore } from "./store";
import { nextCheckDelay, planWarning } from "./warning";

/**
 * Warning two minutes before the session ends (UX-23). No polling: the instants come from the login, from
 * GET /auth/me at the guard and from the X-Session-* headers of the calls the user already makes. Timers fire only at
 * the two boundaries (start of the warning, end of the session). At the end a single GET /auth/me confirms the state:
 * another tab may have renewed the session, and a 401 sends the user to the right screen (FLW-14).
 */
export function SessionWarning({
  store,
  config = SESSION_WARNING,
}: {
  store: SessionStore;
  config?: SessionWarningConfig;
}) {
  const times = React.useSyncExternalStore(
    store.subscribe,
    store.get,
    store.get,
  );
  const [now, setNow] = React.useState(() => store.now());
  const [dismissedFor, setDismissedFor] = React.useState<number | null>(null);
  const [pending, setPending] = React.useState(false);
  const [failed, setFailed] = React.useState(false);

  const plan = planWarning(times, config);
  const open =
    now >= plan.showAt && now < plan.endsAt && dismissedFor !== plan.endsAt;

  React.useEffect(() => {
    const current = store.now();
    const delay = nextCheckDelay(current, planWarning(times, config));
    const timer = setTimeout(() => setNow(store.now()), delay);
    return () => clearTimeout(timer);
  }, [times, now, store, config]);

  // A tab that was asleep: timers may have been throttled, so look at the clock when it wakes
  React.useEffect(() => {
    const wake = () => {
      if (document.visibilityState === "visible") setNow(store.now());
    };
    document.addEventListener("visibilitychange", wake);
    return () => document.removeEventListener("visibilitychange", wake);
  }, [store]);

  // The end of the session: one confirmation call per end instant, which also renews it when it is still valid
  const checkedFor = React.useRef<number | null>(null);
  React.useEffect(() => {
    if (now < plan.endsAt || checkedFor.current === plan.endsAt) return;
    checkedFor.current = plan.endsAt;
    api
      .get("/auth/me")
      .then(({ data }) => {
        store.applyInfo(data.data.session);
        setNow(store.now());
      })
      .catch(() => {
        // 401 is handled by the client hook; any other failure leaves the user on the page
      });
  }, [now, plan.endsAt, store]);

  async function keepAlive() {
    setPending(true);
    setFailed(false);
    try {
      const { data } = await api.post("/auth/session/keep-alive", {});
      store.applyInfo(data.data);
      setNow(store.now());
    } catch (error) {
      if (!(error instanceof ApiError && error.authFailure)) setFailed(true);
    } finally {
      setPending(false);
    }
  }

  const idle = plan.kind === "idle";

  return (
    <Dialog
      open={open}
      onOpenChange={(next) => {
        if (!next) setDismissedFor(plan.endsAt);
      }}
    >
      <DialogContent
        title={m.session.warningTitle}
        description={idle ? m.session.idleBody : m.session.absoluteBody}
        data-testid="session-warning"
      >
        {failed ? (
          <Alert tone="critical" className="mt-3">
            {m.session.keepAliveFailed}
          </Alert>
        ) : null}
        <DialogFooter className="-mx-4 mt-4 -mb-4">
          {idle ? (
            <Button
              variant="primary"
              onClick={keepAlive}
              loading={pending}
              disabled={pending}
            >
              {pending ? m.session.keepingAlive : m.session.keepAlive}
            </Button>
          ) : (
            <Button
              variant="primary"
              onClick={() => setDismissedFor(plan.endsAt)}
            >
              {m.session.understood}
            </Button>
          )}
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
