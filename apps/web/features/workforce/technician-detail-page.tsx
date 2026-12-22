"use client";

import * as React from "react";
import { useRouter } from "next/navigation";
import { useQuery, useQueryClient } from "@tanstack/react-query";

import { ForbiddenPage } from "@/features/shell";
import { ApiError } from "@/shared/api-client";
import { m } from "@/shared/i18n";
import { formatPhone } from "@/shared/lib/format";
import {
  ActionsMenu,
  ConfirmDialog,
  errorMessage,
  LoadingRegion,
  PageHeader,
  type MenuAction,
} from "@/shared/patterns";
import { useSession } from "@/shared/session";
import { Alert } from "@/shared/ui/alert";
import { Badge } from "@/shared/ui/badge";
import { Button } from "@/shared/ui/button";
import { Card, CardTitle } from "@/shared/ui/card";
import { Skeleton } from "@/shared/ui/skeleton";
import { useToast } from "@/shared/ui/toast";

import {
  archiveTechnician,
  deactivateTechnician,
  getTechnician,
  reactivateTechnician,
  type Technician,
} from "./api";
import { TechnicianDialog } from "./technician-dialog";

type Dialog = "edit" | "deactivate" | "reactivate" | "archive" | null;

function StatusBadge({ technician }: { technician: Technician }) {
  if (technician.archived_at)
    return <Badge tone="neutral">{m.workforce.archivedBadge}</Badge>;
  return technician.is_active ? (
    <Badge tone="success">{m.workforce.active}</Badge>
  ) : (
    <Badge tone="neutral">{m.workforce.inactive}</Badge>
  );
}

function TechnicianProfile({ technician }: { technician: Technician }) {
  const { can } = useSession();
  const router = useRouter();
  const toast = useToast();
  const queryClient = useQueryClient();
  const [dialog, setDialog] = React.useState<Dialog>(null);
  const archived = technician.archived_at !== null;
  const canManage = can("technicians.manage") && !archived;
  const close = () => setDialog(null);
  const refresh = async () => {
    await queryClient.invalidateQueries({ queryKey: ["technician"] });
    await queryClient.invalidateQueries({ queryKey: ["technicians"] });
  };

  const menu: MenuAction[] = canManage
    ? [
        technician.is_active
          ? {
              key: "deactivate",
              label: m.workforce.deactivate,
              onSelect: () => setDialog("deactivate"),
            }
          : {
              key: "reactivate",
              label: m.workforce.reactivate,
              onSelect: () => setDialog("reactivate"),
            },
        {
          key: "archive",
          label: m.workforce.archive,
          destructive: true,
          onSelect: () => setDialog("archive"),
        },
      ]
    : [];

  return (
    <>
      <PageHeader
        title={technician.name}
        back={{ href: "/technicians", label: m.workforce.back }}
        badges={<StatusBadge technician={technician} />}
      >
        {canManage ? (
          <Button variant="secondary" onClick={() => setDialog("edit")}>
            {m.workforce.edit}
          </Button>
        ) : null}
        <ActionsMenu actions={menu} label={m.workforce.moreActions} />
      </PageHeader>

      {archived ? (
        <Alert tone="info" className="mb-4">
          {m.workforce.archivedNotice}
        </Alert>
      ) : !technician.is_active ? (
        <Alert tone="info" className="mb-4">
          {m.workforce.inactiveNotice}
        </Alert>
      ) : null}

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <Card className="max-lg:order-2 lg:col-span-2">
          <CardTitle>{m.workforce.historyTitle}</CardTitle>
          {/* The orders are not listed here yet (`GET /technicians/{id}/work-orders`): the screen does not call it, and says so */}
          <div className="mt-4 rounded-control border border-dashed border-border-default p-6 text-center">
            <h3 className="type-label">{m.workforce.historyEmptyTitle}</h3>
            <p className="mx-auto mt-1 max-w-prose type-body-md text-text-secondary">
              {m.workforce.historyEmptyBody}
            </p>
          </div>
        </Card>

        <Card
          className="max-lg:order-1"
          role="region"
          aria-labelledby="data-title"
        >
          <CardTitle id="data-title">{m.workforce.dataTitle}</CardTitle>
          <dl className="mt-3 flex flex-col gap-3">
            <div>
              <dt className="type-body-sm text-text-secondary">
                {m.workforce.phone}
              </dt>
              <dd className="type-body-md">
                {technician.phone ? (
                  formatPhone(technician.phone)
                ) : (
                  <span className="text-text-secondary">
                    {m.workforce.noPhone}
                  </span>
                )}
              </dd>
            </div>
            <div>
              <dt className="type-body-sm text-text-secondary">
                {m.workforce.specialties}
              </dt>
              <dd className="type-body-md">
                {technician.specialties.length > 0 ? (
                  technician.specialties.join(", ")
                ) : (
                  <span className="text-text-secondary">
                    {m.workforce.noSpecialties}
                  </span>
                )}
              </dd>
            </div>
          </dl>
        </Card>
      </div>

      <TechnicianDialog
        open={dialog === "edit"}
        onOpenChange={(open) => !open && close()}
        technician={technician}
        eligible={[]}
      />
      <ConfirmDialog
        open={dialog === "deactivate"}
        onOpenChange={(open) => !open && close()}
        title={m.workforce.deactivateTitle(technician.name)}
        description={m.workforce.deactivateBody}
        confirmLabel={m.workforce.deactivateConfirm}
        destructive
        onConfirm={async () => {
          await deactivateTechnician(technician.id);
          await refresh();
          toast.show(m.workforce.deactivated);
        }}
        onReload={() => void refresh()}
      />
      <ConfirmDialog
        open={dialog === "reactivate"}
        onOpenChange={(open) => !open && close()}
        title={m.workforce.reactivateTitle(technician.name)}
        description={m.workforce.reactivateBody}
        confirmLabel={m.workforce.reactivateConfirm}
        onConfirm={async () => {
          await reactivateTechnician(technician.id);
          await refresh();
          toast.show(m.workforce.reactivated);
        }}
        onReload={() => void refresh()}
      />
      <ConfirmDialog
        open={dialog === "archive"}
        onOpenChange={(open) => !open && close()}
        title={m.workforce.archiveTitle(technician.name)}
        description={m.workforce.archiveBody}
        confirmLabel={m.workforce.archiveConfirm}
        destructive
        onConfirm={async () => {
          await archiveTechnician(technician.id);
          await refresh();
          toast.show(m.workforce.archived);
          router.push("/technicians");
        }}
        onReload={() => void refresh()}
      />
    </>
  );
}

function ProfileSkeleton() {
  return (
    <LoadingRegion label={m.workforce.loading}>
      <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <Skeleton className="h-48 w-full lg:col-span-2" />
        <Skeleton className="h-32 w-full" />
      </div>
    </LoadingRegion>
  );
}

function TechnicianLoader({ id }: { id: string }) {
  const query = useQuery({
    queryKey: ["technician", id],
    queryFn: () => getTechnician(id),
  });

  if (query.isPending) return <ProfileSkeleton />;
  if (query.error) {
    const missing =
      query.error instanceof ApiError && query.error.kind === "not_found";
    return (
      <Alert
        tone="critical"
        title={missing ? m.workforce.notFoundTitle : m.workforce.loadFailed}
      >
        {missing ? m.workforce.notFoundBody : errorMessage(query.error)}
        {missing ? null : (
          <div className="mt-2">
            <Button size="sm" onClick={() => void query.refetch()}>
              {m.common.retry}
            </Button>
          </div>
        )}
      </Alert>
    );
  }
  return <TechnicianProfile technician={query.data} />;
}

/** SCR-19 (US-TEC-02 to 05): the profile with its data, the actions of Owner and Administrator, and the history of orders (empty until the orders exist). */
export function TechnicianDetailPage({ id }: { id: string }) {
  const { can } = useSession();
  return can("technicians.view") ? (
    <TechnicianLoader id={id} />
  ) : (
    <ForbiddenPage />
  );
}
