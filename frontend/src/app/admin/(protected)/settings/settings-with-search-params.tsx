"use client";

import { useSearchParams } from "next/navigation";

import SettingsClient, { type SettingsTab } from "./settings-client";

const VALID_TABS: SettingsTab[] = [
  "store",
  "shipping",
  "sizes",
  "payments",
  "notifications",
  "accounts",
];

export default function SettingsWithSearchParams() {
  const searchParams = useSearchParams();
  const raw = searchParams.get("tab");
  const urlTab: SettingsTab = VALID_TABS.includes(raw as SettingsTab)
    ? (raw as SettingsTab)
    : "store";

  return <SettingsClient urlTab={urlTab} />;
}
