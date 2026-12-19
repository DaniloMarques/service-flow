"use client";

import * as React from "react";
import { useQueryClient } from "@tanstack/react-query";

import { m } from "@/shared/i18n";
import { useToast } from "@/shared/ui/toast";

import { logout } from "./api";
import { hardNavigate } from "@/shared/lib/navigate";

/** Ends the session on the server, drops every cached query (ADR-0013) and goes to the login with a clean page. */
export function useLogout() {
  const queryClient = useQueryClient();
  const toast = useToast();
  const [pending, setPending] = React.useState(false);

  async function run() {
    setPending(true);
    try {
      await logout();
      queryClient.clear();
      hardNavigate("/login");
    } catch {
      setPending(false);
      toast.show(m.shell.logoutFailed);
    }
  }

  return { logout: run, pending };
}
