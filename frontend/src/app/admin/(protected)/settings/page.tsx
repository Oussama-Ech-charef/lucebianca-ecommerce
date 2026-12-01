import type { Metadata } from "next";
import { Suspense } from "react";

import SettingsWithSearchParams from "./settings-with-search-params";

export const metadata: Metadata = { title: "Settings" };

export default function SettingsPage() {
  return (
    <Suspense fallback={null}>
      <SettingsWithSearchParams />
    </Suspense>
  );
}
