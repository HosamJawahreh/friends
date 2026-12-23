import { authorizedMediaHosts, aflaamHosts } from './movie-source-sites.mjs';

function validHttpsUrl(value, hosts) {
  try {
    const url = new URL(value);
    return url.protocol === 'https:' && !url.username && !url.password && !url.port
      && hosts.some(host => url.hostname === host || url.hostname.endsWith(`.${host}`));
  } catch {
    return false;
  }
}

export function buildAflaamImportPayload(task, variant) {
  const movie = task?.request || {};
  const sourceUrl = movie.source_url;
  const mediaUrl = variant?.url;
  let mediaHost = '';
  try {
    mediaHost = new URL(mediaUrl).hostname;
  } catch {
    throw new Error('Aflaam resolution did not return a valid media file.');
  }

  if (task?.operation !== 'resolve' || typeof task.task_id !== 'string'
    || !validHttpsUrl(sourceUrl, aflaamHosts)
    || !validHttpsUrl(mediaUrl, authorizedMediaHosts())
    || typeof movie.title !== 'string' || movie.title.trim() === ''
    || typeof variant.quality !== 'string' || !/^\d{3,4}p$/u.test(variant.quality)
    || typeof variant.filename !== 'string' || variant.filename.trim() === ''
    || typeof variant.referer !== 'string' || !validHttpsUrl(variant.referer, aflaamHosts)
    || typeof variant.user_agent !== 'string' || variant.user_agent.trim() === ''
    || !Number.isSafeInteger(Number(variant.content_length)) || Number(variant.content_length) < 10_000_000
    || variant.supports_range !== true
    || (variant.cookie && variant.cookie_host !== mediaHost)) {
    throw new Error('Aflaam resolution did not return a valid import payload.');
  }

  const payload = {
    provider: 'Aflaam',
    task_id: task.task_id,
    attempt: task.attempt,
    existing_import_id: movie.existing_import_id || undefined,
    external_id: String(movie.external_id || ''),
    source_url: sourceUrl,
    title: movie.title.trim(),
    original_title: movie.original_title || movie.title.trim(),
    year: movie.year ? Number(movie.year) : undefined,
    description: movie.description || '',
    poster_url: movie.poster_url || undefined,
    genres: Array.isArray(movie.genres) ? movie.genres : [],
    director: Array.isArray(movie.director) ? movie.director : [],
    writers: Array.isArray(movie.writers) ? movie.writers : [],
    cast: Array.isArray(movie.cast) ? movie.cast : [],
    imdb_rating: movie.imdb_rating ? Number(movie.imdb_rating) : undefined,
    original_language: movie.original_language || undefined,
    subtitle_languages: Array.isArray(movie.subtitle_languages) ? movie.subtitle_languages : [],
    selected_quality: variant.quality,
    server: variant.server || mediaHost,
    filename: variant.filename,
    fresh_media_url: mediaUrl,
    download_referer: variant.referer,
    user_agent: variant.user_agent,
    content_length: Number(variant.content_length),
    supports_range: true,
    idempotency_key: movie.idempotency_key,
  };

  if (variant.cookie) {
    payload.cookie = variant.cookie;
    payload.cookie_host = mediaHost;
  }

  return payload;
}

export async function postOracleJson(endpoint, token, payload, fetchImplementation = fetch, requestSignal = null) {
  let target;
  try {
    target = new URL(endpoint);
  } catch {
    throw new Error('An Oracle HTTPS API endpoint is not configured.');
  }
  if (target.protocol !== 'https:' || target.username || target.password || target.port
    || typeof token !== 'string' || token.length < 32) {
    throw new Error('The Oracle API endpoint or bearer token is invalid.');
  }

  let response;
  try {
    response = await fetchImplementation(target.href, {
      method: 'POST',
      redirect: 'error',
      signal: requestSignal
        ? AbortSignal.any([AbortSignal.timeout(20000), requestSignal])
        : AbortSignal.timeout(20000),
      headers: {
        Authorization: `Bearer ${token}`,
        Accept: 'application/json',
        'Content-Type': 'application/json',
      },
      body: payload === undefined ? undefined : JSON.stringify(payload),
    });
  } catch (error) {
    const cause = String(error?.cause?.code || error?.code || error?.name || 'network error')
      .replace(/[^A-Za-z0-9_. -]/gu, '')
      .slice(0, 80);
    throw new Error(`Laravel API transport failure: no HTTP response over HTTPS (${cause}).`, { cause: error });
  }

  if (response.status === 204) {
    return null;
  }

  const contentType = response.headers?.get?.('content-type')?.split(';', 1)[0]?.trim().toLowerCase() || 'unknown';
  let responseText;
  try {
    responseText = await response.text();
  } catch (error) {
    throw new Error(`Laravel API HTTP ${response.status} (${contentType}; unreadable response body).`, { cause: error });
  }

  let data;
  let responseKind = 'non-JSON';
  if (responseText.trim() === '') {
    responseKind = 'empty';
  } else {
    try {
      data = JSON.parse(responseText);
      responseKind = 'JSON';
    } catch {
      responseKind = /^\s*(?:<!doctype\s+html|<html\b)/iu.test(responseText) || contentType === 'text/html'
        ? 'HTML'
        : 'malformed JSON';
    }
  }

  if (!response.ok) {
    const message = typeof data?.message === 'string' ? sanitizeApiDiagnostic(data.message) : '';
    const validation = formatValidationErrors(data?.errors);
    const details = [message, validation].filter(Boolean).join('; ');
    throw Object.assign(new Error([
      `Laravel API HTTP ${response.status} (${contentType}; response=${responseKind})`,
      details || (responseKind === 'HTML' ? 'Laravel returned an HTML error page.' : 'request was rejected.'),
    ].join(': ')), { httpStatus: response.status, contentType, responseKind });
  }

  if (responseKind !== 'JSON') {
    throw Object.assign(
      new Error(`Laravel API HTTP ${response.status} (${contentType}; response=${responseKind}).`),
      { httpStatus: response.status, contentType, responseKind },
    );
  }

  return data;
}

function sanitizeApiDiagnostic(value) {
  return String(value)
    .replace(/https?:\/\/[^\s"']+/giu, '[redacted URL]')
    .replace(/(?:bearer\s+)[A-Za-z0-9._~+/-]+=*/giu, 'Bearer [redacted]')
    .replace(/((?:cookie|authorization)\s*:\s*)[^\r\n]+/giu, '$1[redacted]')
    .replace(/\b[a-f0-9]{32,}\b/giu, '[redacted token]')
    .slice(0, 240);
}

function formatValidationErrors(errors) {
  if (!errors || typeof errors !== 'object' || Array.isArray(errors)) {
    return '';
  }

  const entries = Object.entries(errors).slice(0, 12).map(([field, messages]) => {
    const safeField = String(field).replace(/[^A-Za-z0-9_.-]/gu, '').slice(0, 100) || 'unknown';
    const safeMessages = (Array.isArray(messages) ? messages : [messages])
      .slice(0, 3)
      .map(sanitizeApiDiagnostic)
      .filter(Boolean);

    return safeMessages.length ? `${safeField}=${safeMessages.join(', ')}` : safeField;
  });

  return entries.length ? `validation: ${entries.join(' | ')}` : '';
}
