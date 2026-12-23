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

export async function postOracleJson(endpoint, token, payload, fetchImplementation = fetch) {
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
      signal: AbortSignal.timeout(20000),
      headers: {
        Authorization: `Bearer ${token}`,
        Accept: 'application/json',
        'Content-Type': 'application/json',
      },
      body: payload === undefined ? undefined : JSON.stringify(payload),
    });
  } catch {
    throw new Error('The Laravel API could not be reached over HTTPS.');
  }

  if (response.status === 204) {
    return null;
  }
  let data;
  try {
    data = await response.json();
  } catch {
    throw new Error('The Laravel API returned invalid JSON.');
  }
  if (!response.ok) {
    throw new Error('The Laravel API rejected the Oracle task response.');
  }

  return data;
}
