import { randomUUID } from 'node:crypto';
import {
  authorizedMediaHosts,
  aflaamHosts,
  myCimaHosts,
  sites,
  topCinemaHosts,
} from './movie-source-sites.mjs';

const providerHosts = {
  Aflaam: aflaamHosts,
  MyCima: myCimaHosts,
  TopCinema: topCinemaHosts,
};

function approvedHost(value, allowedHosts) {
  try {
    const url = new URL(value);
    return url.protocol === 'https:' && !url.username && !url.password && !url.port
      && allowedHosts.some(host => url.hostname === host || url.hostname.endsWith(`.${host}`));
  } catch {
    return false;
  }
}

function safeReason(error) {
  return String(error?.message || 'Resolution failed.')
    .replace(/https?:\/\/[^\s"']+/giu, '[redacted URL]')
    .replace(/(cookie|authorization)\s*:\s*[^\r\n]+/giu, '$1: [redacted]');
}

export function buildOracleMovieImportPayload(movie, variant, idempotencyKey = randomUUID()) {
  const provider = movie?.provider;
  const mediaUrl = variant?.url;
  let mediaHost = '';
  try {
    mediaHost = typeof mediaUrl === 'string' ? new URL(mediaUrl).hostname : '';
  } catch {
    throw new Error('The movie import payload failed local validation.');
  }
  const sourceUrl = movie?.source_url;
  if (!sites.some(site => site.name === provider) || !approvedHost(mediaUrl, authorizedMediaHosts())
    || !approvedHost(sourceUrl, providerHosts[provider])
    || typeof movie?.title !== 'string' || movie.title.trim() === ''
    || typeof variant?.quality !== 'string' || !/^\d{3,4}p$/u.test(variant.quality)
    || !Number.isSafeInteger(Number(variant?.content_length)) || Number(variant.content_length) < 10_000_000
    || typeof variant?.filename !== 'string' || variant.filename.trim() === ''
    || typeof variant?.referer !== 'string' || !approvedHost(variant.referer, [
      ...Object.values(providerHosts).flat(),
      ...authorizedMediaHosts(),
    ])
    || typeof variant?.user_agent !== 'string' || variant.user_agent.trim() === ''
    || variant?.supports_range !== true) {
    throw new Error('The movie import payload failed local validation.');
  }

  if (variant.cookie && variant.cookie_host !== mediaHost) {
    throw new Error('Media cookies are not scoped to the final media host.');
  }

  const sources = { [provider]: sourceUrl, ...(movie.sources || {}) };
  const externalId = String(movie.external_id || movie.post_id || decodeURIComponent(
    new URL(sourceUrl).pathname.split('/').filter(Boolean).at(-1) || '',
  ));
  if (!externalId) {
    throw new Error('The movie import payload failed local validation.');
  }
  const payload = {
    provider,
    external_id: externalId,
    source_url: sourceUrl,
    title: movie.title.trim(),
    original_title: movie.original_title || movie.title.trim(),
    year: movie.year ? Number(movie.year) : undefined,
    description: movie.description || '',
    poster_url: movie.poster || undefined,
    genres: Array.isArray(movie.genres) ? movie.genres : [],
    director: Array.isArray(movie.director) ? movie.director : [],
    writers: Array.isArray(movie.writers) ? movie.writers : [],
    cast: Array.isArray(movie.cast) ? movie.cast : [],
    imdb_rating: movie.imdb_rating || undefined,
    displayed_rating: movie.displayed_rating || undefined,
    original_language: movie.original_language || undefined,
    subtitle_language: movie.subtitle_language || undefined,
    metadata_providers: Array.isArray(movie.metadata_providers) ? movie.metadata_providers : [provider],
    metadata_provenance: movie.metadata_provenance || {},
    quality: variant.quality,
    server: variant.server || mediaHost,
    filename: variant.filename,
    media_url: mediaUrl,
    download_referer: variant.referer,
    user_agent: variant.user_agent,
    content_length: Number(variant.content_length),
    supports_range: true,
    idempotency_key: idempotencyKey,
    fallback_sources: Object.fromEntries(Object.entries(sources).filter(([name]) => name !== provider)),
  };

  if (variant.cookie) {
    payload.cookie = variant.cookie;
    payload.cookie_host = mediaHost;
  }

  return payload;
}

export async function submitOracleMovieImport(payload, {
  endpoint = process.env.ORACLE_MOVIE_IMPORT_ENDPOINT,
  token = process.env.ORACLE_MOVIE_IMPORT_TOKEN,
  fetchImplementation = fetch,
  timeoutMs = 20000,
} = {}) {
  let target;
  try {
    target = new URL(endpoint);
  } catch {
    throw new Error('The InterServer import endpoint is not configured.');
  }
  if (target.protocol !== 'https:' || target.username || target.password || target.port
    || typeof token !== 'string' || token.length < 32) {
    throw new Error('The InterServer import endpoint or resolver token is invalid.');
  }

  let response;
  try {
    response = await fetchImplementation(target.href, {
      method: 'POST',
      redirect: 'error',
      signal: AbortSignal.timeout(timeoutMs),
      headers: {
        Authorization: `Bearer ${token}`,
        Accept: 'application/json',
        'Content-Type': 'application/json',
      },
      body: JSON.stringify(payload),
    });
  } catch {
    throw new Error('The InterServer import endpoint could not be reached.');
  }

  let acknowledgement;
  try {
    acknowledgement = await response.json();
  } catch {
    throw new Error('The InterServer import endpoint returned an invalid acknowledgement.');
  }
  if (!response.ok || acknowledgement?.accepted !== true
    || (typeof acknowledgement?.import_id !== 'string' && typeof acknowledgement?.import_id !== 'number')
    || typeof acknowledgement?.queue_status !== 'string') {
    throw new Error('The InterServer import endpoint did not accept the movie import.');
  }

  return {
    import_id: acknowledgement.import_id,
    accepted: true,
    queue_status: acknowledgement.queue_status,
    duplicate: acknowledgement.duplicate === true,
  };
}

export async function resolveAndSubmitOracleMovieImport({ movie, resolveProvider, submit = submitOracleMovieImport }) {
  const sources = movie?.sources || { [movie?.provider]: movie?.source_url };
  const idempotencyKey = movie?.idempotency_key || randomUUID();
  const errors = [];
  for (const site of sites) {
    const sourceUrl = sources[site.name];
    if (typeof sourceUrl !== 'string') {
      continue;
    }
    let variants;
    try {
      variants = await resolveProvider(site.name, sourceUrl);
    } catch (error) {
      errors.push({ provider: site.name, reason: safeReason(error) });
      continue;
    }

    const variant = Array.isArray(variants)
      ? variants.find(candidate => candidate?.quality === movie?.preferred_quality) || variants[0]
      : null;
    if (!variant) {
      errors.push({ provider: site.name, reason: 'No valid media response.' });
      continue;
    }

    let payload;
    try {
      payload = buildOracleMovieImportPayload(
        { ...movie, provider: site.name, source_url: sourceUrl, sources: { ...sources, [site.name]: sourceUrl } },
        variant,
        idempotencyKey,
      );
    } catch (error) {
      errors.push({ provider: site.name, reason: safeReason(error) });
      continue;
    }
    const acknowledgement = await submit(payload);
    return {
      provider: site.name,
      quality: variant.quality,
      server: variant.server,
      ...acknowledgement,
      acknowledgement,
    };
  }

  const failure = new Error('No configured movie provider returned an importable file.');
  failure.providerErrors = errors;
  throw failure;
}
