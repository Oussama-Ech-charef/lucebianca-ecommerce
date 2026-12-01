/** Bounded page links, with one-page gaps filled and larger gaps abbreviated. */
export function paginationWindow(current: number, total: number): (number | "ellipsis")[] {
  if (!Number.isSafeInteger(total) || total < 1) return [];
  const page = Math.max(1, Math.min(total, Number.isSafeInteger(current) ? current : 1));
  const pages = Array.from(new Set([1, page - 1, page, page + 1, total]))
    .filter((value) => value >= 1 && value <= total)
    .sort((a, b) => a - b);
  const result: (number | "ellipsis")[] = [];
  for (const value of pages) {
    const previous = result[result.length - 1];
    if (typeof previous === "number" && value - previous === 2) result.push(previous + 1);
    else if (typeof previous === "number" && value - previous > 2) result.push("ellipsis");
    result.push(value);
  }
  return result;
}
