/**
 * Server-side loading of one public entity (product, article, collection, page...).
 *
 * "This does not exist" and "the backend is having a problem" are different
 * answers: only the first may become a 404. A timeout or API error is thrown so
 * the page responds with 5xx, which tells Google to retry instead of dropping
 * the URL from the index.
 */
export type EntityRedirect = { redirectTo: string };

export class UpstreamError extends Error {
  status?: number;

  constructor(message: string, status?: number) {
    super(message);
    this.name = 'UpstreamError';
    this.status = status;
  }
}

/** Temporary/unknown failures. Any other 4xx means the requested entity is not available. */
export function isUpstreamFailure(status: number | undefined): boolean {
  return status === undefined || status >= 500 || [401, 403, 408, 429].includes(status);
}

export function isEntityRedirect(value: any): value is EntityRedirect {
  return Boolean(value && typeof value.redirectTo === 'string' && value.redirectTo.length > 0);
}

export async function fetchPublicEntity(
  url: string,
  init: RequestInit = {},
  timeoutMs = 8000,
): Promise<any | EntityRedirect | null> {
  const controller = new AbortController();
  const timeout = setTimeout(() => controller.abort(), timeoutMs);

  try {
    const res = await fetch(url, { redirect: 'manual', ...init, signal: controller.signal });

    if (res.status === 301 || res.status === 308) {
      const location = res.headers.get('location');
      if (location) return { redirectTo: location };
      throw new UpstreamError(`Redirect without Location from ${url}`, res.status);
    }
    if (res.ok) return await res.json();
    if (isUpstreamFailure(res.status)) throw new UpstreamError(`API error ${res.status} for ${url}`, res.status);
    return null;
  } catch (error: any) {
    console.error('[SSR fetchPublicEntity]', error?.message || error, url);
    throw error instanceof UpstreamError
      ? error
      : new UpstreamError(`API unreachable for ${url}: ${error?.message || error}`);
  } finally {
    clearTimeout(timeout);
  }
}

/** For publicApi calls: a 404 becomes null, every other failure stays an error. */
export function nullWhenNotFound(error: any): null {
  if (isUpstreamFailure(error?.status)) throw error;
  return null;
}
