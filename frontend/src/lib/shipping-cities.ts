export type CityRate = { city: string; cost: string };

export function readCityRates(raw: unknown): CityRate[] {
  if (typeof raw !== "string" || new TextEncoder().encode(raw).length > 64000) return [];
  try {
    const rows: unknown = JSON.parse(raw);
    if (!Array.isArray(rows) || rows.length > 1000) return [];
    const seen = new Set<string>();
    for (const row of rows) {
      if (!row || typeof row !== "object" || typeof row.city !== "string" || !row.city.trim()
        || row.city.trim().length > 100 || typeof row.cost !== "string" || !/^\d{1,4}(?:\.\d{1,2})?$/.test(row.cost)) return [];
      const key = row.city.trim().toLowerCase();
      if (seen.has(key)) return [];
      seen.add(key);
    }
    return rows;
  } catch { return []; }
}
