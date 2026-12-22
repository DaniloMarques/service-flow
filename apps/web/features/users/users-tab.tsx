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
  SearchField,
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
  changeRole,
  deactivateUser,
  listUsers,
  reactivateUser,
  type InvitableRole,
  type Member,
} from "./api";
import { canManage, manageableRoles } from "./hierarchy";

const CONFIG: ListConfig = {
  filters: ["search", "role", "status"],
  sorts: ["name", "email", "joined_at"],
  defaultSort: "name",
};

type Pending =
  | { kind: "role"; member: Member; role: InvitableRole }
  | { kind: "deactivate"; member: Member }
  | null;

/** The role of a row: a select for who the actor may change (with a confirmation), plain text for the others. */
function RoleCell({
  member,
  actorRole,
  disabled,
  onChange,
}: {
  member: Member;
  actorRole: string;
  disabled: boolean;
  onChange: (role: InvitableRole) => void;
}) {
  const editable =
    member.status === "active" &&
    !member.is_current_user &&
    canManage(actorRole, member.role_key);

  if (!editable) return <>{m.roles[member.role_key] ?? member.role_key}</>;

  return (
    <div className="w-44 max-w-full">
      <Select
        aria-label={m.users.roleOf(member.name)}
        value={member.role_key}
        disabled={disabled}
        className="h-(--size-control-sm) max-md:h-(--size-control-lg)"
        onChange={(event) => onChange(event.target.value as InvitableRole)}
      >
        {manageableRoles(actorRole).map((role) => (
          <option key={role} value={role}>
            {m.roles[role]}
          </option>
        ))}
      </Select>
    </div>
  );
}

/** Deactivate or reactivate, for who the actor may handle; nothing for yourself, the Owner or a peer of an Administrator. */
function RowActions({
  member,
  actorRole,
  allowed,
  reactivating,
  onDeactivate,
  onReactivate,
}: {
  member: Member;
  actorRole: string;
  allowed: boolean;
  /** The id of the member whose reactivation is in flight */
  reactivating: string | undefined;
  onDeactivate: () => void;
  onReactivate: () => void;
}) {
  if (
    !allowed ||
    member.is_current_user ||
    !canManage(actorRole, member.role_key)
  )
    return <span className="text-text-secondary">-</span>;

  return member.status === "active" ? (
    <Button size="sm" variant="critical-secondary" onClick={onDeactivate}>
      {m.users.deactivate}
    </Button>
  ) : (
    <Button
      size="sm"
      loading={reactivating === member.id}
      disabled={reactivating !== undefined}
      onClick={onReactivate}
    >
      {m.users.reactivate}
    </Button>
  );
}

/** The first tab of SCR-20 (US-TEN-09, US-TEN-10): members of the company, their roles, deactivate and reactivate. */
export function UsersTab({ onInvite }: { onInvite: (() => void) | null }) {
  const { me, can } = useSession();
  const actorRole = me.membership.role_key;
  const canManageUsers = can("users.manage");
  const list = useListState(CONFIG);
  const toast = useToast();
  const queryClient = useQueryClient();
  const [pending, setPending] = React.useState<Pending>(null);

  const query = useQuery({
    queryKey: ["users", list.apiQuery],
    queryFn: () => listUsers(list.apiQuery),
    placeholderData: keepPreviousData,
  });

  const refresh = () => queryClient.invalidateQueries({ queryKey: ["users"] });

  const reactivate = useMutation({
    mutationFn: (member: Member) => reactivateUser(member.id),
    onSuccess: async () => {
      await refresh();
      toast.show(m.users.reactivated);
    },
    onError: (error) => toast.show(errorMessage(error)),
  });

  const rowActions = (member: Member) => (
    <RowActions
      member={member}
      actorRole={actorRole}
      allowed={canManageUsers}
      reactivating={reactivate.isPending ? reactivate.variables?.id : undefined}
      onDeactivate={() => setPending({ kind: "deactivate", member })}
      onReactivate={() => reactivate.mutate(member)}
    />
  );

  const columns: Column<Member>[] = [
    {
      key: "name",
      header: m.users.colName,
      sortField: "name",
      cell: (member) => (
        <>
          {member.name}
          {member.is_current_user ? (
            <span className="text-text-secondary"> {m.users.you}</span>
          ) : null}
        </>
      ),
    },
    {
      key: "email",
      header: m.users.colEmail,
      sortField: "email",
      cell: (member) => member.email,
    },
    {
      key: "role",
      header: m.users.colRole,
      cell: (member) => (
        <RoleCell
          member={member}
          actorRole={actorRole}
          disabled={!canManageUsers}
          onChange={(role) => setPending({ kind: "role", member, role })}
        />
      ),
    },
    {
      key: "status",
      header: m.users.colStatus,
      cell: (member) => (
        <Badge tone={member.status === "active" ? "success" : "neutral"}>
          {member.status === "active"
            ? m.users.badgeActive
            : m.users.badgeInactive}
        </Badge>
      ),
    },
    {
      key: "actions",
      header: m.users.colActions,
      cell: rowActions,
    },
  ];

  const rows = query.data?.items;
  const filtersActive = list.hasFilters;

  return (
    <>
      <ListCard>
        <div className="flex flex-wrap items-center gap-2 p-3">
          <SearchField
            label={m.users.search}
            placeholder={m.users.search}
            value={list.state.filters.search ?? ""}
            onSearch={(value) => list.update({ filters: { search: value } })}
          />
          <div className="w-44 max-md:w-full">
            <Select
              aria-label={m.users.filterRole}
              value={list.state.filters.role ?? ""}
              className="h-(--size-control-sm) max-md:h-(--size-control-lg)"
              onChange={(event) =>
                list.update({ filters: { role: event.target.value } })
              }
            >
              <option value="">{m.users.allRoles}</option>
              {(
                ["owner", "administrator", "dispatcher", "technician"] as const
              ).map((role) => (
                <option key={role} value={role}>
                  {m.roles[role]}
                </option>
              ))}
            </Select>
          </div>
          <div className="w-40 max-md:w-full">
            <Select
              aria-label={m.users.filterStatus}
              value={list.state.filters.status ?? "active"}
              className="h-(--size-control-sm) max-md:h-(--size-control-lg)"
              onChange={(event) =>
                list.update({
                  filters: {
                    status:
                      event.target.value === "active"
                        ? null
                        : event.target.value,
                  },
                })
              }
            >
              <option value="active">{m.users.statusActive}</option>
              <option value="inactive">{m.users.statusInactive}</option>
              <option value="all">{m.users.statusAll}</option>
            </Select>
          </div>
        </div>
        <DataTable
          caption={m.users.title}
          noun={m.users.userNoun}
          nounPlural={m.users.userNounPlural}
          columns={columns}
          rows={rows}
          rowKey={(member) => member.id}
          loading={query.isPending}
          refreshing={query.isFetching && !query.isPending}
          error={query.error}
          onRetry={() => void query.refetch()}
          sort={list.state.sort}
          onSortChange={(sort) => list.update({ sort })}
          filtersActive={filtersActive}
          onClearFilters={list.clearFilters}
          empty={{
            title: m.users.emptyUsersTitle,
            body: m.users.emptyUsersBody,
            action: onInvite ? (
              <Button variant="primary" onClick={onInvite}>
                {m.users.invite}
              </Button>
            ) : undefined,
          }}
          mobileItem={(member) => (
            <div className="flex flex-col gap-2">
              <div className="flex items-start justify-between gap-2">
                <div className="min-w-0">
                  <p className="type-label">
                    {member.name}
                    {member.is_current_user ? ` ${m.users.you}` : ""}
                  </p>
                  <p className="truncate type-body-sm text-text-secondary">
                    {member.email}
                  </p>
                </div>
                <Badge
                  tone={member.status === "active" ? "success" : "neutral"}
                >
                  {member.status === "active"
                    ? m.users.badgeActive
                    : m.users.badgeInactive}
                </Badge>
              </div>
              <RoleCell
                member={member}
                actorRole={actorRole}
                disabled={!canManageUsers}
                onChange={(role) => setPending({ kind: "role", member, role })}
              />
              <div>{rowActions(member)}</div>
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

      <RoleChangeDialog
        pending={pending?.kind === "role" ? pending : null}
        onClose={() => setPending(null)}
        onDone={async () => {
          await refresh();
          toast.show(m.users.roleChanged);
        }}
      />
      <DeactivateDialog
        member={pending?.kind === "deactivate" ? pending.member : null}
        onClose={() => setPending(null)}
        onDone={async () => {
          await refresh();
          toast.show(m.users.deactivated);
        }}
      />
    </>
  );
}

function RoleChangeDialog({
  pending,
  onClose,
  onDone,
}: {
  pending: { member: Member; role: InvitableRole } | null;
  onClose: () => void;
  onDone: () => Promise<void>;
}) {
  // The last request stays rendered while the dialog closes, so its text does not flicker empty
  const shown = useRetained(pending);

  return (
    <ConfirmDialog
      open={pending !== null}
      onOpenChange={(open) => !open && onClose()}
      title={m.users.changeRoleTitle}
      description={
        shown
          ? m.users.changeRoleBody(
              shown.member.name,
              m.roles[shown.member.role_key] ?? shown.member.role_key,
              m.roles[shown.role] ?? shown.role,
            )
          : ""
      }
      confirmLabel={m.users.changeRoleConfirm}
      onConfirm={async () => {
        if (!pending) return;
        await changeRole(pending.member.id, pending.role);
        await onDone();
      }}
    />
  );
}

function DeactivateDialog({
  member,
  onClose,
  onDone,
}: {
  member: Member | null;
  onClose: () => void;
  onDone: () => Promise<void>;
}) {
  const shown = useRetained(member);

  return (
    <ConfirmDialog
      open={member !== null}
      onOpenChange={(open) => !open && onClose()}
      title={m.users.deactivateTitle}
      description={shown ? m.users.deactivateBody(shown.name) : ""}
      confirmLabel={m.users.deactivateConfirm}
      destructive
      onConfirm={async () => {
        if (!member) return;
        await deactivateUser(member.id);
        await onDone();
      }}
    />
  );
}
