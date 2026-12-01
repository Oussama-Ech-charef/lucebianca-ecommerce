/** Sequential, bounded polling. Stopping aborts the in-flight request and
 * prevents late completions from publishing state. */
export function sequentialPoll<T>(options: {
  request: (signal: AbortSignal) => Promise<T>;
  onAttempt: (attempt: number) => void;
  onResult: (result: T) => boolean;
  onError: (error: unknown) => boolean;
  retryDelayMs?: (error: unknown) => number | null;
  onExhausted: () => void;
  maxAttempts: number;
  delayMs: number;
}): () => void {
  let stopped = false;
  let attempts = 0;
  let timer: ReturnType<typeof setTimeout> | undefined;
  let controller: AbortController | undefined;
  const stop = () => {
    stopped = true;
    if (timer !== undefined) clearTimeout(timer);
    controller?.abort();
  };
  const run = async () => {
    if (stopped) return;
    attempts += 1;
    options.onAttempt(attempts);
    controller = new AbortController();
    let terminal = false;
    let retryDelay = options.delayMs;
    try {
      const result = await options.request(controller.signal);
      if (stopped) return;
      terminal = options.onResult(result);
    } catch (error) {
      if (stopped) return;
      terminal = options.onError(error);
      const suggested = options.retryDelayMs?.(error);
      if (suggested !== null && suggested !== undefined && Number.isFinite(suggested) && suggested >= 0) {
        retryDelay = Math.max(options.delayMs, Math.min(suggested, 2_147_483_647));
      }
    }
    controller = undefined;
    if (stopped || terminal) {
      stop();
    } else if (attempts >= options.maxAttempts) {
      stop();
      options.onExhausted();
    } else {
      timer = setTimeout(run, retryDelay);
    }
  };
  timer = setTimeout(run, options.delayMs);
  return stop;
}
