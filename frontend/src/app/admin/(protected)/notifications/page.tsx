import type { Metadata } from "next";

import NotificationsClient from "./notifications-client";

export const metadata: Metadata = {
  title: "Notifications",
};

export default function AdminNotificationsPage() {
  return <NotificationsClient />;
}
