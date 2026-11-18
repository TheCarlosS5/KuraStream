/**
 * Helpers for font URL resolution and party ticket composition.
 */

/**
 * Resolves a single font entry into a URL, attaching a party capability ticket
 * only to same-origin endpoints while preserving existing query parameters (like `?v=`).
 *
 * @param {string|{name?: string, url?: string}} fontEntry
 * @param {{episodeId: string, ticket?: string|null, baseOrigin?: string}} options
 * @returns {string}
 */
export function buildFontUrl(fontEntry, { episodeId, ticket = null, baseOrigin = null } = {}) {
  const effectiveOrigin = baseOrigin || (typeof window !== 'undefined' && window.location ? window.location.origin : 'http://localhost');
  const basePath = `/api/episodes/${encodeURIComponent(episodeId || '')}/fonts`;

  let rawUrl = '';
  if (typeof fontEntry === 'string') {
    if (fontEntry.startsWith('blob:') || fontEntry.startsWith('data:') || fontEntry.startsWith('http://') || fontEntry.startsWith('https://') || fontEntry.startsWith('/')) {
      rawUrl = fontEntry;
    } else {
      rawUrl = `${basePath}/${encodeURIComponent(fontEntry)}`;
    }
  } else if (fontEntry && typeof fontEntry === 'object') {
    if (fontEntry.url) {
      rawUrl = String(fontEntry.url);
    } else if (fontEntry.name) {
      rawUrl = `${basePath}/${encodeURIComponent(fontEntry.name)}`;
    }
  }

  if (!rawUrl) return '';

  // Blob or data URLs are local in-memory/inline resources; tickets are neither needed nor valid.
  if (rawUrl.startsWith('blob:') || rawUrl.startsWith('data:')) {
    return rawUrl;
  }

  const cleanTicket = ticket ? String(ticket).trim() : '';

  try {
    const parsed = new URL(rawUrl, effectiveOrigin);
    // Never leak capability tokens to external/cross-origin origins.
    const isSameOrigin = parsed.origin === effectiveOrigin;
    if (cleanTicket && isSameOrigin) {
      parsed.searchParams.set('ticket', cleanTicket);
    }

    // Protocol-relative URLs (e.g. //cdn.example.com/font.ttf)
    if (rawUrl.startsWith('//')) {
      return '//' + parsed.host + parsed.pathname + parsed.search + parsed.hash;
    }

    // Relative path on same origin (e.g. /api/episodes/...)
    if (rawUrl.startsWith('/')) {
      return parsed.pathname + parsed.search + parsed.hash;
    }

    return parsed.href;
  } catch {
    return rawUrl;
  }
}

/**
 * Resolves an array of font entries from the server into normalized URLs.
 *
 * @param {Array<string|{name?: string, url?: string}>} fonts
 * @param {{episodeId: string, ticket?: string|null, baseOrigin?: string}} options
 * @returns {string[]}
 */
export function resolveFontEntries(fonts, options = {}) {
  if (!Array.isArray(fonts)) return [];
  return fonts
    .map(entry => buildFontUrl(entry, options))
    .filter(url => Boolean(url));
}
