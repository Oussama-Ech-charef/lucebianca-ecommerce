export type BulkItem = { id: number; label: string };
export type BulkResult = { deleted: BulkItem[]; missing: BulkItem[]; blocked: BulkItem[]; pending: BulkItem[]; reason: string | null };

/** Sequential requests: stop on ambiguous outcomes or changed authorization. */
export async function runBulkDelete(
  items: BulkItem[],
  remove: (id: number, signal: AbortSignal) => Promise<{ status: number; ok: boolean }>,
  canContinue: () => boolean,
  timeoutMs = 30_000,
): Promise<BulkResult> {
  const result: BulkResult = { deleted: [], missing: [], blocked: [], pending: [], reason: null };
  for (let index = 0; index < items.length; index++) {
    if (!canContinue()) { result.pending = items.slice(index); result.reason = "Your session or page changed. Remaining items were not requested."; break; }
    const item = items[index];
    let response: { status: number; ok: boolean };
    const controller = new AbortController();
    let timer: ReturnType<typeof setTimeout> | undefined;
    try {
      response = await Promise.race([
        remove(item.id, controller.signal),
        new Promise<never>((_, reject) => { timer = setTimeout(() => { controller.abort(); reject(new Error("Delete timed out.")); }, timeoutMs); }),
      ]);
    }
    catch {
      result.pending = items.slice(index);
      result.reason = "The server response was not received. Refresh and check these items before retrying.";
      break;
    } finally {
      if (timer !== undefined) clearTimeout(timer);
    }
    if (response.ok) result.deleted.push(item);
    else if (response.status === 404) result.missing.push(item);
    else if (response.status === 409) result.blocked.push(item);
    else {
      result.pending = items.slice(index);
      result.reason = response.status === 401 || response.status === 403
        ? "Authorization failed. Remaining items were not requested; sign in or refresh and try again."
        : "The server could not confirm this deletion. Refresh and check the remaining items before retrying.";
      break;
    }
  }
  return result;
}
