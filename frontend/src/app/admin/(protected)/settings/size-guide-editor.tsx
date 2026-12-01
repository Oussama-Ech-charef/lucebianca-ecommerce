"use client";

import type { SizeGuideRow } from "@/lib/size-guide";

const columns = [
  ["size", "Size"], ["chest", "Chest width"], ["length", "Length"],
  ["shoulder", "Shoulder width"], ["sleeve", "Sleeve length"],
] as const;

export default function SizeGuideEditor({ rows, onChange, disabled }: {
  rows: SizeGuideRow[]; onChange: (rows: SizeGuideRow[]) => void; disabled: boolean;
}) {
  return (
    <section aria-labelledby="size-guide-settings-title" className="space-y-5">
      <div>
        <h2 id="size-guide-settings-title" className="text-lg font-medium">Size guide</h2>
        <p className="mt-2 text-sm text-neutral-600">
          Enter your garment measurements in centimeters, laid flat. Chest width is measured
          from armpit to armpit, not around the body. Saved rows appear on the public size guide.
        </p>
      </div>
      {rows.length === 0 && <p className="text-sm text-neutral-600">No measurements published yet. Add a size to begin.</p>}
      {rows.map((row, index) => (
        <fieldset key={index} disabled={disabled} className="space-y-3 border-b border-neutral-200 pb-5">
          <legend className="mb-3 text-sm font-medium">Measurement row {index + 1}</legend>
          <div className="grid grid-cols-2 gap-3 sm:grid-cols-5">
            {columns.map(([key, label]) => (
              <label key={key} className="block text-sm text-neutral-700">
                {label}{key !== "size" ? " (cm)" : ""}
                <input value={row[key]} type={key === "size" ? "text" : "number"}
                  min={key === "size" ? undefined : "0.01"} max={key === "size" ? undefined : "300"}
                  step={key === "size" ? undefined : "0.01"} maxLength={key === "size" ? 30 : undefined}
                  onChange={(event) => onChange(rows.map((item, i) => i === index ? { ...item, [key]: event.target.value } : item))}
                  className="mt-1 block min-h-10 w-full rounded-lg border border-neutral-300 px-3 py-2 tabular-nums focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-neutral-900" />
              </label>
            ))}
          </div>
          <button type="button" onClick={() => onChange(rows.filter((_, i) => i !== index))}
            aria-label={`Remove measurement row ${index + 1}`}
            className="min-h-10 text-sm text-red-700 underline underline-offset-4 focus-visible:outline-2 focus-visible:outline-offset-2">Remove size</button>
        </fieldset>
      ))}
      <button type="button" disabled={disabled || rows.length >= 40}
        onClick={() => onChange([...rows, { size: "", chest: "", length: "", shoulder: "", sleeve: "" }])}
        className="min-h-10 rounded-lg border border-neutral-300 px-4 py-2 text-sm hover:bg-neutral-50 focus-visible:outline-2 focus-visible:outline-offset-2 disabled:opacity-50">Add size measurements</button>
    </section>
  );
}
