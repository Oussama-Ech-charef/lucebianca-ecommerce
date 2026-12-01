import type { Metadata } from "next";
import type { ReactNode } from "react";

import AdminShell from "./admin-shell";
import { ActionDialogProvider } from "@/components/action-dialog";

export const metadata: Metadata = {
  robots: { index: false, follow: false },
};

export default function AdminProtectedLayout({
  children,
}: {
  children: ReactNode;
}) {
  return <ActionDialogProvider><AdminShell>{children}</AdminShell></ActionDialogProvider>;
}
