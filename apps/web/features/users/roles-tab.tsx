"use client";

import * as React from "react";
import { useQuery } from "@tanstack/react-query";
import { Check, Minus } from "lucide-react";

import { m } from "@/shared/i18n";
import { errorMessage, ListCard, LoadingRegion } from "@/shared/patterns";
import { Alert } from "@/shared/ui/alert";
import { Button } from "@/shared/ui/button";
import { Select } from "@/shared/ui/select";
import { Skeleton } from "@/shared/ui/skeleton";
import {
  Table,
  TableBody,
  TableCaption,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from "@/shared/ui/table";

import {
  listPermissions,
  listRoles,
  type PermissionItem,
  type Role,
} from "./api";

/** The four internal roles of the matrix; Customer has no use before the portal of a future version. */
const COLUMNS = ["owner", "administrator", "dispatcher", "technician"] as const;

type Grant = "all" | "own" | "portal" | null;

function grantOf(role: Role | undefined, code: string): Grant {
  const found = role?.permissions.find(
    (permission) => permission.code === code,
  );
  return (found?.scope as Grant | undefined) ?? null;
}

/** The answer in words, with a mark that is not the only carrier: "Sim", "Só as próprias", "Não". */
function GrantCell({ grant }: { grant: Grant }) {
  if (grant === null)
    return (
      <span className="inline-flex items-center gap-1 text-text-secondary">
        <Minus className="size-4" aria-hidden="true" />
        {m.users.matrixNone}
      </span>
    );
  return (
    <span className="inline-flex items-center gap-1">
      <Check className="text-icon-success size-4" aria-hidden="true" />
      {grant === "own" ? m.users.matrixOwn : m.users.matrixAll}
    </span>
  );
}

function groupByModule(permissions: readonly PermissionItem[]) {
  const groups = new Map<string, PermissionItem[]>();
  for (const permission of permissions) {
    groups.set(permission.module, [
      ...(groups.get(permission.module) ?? []),
      permission,
    ]);
  }
  return [...groups.entries()];
}

/**
 * The third tab of SCR-20 (US-TEN-12, UX-07): the permissions by module against the four roles, read only. What a role holds
 * is what the database enforces (GET /roles); the permissions of phases 5 and 6 exist in the catalog but have no effect yet, and
 * are listed as such. On a narrow screen one role is shown at a time.
 */
export function RolesTab() {
  const roles = useQuery({ queryKey: ["roles"], queryFn: listRoles });
  const permissions = useQuery({
    queryKey: ["permissions"],
    queryFn: listPermissions,
  });
  const [single, setSingle] =
    React.useState<(typeof COLUMNS)[number]>("technician");

  if (roles.isPending || permissions.isPending) {
    return (
      <LoadingRegion label={m.users.tabRoles} className="flex flex-col gap-3">
        <Skeleton className="h-9 w-full" />
        <Skeleton className="h-40 w-full" />
      </LoadingRegion>
    );
  }

  const error = roles.error ?? permissions.error;
  if (error || !roles.data || !permissions.data) {
    return (
      <Alert
        tone="critical"
        role="alert"
        title={m.list.errorTitle(m.users.tabRoles.toLowerCase())}
      >
        {errorMessage(error)}
        <div className="mt-2">
          <Button
            size="sm"
            onClick={() => {
              void roles.refetch();
              void permissions.refetch();
            }}
          >
            {m.common.retry}
          </Button>
        </div>
      </Alert>
    );
  }

  const byKey = new Map(roles.data.items.map((role) => [role.key, role]));
  const groups = groupByModule(permissions.data.items);
  const label = (permission: PermissionItem) => (
    <>
      {m.users.matrixPermissionLabel(permission.code)}
      {permission.effective ? null : (
        <span className="block type-body-sm text-text-secondary">
          {m.users.matrixLaterPhase}
        </span>
      )}
    </>
  );

  return (
    <div className="flex flex-col gap-3">
      <p className="type-body-md text-text-secondary">{m.users.matrixIntro}</p>

      <ListCard className="max-md:hidden">
        <Table>
          <TableCaption>{m.users.matrixCaption}</TableCaption>
          <TableHeader>
            <TableRow className="hover:bg-transparent">
              <TableHead>{m.users.matrixPermission}</TableHead>
              {COLUMNS.map((key) => (
                <TableHead key={key}>{m.roles[key]}</TableHead>
              ))}
            </TableRow>
          </TableHeader>
          {groups.map(([module, items]) => (
            <TableBody key={module}>
              <TableRow className="bg-bg-surface-secondary hover:bg-bg-surface-secondary">
                <th
                  scope="rowgroup"
                  colSpan={COLUMNS.length + 1}
                  className="h-9 px-3 text-left type-label"
                >
                  {m.users.matrixModule(module)}
                </th>
              </TableRow>
              {items.map((permission) => (
                <TableRow key={permission.code}>
                  <TableCell>{label(permission)}</TableCell>
                  {COLUMNS.map((key) => (
                    <TableCell key={key}>
                      <GrantCell
                        grant={grantOf(byKey.get(key), permission.code)}
                      />
                    </TableCell>
                  ))}
                </TableRow>
              ))}
            </TableBody>
          ))}
        </Table>
      </ListCard>

      <div className="flex flex-col gap-3 md:hidden">
        <div>
          <label htmlFor="matrix-role" className="type-label">
            {m.users.matrixRoleSelect}
          </label>
          <Select
            id="matrix-role"
            value={single}
            onChange={(event) =>
              setSingle(event.target.value as (typeof COLUMNS)[number])
            }
          >
            {COLUMNS.map((key) => (
              <option key={key} value={key}>
                {m.roles[key]}
              </option>
            ))}
          </Select>
        </div>
        {groups.map(([module, items]) => (
          <section key={module} aria-labelledby={`matrix-${module}`}>
            <h2 id={`matrix-${module}`} className="mb-1 type-heading-sm">
              {m.users.matrixModule(module)}
            </h2>
            <ul className="divide-y divide-border-default rounded-card border border-border-default bg-bg-surface-default">
              {items.map((permission) => (
                <li
                  key={permission.code}
                  className="flex items-start justify-between gap-3 px-3 py-2"
                >
                  <span className="type-body-md">{label(permission)}</span>
                  <GrantCell
                    grant={grantOf(byKey.get(single), permission.code)}
                  />
                </li>
              ))}
            </ul>
          </section>
        ))}
      </div>
    </div>
  );
}
