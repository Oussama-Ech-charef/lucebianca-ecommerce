import type { Metadata } from "next";
import { Suspense } from "react";

import CustomersClient from "./customers-client";

export const metadata: Metadata = { title: "Customers" };

export default function CustomersPage() {
  return (
    <Suspense fallback={null}>
      <CustomersClient />
    </Suspense>
  );
}
