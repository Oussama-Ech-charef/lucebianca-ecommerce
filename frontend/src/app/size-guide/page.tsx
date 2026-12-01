import type { Metadata } from "next";

/**
 * /size-guide — fit chart in centimeters per size (spec section 6).
 *
 * Owner-entered measurements from the dashboard settings.
 */
import { fetchPublicSettings } from "@/lib/storefront";
import { readSizeGuide, type SizeGuideRow } from "@/lib/size-guide";
import Link from "next/link";

export const metadata: Metadata = { title: "Size guide" };
export const dynamic = "force-dynamic";

export default async function SizeGuidePage() {
  let rows: SizeGuideRow[] = [];
  try {
    const { data } = await fetchPublicSettings();
    rows = readSizeGuide(data.size_guide);
  } catch {
    // Unavailable measurements must never be replaced with invented numbers.
  }
  return (
    <main className="mx-auto w-full max-w-3xl flex-1 px-6 py-14">
      <h1 className="font-serif text-3xl">Size guide</h1>
      <p className="mt-3 text-sm text-neutral-500">
        Measurements are in centimeters, taken flat on a laid-out garment.
      </p>

      {rows.length === 0 ? (
        <p className="mt-8 text-sm text-neutral-700">
          Size measurements are currently unavailable. Please <Link href="/contact" className="underline underline-offset-4">contact the store</Link> for help choosing your size.
        </p>
      ) : <div className="mt-8 overflow-x-auto rounded-lg border border-neutral-200">
        <table className="w-full min-w-[480px] border-collapse text-sm">
          <thead>
            <tr className="bg-neutral-50 text-left text-xs uppercase tracking-wider text-neutral-500">
              <th scope="col" className="px-4 py-3 font-medium">
                Size
              </th>
              <th scope="col" className="px-4 py-3 font-medium">
                Chest width
              </th>
              <th scope="col" className="px-4 py-3 font-medium">
                Length
              </th>
              <th scope="col" className="px-4 py-3 font-medium">
                Shoulder
              </th>
              <th scope="col" className="px-4 py-3 font-medium">
                Sleeve
              </th>
            </tr>
          </thead>
          <tbody className="divide-y divide-neutral-100">
            {rows.map((row) => (
              <tr key={row.size}>
                <th scope="row" className="px-4 py-3 font-medium text-neutral-900">
                  {row.size}
                </th>
                <td className="px-4 py-3 tabular-nums text-neutral-700">{row.chest} cm</td>
                <td className="px-4 py-3 tabular-nums text-neutral-700">{row.length} cm</td>
                <td className="px-4 py-3 tabular-nums text-neutral-700">{row.shoulder} cm</td>
                <td className="px-4 py-3 tabular-nums text-neutral-700">{row.sleeve} cm</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>}

      <div className="mt-8 space-y-6 text-sm leading-7 text-neutral-700">
        <section>
          <h2 className="font-serif text-xl text-neutral-900">How to choose your size</h2>
          <p className="mt-3">
            Our fits are deliberately <strong className="font-medium text-neutral-900">oversized</strong> — roomier
            through the chest and shoulder, with a relaxed drape. If you prefer
            a classic, closer fit, we suggest taking <strong className="font-medium text-neutral-900">one size down</strong>;
            if you like the loose, casual-luxury silhouette, take your usual size.
          </p>
          <p className="mt-4">
            Unsure between two sizes? Go with the larger one — the oversized cut
            is the point of the design, and an easy fit always looks more
            considered than one that pulls at the shoulders.
          </p>
        </section>

        <section>
          <h2 className="font-serif text-xl text-neutral-900">Measuring tips</h2>
          <ul className="mt-3 list-disc space-y-2 pl-5">
            <li>
              <strong className="font-medium text-neutral-900">Chest width:</strong> lay the garment flat and measure
              straight across from armpit to armpit. This is not body circumference.
            </li>
            <li>
              <strong className="font-medium text-neutral-900">Length:</strong> from the top of the shoulder at the
              collar down to the hem.
            </li>
            <li>
              <strong className="font-medium text-neutral-900">Shoulder:</strong> straight across from shoulder seam to
              shoulder seam.
            </li>
            <li>
              <strong className="font-medium text-neutral-900">Sleeve:</strong> from the shoulder seam to the cuff edge.
            </li>
          </ul>
          <p className="mt-4 text-xs text-neutral-400">
            Compare these measurements with a garment you already own, laid flat.
          </p>
        </section>
      </div>
    </main>
  );
}
