import type { Metadata } from "next";
import { Suspense } from "react";

import CategoriesClient from "./categories-client";

export const metadata: Metadata = { title: "Catalog" };

export default function CategoriesPage() {
  return (
    <Suspense fallback={null}>
      <CategoriesClient />
    </Suspense>
  );
}
