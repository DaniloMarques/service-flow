"use client";

import * as React from "react";
import {
  keepPreviousData,
  useMutation,
  useQuery,
  useQueryClient,
} from "@tanstack/react-query";

import { m } from "@/shared/i18n";
import {
  ConfirmDialog,
  DataTable,
  errorMessage,
  ListCard,
  Pagination,
  useListState,
  useRetained,
  type Column,
  type ListConfig,
} from "@/shared/patterns";
import { useSession } from "@/shared/session";
import { Badge } from "@/shared/ui/badge";
import { Button } from "@/shared/ui/button";
import { Select } from "@/shared/ui/select";
import { useToast } from "@/shared/ui/toast";

import {
  listInvitations,
  resendInvitation,
  revokeInvitation,
  type Invitation,
} from "./api";
import { canManage } from "./hierarchy";

const CONFIG: ListConfig = {
  filters: ["status"],
  sorts: ["created_at", "email", "expires_at"],
  defaultSort: "-created_at",
};

const DAY_MS = 24 * 60 * 60 * 1000;

type Tone = "attention" | "critical" | "neutral" | "success";

/** What the list says of an invitation: the derived state and, while pending, how the e-mail went (BR-USR-11: nothing else). */
function describe(invitation: Invitation, now: number) {
  if (invitation.status === "accepted")
    return {
      label: m.users.badgeAccepted,
      tone: "success" as Tone,
      note: null,
    };
  if (invitation.status === "expired")
    return { label: m.users.badgeExpired, tone: "neutral" as Tone, note: null };

  const days = Math.ceil((Date.parse(invitation.expires_at) - now) / DAY_MS);
  if (invitation.delivery_status === "failed")
    return {
      label: m.users.badgeFailed,
      tone: "critical" as Tone,
      note: m.users.expiresIn(days),
    };
  return {
    label: m.users.badgePending,
    tone: "attention" as Tone,
    note:
      invitation.delivery_status === "sent_mock"
        ? `${m.users.expiresIn(days)}, ${m.users.demoSent}`
        : m.users.expiresIn(days),
  };
}

function Status({ invitation, now }: { invitation: Invitation; now: number }) {
  const state = describe(invitation, now);
  return (
    <div className="flex flex-col items-start gap-1">
      <Badge tone={state.tone}>{state.label}</Badge>
      {state.note ? (
        <span className="type-body-sm text-text-secondary">{state.note}</span>
      ) : null}
    </div>
  );
}

/** The second tab of SCR-20 (US-TEN-08): pending, expired and accepted invitations, "Falha no envio", resend and revoke. */
export function InvitationsTab() {
  const { me, can } = useSession();
  const actorRole = me.membership.role_key;
  const canManageUsers = can("users.manage");
  const list = useListState(CONFIG);
  const toast = useToast();
  const queryClient = useQueryClient();
  const [revoking, setRevoking] = React.useState<Invitation | null>(null);
  // The remaining days are computed once per render of the list, not per row
  const [now] = React.useState(() => Date.now());

  const query = useQuery({
    queryKey: ["invitations", list.apiQuery],
    queryFn: () => listInvitations(list.apiQuery),
    placeholderData: keepPreviousData,
  });

  const refresh = () =>
    queryClient.invalidateQueries({ queryKey: ["invitations"] });

  const resend = useMutation({
    mutationFn: (invitation: Invitation) => resendInvitation(invitation.id),
    onSuccess: async () => {
      await refresh();
      toast.show(m.users.resent);
    },
    onError: (error) => toast.show(errorMessage(error)),
  });

  const actions = (invitation: Invitation) => {
    if (
      !canManageUsers ||
      invitation.status === "accepted" ||
      !canManage(actorRole, invitation.role_key)
    )
      return <span className="text-text-secondary">-</span>;

    return (
      <div
        role="group"
        aria-label={m.users.actionsOf(invitation.email)}
        className="flex flex-wrap items-center gap-2"
      >
        <Button
          size="sm"
          loading={resend.isPending && resend.variables?.id === invitation.id}
          disabled={resend.isPending}
          onClick={() => resend.mutate(invitation)}
        >
          {m.users.resend}
        </Button>
        <Button
          size="sm"
          variant="critical-secondary"
          onClick={() => setRevoking(invitation)}
        >
          {m.users.revoke}
        </Button>
      </div>
    );
  };

  const columns: Column<Invitation>[] = [
    {
      key: "email",
      header: m.users.colEmail,
      sortField: "email",
      cell: (invitation) => invitation.email,
    },
    {
      key: "role",
      header: m.users.colRole,
      cell: (invitation) => m.roles[invitation.role_key] ?? invitation.role_key,
    },
    {
      key: "status",
      header: m.users.colStatus,
      cell: (invitation) => <Status invitation={invitation} now={now} />,
    },
    { key: "actions", header: m.users.colActions, cell: actions },
  ];

  return (
    <>
      <ListCard>
        <div className="flex flex-wrap items-center gap-2 p-3">
          <div className="w-44 max-md:w-full">
            <Select
              aria-label={m.users.filterStatus}
              value={list.state.filters.status ?? ""}
              className="h-(--size-control-sm) max-md:h-(--size-control-lg)"
              onChange={(event) =>
                list.update({ filters: { status: event.target.value } })
              }
            >
              <option value="">{m.users.statusAll}</option>
              <option value="pending">{m.users.badgePending}</option>
              <option value="expired">{m.users.badgeExpired}</option>
              <option value="accepted">{m.users.badgeAccepted}</option>
            </Select>
          </div>
        </div>
        <DataTable
          caption={m.users.tabInvitations}
          noun={m.users.invitationNoun}
          nounPlural={m.users.invitationNounPlural}
          columns={columns}
          rows={query.data?.items}
          rowKey={(invitation) => invitation.id}
          loading={query.isPending}
          refreshing={query.isFetching && !query.isPending}
          error={query.error}
          onRetry={() => void query.refetch()}
          sort={list.state.sort}
          onSortChange={(sort) => list.update({ sort })}
          filtersActive={list.hasFilters}
          onClearFilters={list.clearFilters}
          empty={{
            title: m.users.emptyInvitationsTitle,
            body: m.users.emptyInvitationsBody,
          }}
          mobileItem={(invitation) => (
            <div className="flex flex-col gap-2">
              <div>
                <p className="truncate type-label">{invitation.email}</p>
                <p className="type-body-sm text-text-secondary">
                  {m.roles[invitation.role_key] ?? invitation.role_key}
                </p>
              </div>
              <Status invitation={invitation} now={now} />
              <div>{actions(invitation)}</div>
            </div>
          )}
        />
        {query.data ? (
          <Pagination
            meta={query.data.meta}
            onPageChange={(page) => list.update({ page })}
            onPerPageChange={(perPage) => list.update({ perPage })}
          />
        ) : null}
      </ListCard>

      <RevokeDialog
        invitation={revoking}
        onClose={() => setRevoking(null)}
        onDone={async () => {
          await refresh();
          toast.show(m.users.revoked);
        }}
      />
    </>
  );
}

function RevokeDialog({
  invitation,
  onClose,
  onDone,
}: {
  invitation: Invitation | null;
  onClose: () => void;
  onDone: () => Promise<void>;
}) {
  const shown = useRetained(invitation);

  return (
    <ConfirmDialog
      open={invitation !== null}
      onOpenChange={(open) => !open && onClose()}
      title={m.users.revokeTitle}
      description={shown ? m.users.revokeBody(shown.email) : ""}
      confirmLabel={m.users.revokeConfirm}
      destructive
      onConfirm={async () => {
        if (!invitation) return;
        await revokeInvitation(invitation.id);
        await onDone();
      }}
    />
  );
}
