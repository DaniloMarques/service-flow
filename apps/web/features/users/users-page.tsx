"use client";

import * as React from "react";
import { usePathname, useRouter, useSearchParams } from "next/navigation";

import { ForbiddenPage } from "@/features/shell";
import { m } from "@/shared/i18n";
import { PageHeader } from "@/shared/patterns";
import { useSession } from "@/shared/session";
import { Button } from "@/shared/ui/button";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/shared/ui/tabs";

import { InvitationsTab } from "./invitations-tab";
import { InviteDialog } from "./invite-dialog";
import { manageableRoles } from "./hierarchy";
import { RolesTab } from "./roles-tab";
import { UsersTab } from "./users-tab";

const TABS = ["users", "invitations", "roles"] as const;
type TabKey = (typeof TABS)[number];

/**
 * SCR-20 (US-TEN-06, 08, 09, 10, 12): users, invitations and the read only matrix of roles, in three tabs. The tab is in the
 * URL (`?tab=`), and changing it drops the filters of the other one. "Convidar usuário" is for who may manage users; the
 * Administrator is offered only the roles it may give. The API decides, the screen only hides what would be refused.
 */
function UsersScreen() {
  const { me, can } = useSession();
  const router = useRouter();
  const pathname = usePathname();
  const params = useSearchParams();
  const [inviting, setInviting] = React.useState(false);

  const requested = params.get("tab");
  const tab: TabKey = (TABS as readonly string[]).includes(requested ?? "")
    ? (requested as TabKey)
    : "users";
  const roles = manageableRoles(me.membership.role_key);
  const canInvite = can("users.manage") && roles.length > 0;

  return (
    <>
      <PageHeader title={m.users.title}>
        {canInvite ? (
          <Button variant="primary" onClick={() => setInviting(true)}>
            {m.users.invite}
          </Button>
        ) : null}
      </PageHeader>

      <Tabs
        value={tab}
        onValueChange={(next) =>
          router.replace(
            next === "users" ? pathname : `${pathname}?tab=${next}`,
            {
              scroll: false,
            },
          )
        }
      >
        <TabsList aria-label={m.users.tabs}>
          <TabsTrigger value="users">{m.users.tabUsers}</TabsTrigger>
          <TabsTrigger value="invitations">
            {m.users.tabInvitations}
          </TabsTrigger>
          <TabsTrigger value="roles">{m.users.tabRoles}</TabsTrigger>
        </TabsList>
        <TabsContent value="users">
          <UsersTab onInvite={canInvite ? () => setInviting(true) : null} />
        </TabsContent>
        <TabsContent value="invitations">
          <InvitationsTab />
        </TabsContent>
        <TabsContent value="roles">
          <RolesTab />
        </TabsContent>
      </Tabs>

      {canInvite ? (
        <InviteDialog
          open={inviting}
          onOpenChange={setInviting}
          roles={roles}
        />
      ) : null}
    </>
  );
}

/** The route is for users.view (Owner and Administrator); anyone else sees SCR-24. The API refuses them anyway. */
export function UsersPage() {
  const { can } = useSession();
  return can("users.view") ? <UsersScreen /> : <ForbiddenPage />;
}
