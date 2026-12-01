"use client";
import type { CityRate } from "@/lib/shipping-cities";

export default function CityRatesEditor({ rows, onChange, disabled }: {
  rows: CityRate[]; onChange: (rows: CityRate[]) => void; disabled: boolean;
}) {
  return <section aria-labelledby="city-rates-title" className="space-y-4">
    <div><h3 id="city-rates-title" className="text-base font-medium">Delivery rates by city</h3>
      <p className="mt-1 text-sm text-neutral-600">Add each Moroccan city and its delivery price in MAD. Only cities listed here can be selected at checkout.</p></div>
    {rows.length === 0 && <p className="text-sm text-neutral-600">No cities configured. Add cities and save before accepting orders.</p>}
    {rows.map((row, index) => <fieldset key={index} disabled={disabled} className="grid grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] items-end gap-3">
      <legend className="sr-only">City rate {index + 1}</legend>
      <label className="text-sm text-neutral-700">City<input type="text" maxLength={100} value={row.city}
        onChange={(event) => onChange(rows.map((item, i) => i === index ? { ...item, city: event.target.value } : item))}
        className="mt-1 block min-h-10 w-full rounded-lg border border-neutral-300 px-3 py-2 focus-visible:outline-2 focus-visible:outline-offset-2" /></label>
      <label className="text-sm text-neutral-700">Price (MAD)<input type="number" min="0" max="9999.99" step="0.01" value={row.cost}
        onChange={(event) => onChange(rows.map((item, i) => i === index ? { ...item, cost: event.target.value } : item))}
        className="mt-1 block min-h-10 w-full rounded-lg border border-neutral-300 px-3 py-2 tabular-nums focus-visible:outline-2 focus-visible:outline-offset-2" /></label>
      <button type="button" onClick={() => onChange(rows.filter((_, i) => i !== index))} aria-label={`Remove city rate ${index + 1}`}
        className="min-h-10 text-sm text-red-700 underline underline-offset-4">Remove</button>
    </fieldset>)}
    <button type="button" disabled={disabled || rows.length >= 1000} onClick={() => onChange([...rows, { city: "", cost: "" }])}
      className="min-h-10 rounded-lg border border-neutral-300 px-4 text-sm hover:bg-neutral-50 disabled:opacity-50">Add city</button>
  </section>;
}
