import type { Metadata } from "next";
import { notFound } from "next/navigation";
import AccountOrderView from "./order-view";

export const metadata: Metadata = { title: "Order details", robots: { index: false, follow: false } };

export default async function AccountOrderPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params;
  if (!/^[1-9]\d*$/.test(id)) notFound();
  return <AccountOrderView orderId={id} />;
}
