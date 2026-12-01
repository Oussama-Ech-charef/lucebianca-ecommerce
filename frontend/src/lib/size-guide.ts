export type SizeGuideRow = {
  size: string;
  chest: string;
  length: string;
  shoulder: string;
  sleeve: string;
};

export function readSizeGuide(raw: unknown): SizeGuideRow[] {
  if (typeof raw !== "string" || raw.length > 20000) return [];
  try {
    const rows: unknown = JSON.parse(raw);
    if (!Array.isArray(rows) || rows.length > 40) return [];
    const sizes = new Set<string>();
    for (const row of rows) {
      if (!row || typeof row !== "object" || typeof row.size !== "string"
          || !row.size.trim() || row.size.length > 30 || sizes.has(row.size.trim().toLowerCase())) return [];
      sizes.add(row.size.trim().toLowerCase());
      for (const field of ["chest", "length", "shoulder", "sleeve"]) {
        const value = row[field];
        if (typeof value !== "string" || !/^\d{1,3}(?:\.\d{1,2})?$/.test(value)
            || Number(value) <= 0 || Number(value) > 300) return [];
      }
    }
    return rows;
  } catch {
    return [];
  }
}
