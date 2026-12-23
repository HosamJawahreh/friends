import { aflaamHosts } from './movie-source-sites.mjs';
import { cleanTitle, isMatchingMovieTitle } from './movie-source-metadata.mjs';

const defaultOrigin = 'https://aflaam.com';
const yearFrom = value => String(value ?? '').match(/\b((?:19|20)\d{2})\b/u)?.[1] || '';
const plainText = value => String(value ?? '').replace(/<[^>]*>/g, ' ').replace(/\s+/gu, ' ').trim();

function titleWithYear(title, year) {
  const cleaned = cleanTitle(title);
  return year && !yearFrom(cleaned) ? `${cleaned} (${year})` : cleaned;
}

export function extractAflaamExternalId(value) {
  try {
    const url = new URL(value);
    if (url.protocol !== 'https:' || url.hostname !== 'aflaam.com' || url.username || url.password || url.port) {
      return '';
    }

    return url.pathname.match(/^\/(?:movie|series)\/(\d+)\/[a-z0-9-]+\/?$/iu)?.[1] || '';
  } catch {
    return '';
  }
}

async function navigateWithBoundedRetry(page, url, waitUntil) {
  const timeout = Math.max(1000, Number(process.env.ORACLE_PAGE_NAVIGATION_TIMEOUT_MS || 30000));
  let lastError;

  for (let attempt = 1; attempt <= 2; attempt += 1) {
    try {
      return await page.goto(url, { waitUntil, timeout });
    } catch (error) {
      lastError = error;
      if (attempt < 2) {
        await new Promise(resolve => setTimeout(resolve, 500));
      }
    }
  }

  throw lastError;
}

function languageCode(value) {
  const normalized = String(value ?? '').trim().toLowerCase();
  const knownLanguages = new Map([
    ['الإنجليزية', 'en'], ['الانجليزية', 'en'], ['english', 'en'],
    ['العربية', 'ar'], ['عربي', 'ar'], ['arabic', 'ar'],
    ['الفرنسية', 'fr'], ['french', 'fr'], ['الإسبانية', 'es'], ['spanish', 'es'],
    ['التركية', 'tr'], ['turkish', 'tr'], ['الكورية', 'ko'], ['korean', 'ko'],
    ['الهندية', 'hi'], ['hindi', 'hi'],
  ]);

  return knownLanguages.get(normalized) || (/^[a-z]{2,3}$/u.test(normalized) ? normalized : '');
}

export function extractAflaamCards(cards) {
  const uniqueCards = new Map();

  for (const card of cards) {
    let url;
    try {
      url = new URL(card.url);
    } catch {
      continue;
    }

    const externalId = extractAflaamExternalId(url.href);
    if (url.protocol !== 'https:' || !aflaamHosts.includes(url.hostname) || !externalId) {
      continue;
    }

    const type = url.pathname.toLowerCase().startsWith('/series/') ? 'series' : 'movie';
    const title = plainText(card.title);
    if (!title) {
      continue;
    }

    uniqueCards.set(url.href, {
      site: 'Aflaam',
      external_id: externalId,
      original_title: title,
      title: titleWithYear(title, card.year || yearFrom(title)),
      year: String(card.year || yearFrom(title)),
      type,
      url: url.href,
      poster: /^https:\/\//iu.test(card.poster || '') ? card.poster : '',
      description: plainText(card.description),
      genres: Array.isArray(card.genres) ? card.genres.map(plainText).filter(Boolean) : [],
      imdb_rating: card.imdb_rating ? String(card.imdb_rating) : '',
      available: false,
    });
  }

  return [...uniqueCards.values()];
}

export function normalizeAflaamDetail(result, detail, requestedTitle) {
  if (!result || result.type !== 'movie') {
    return null;
  }

  const originalTitle = plainText(detail.title || result.original_title);
  const year = String(detail.year || yearFrom(originalTitle) || result.year || '');
  const title = titleWithYear(originalTitle, year);
  const titleMatches = [originalTitle, result.original_title, title]
    .some(candidate => isMatchingMovieTitle(candidate, requestedTitle, year));

  if (!titleMatches) {
    return null;
  }

  return {
    ...result,
    original_title: originalTitle,
    title,
    year,
    poster: /^https:\/\//iu.test(detail.poster || '') ? detail.poster : result.poster,
    description: plainText(detail.description || result.description),
    genres: detail.genres?.length ? detail.genres : result.genres,
    director: detail.director || [],
    writers: detail.writers || [],
    cast: detail.cast || [],
    imdb_rating: detail.imdb_rating || result.imdb_rating,
    original_language: languageCode(detail.original_language),
    original_language_label: plainText(detail.original_language),
    subtitle_language: languageCode(detail.subtitle_language),
    subtitle_language_label: plainText(detail.subtitle_language),
    subtitle_languages: languageCode(detail.subtitle_language) ? [languageCode(detail.subtitle_language)] : [],
    available: false,
  };
}

export function extractAflaamQualityOptions(anchors) {
  const uniqueOptions = new Map();
  for (const anchor of anchors) {
    let url;
    try {
      url = new URL(anchor.url);
    } catch {
      continue;
    }
    const qualityGroup = plainText(anchor.quality_group);
    const quality = qualityGroup.match(/\b(\d{3,4})\s*p\b/iu)?.[1];
    if (url.protocol !== 'https:' || url.hostname !== 'aflaam.com'
      || !/^\/download\/\d+\/\d+\/[a-z0-9-]+\/?$/iu.test(url.pathname) || !quality) {
      continue;
    }
    const displayedSize = qualityGroup.replace(new RegExp(`\\b${quality}\\s*p\\b`, 'iu'), '').replace(/\s+/gu, ' ').trim();
    uniqueOptions.set(url.href, {
      quality: `${quality}p`,
      displayed_size: displayedSize,
      download_page_url: url.href,
    });
  }

  return [...uniqueOptions.values()].sort((left, right) => {
    const leftQuality = Number(left.quality.replace('p', ''));
    const rightQuality = Number(right.quality.replace('p', ''));
    return Number(rightQuality === 720) - Number(leftQuality === 720) || rightQuality - leftQuality;
  });
}

function qualityOptions(page) {
  return page.locator('a.link-download[href]').evaluateAll(anchors => anchors.map(anchor => ({
    url: anchor.href,
    quality_group: anchor.closest('.qualities')?.innerText || '',
  })));
}

async function extractPageCards(page) {
  return page.locator('a.box[href]').evaluateAll(anchors => anchors.map(anchor => {
    const image = anchor.querySelector('.entry-image img, img');
    const title = anchor.querySelector('.entry-title')?.textContent?.trim()
      || image?.getAttribute('alt')?.trim()
      || '';

    return {
      title,
      url: anchor.href,
      poster: image?.currentSrc || image?.src || '',
      description: anchor.querySelector('[data-description]')?.getAttribute('data-description') || '',
      year: title.match(/\b(?:19|20)\d{2}\b/u)?.[0] || '',
      imdb_rating: anchor.querySelector('.label.rating')?.textContent?.trim().replace(/[^\d.]/gu, '') || '',
      type: anchor.pathname.startsWith('/series/') ? 'series' : 'movie',
    };
  }).filter(card => card.title && card.url));
}

async function extractPageDetail(page) {
  return page.evaluate(() => {
    const movieText = document.querySelector('.page-movie')?.innerText || document.body.innerText;
    const metadata = property => document.querySelector(`meta[property="${property}"]`)?.content || '';
    const year = movieText.match(/سنة\s*(?:الإنتاج|الانتاج|الإصدار|الاصدار)\s*[:：]?\s*((?:19|20)\d{2})/u)?.[1] || '';
    const originalLanguage = movieText.match(/اللغة\s*[:：]?\s*([\p{L} -]+?)(?=\s+الترجمة|$)/u)?.[1]?.trim() || '';
    const subtitleLanguage = movieText.match(/الترجمة\s*[:：]?\s*([\p{L} -]+?)(?=\s+(?:الكل|التحميل|التفاصيل)|$)/u)?.[1]?.trim() || '';
    const rating = movieText.match(/تقييم\s*IMDb\s*(?:10\s*\/\s*)?([\d.]+)/iu)?.[1] || '';

    return {
      title: document.querySelector('.page-movie h1, .page-movie h2, h1')?.textContent?.trim()
        || metadata('og:title').replace(/\s*\|.*$/u, '').trim(),
      year,
      description: metadata('og:description') || document.querySelector('meta[name="description"]')?.content || '',
      poster: metadata('og:image'),
      original_language: originalLanguage,
      subtitle_language: subtitleLanguage,
      imdb_rating: rating,
      genres: Array.from(document.querySelectorAll('.page-movie a[href*="category"], .page-movie .genres a'))
        .map(anchor => anchor.textContent.trim()).filter(Boolean),
      cast: Array.from(document.querySelectorAll('.page-movie .cast a, .page-movie [itemprop="actor"]'))
        .map(actor => actor.textContent.trim()).filter(Boolean),
    };
  });
}

export async function searchAflaam(query, page, origin = defaultOrigin) {
  const requestedYear = yearFrom(query);
  const titleQuery = String(query).replace(/\b(?:19|20)\d{2}\b/gu, ' ').replace(/[()[\]]/gu, ' ').replace(/\s+/gu, ' ').trim();
  const queries = [query.trim()];
  if (titleQuery && titleQuery.toLowerCase() !== query.trim().toLowerCase()) {
    queries.push(titleQuery);
  }

  const cards = new Map();
  let rawCount = 0;
  for (const searchQuery of queries) {
    const searchUrl = new URL('/search', origin);
    searchUrl.searchParams.set('q', searchQuery);
    const response = await navigateWithBoundedRetry(page, searchUrl.href, 'domcontentloaded');
    const actualUrl = new URL(page.url());
    if (!response?.ok() || !aflaamHosts.includes(actualUrl.hostname) || actualUrl.pathname !== '/search') {
      throw new Error('Aflaam search is unavailable or redirected.');
    }

    for (const card of await extractPageCards(page)) {
      cards.set(card.url, card);
    }
    rawCount = cards.size;

    const results = [];
    for (const card of [...cards.values()].slice(0, 20)) {
      const detailResponse = await navigateWithBoundedRetry(page, card.url, 'commit');
      const detailUrl = new URL(page.url());
      if (!detailResponse?.ok() || !aflaamHosts.includes(detailUrl.hostname)
        || !/^\/(?:movie|series)\//u.test(detailUrl.pathname)) {
        continue;
      }
      await page.locator('.page-movie').waitFor({ state: 'attached', timeout: 5000 }).catch(() => {});

      const detail = await extractPageDetail(page);
      const normalized = normalizeAflaamDetail(card, detail, query);
      if (normalized && (!requestedYear || normalized.year === requestedYear)) {
        normalized.quality_options = extractAflaamQualityOptions(await qualityOptions(page));
        results.push(normalized);
      }
    }

    if (results.length > 0) {
      return { results: results.slice(0, 20), status: 'MATCH_FOUND', raw_count: rawCount };
    }
  }

  return {
    results: [],
    status: rawCount ? 'NO_MATCH' : 'NO_RESULTS_RETURNED',
    raw_count: rawCount,
  };
}
