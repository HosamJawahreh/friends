import { isMatchingMovieTitle, cleanTitle } from './movie-source-metadata.mjs';

const text = value => String(value ?? '').replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
const yearFrom = value => String(value ?? '').match(/\b((?:19|20)\d{2})\b/)?.[1] || '';

export function queryWithoutYear(query) {
  return String(query ?? '').replace(/\b(?:19|20)\d{2}\b/g, ' ').replace(/[()[\]]/g, ' ').replace(/\s+/g, ' ').trim();
}

export function extractMyCimaCards(cards, query) {
  const requestedYear = yearFrom(query);
  return [...new Map(cards.map(card => {
    const title = text(card.title);
    const year = String(card.year || yearFrom(title));
    const clean = cleanTitle(title)
      .replace(/\b(?:19|20)\d{2}\b/g, ' ')
      .replace(/\s+(?:مشاهدة|تحميل|مترجم|مدبلج|كامل|اون\s*لاين|اونلاين|online|HD|FHD|BluRay)(?:\s|$).*$/iu, '')
      .replace(/\s+/g, ' ').trim();
    const arabicTitle = title.match(/[\u0600-\u06ff][^|–—]*/u)?.[0]?.trim() || '';
    const englishTitle = title.match(/[A-Za-z][A-Za-z0-9:'’!,. -]*/u)?.[0]
      ?.replace(/\s*\(?\b(?:19|20)\d{2}\b\)?\s*$/u, '').trim() || '';
    const usableEnglishTitle = /^(?:HD|FHD|BluRay|WEB-DL)$/i.test(englishTitle) ? '' : englishTitle;
    let url;
    try {
      url = new URL(card.url);
    } catch {
      return [null, null];
    }
    if (url.protocol !== 'https:' || url.hostname !== 'mycima.fly' || url.pathname === '/'
      || /(?:filtering|category|genre|contact|privacy|terms|dmca|app-download)/i.test(url.pathname)) {
      return [null, null];
    }
    const result = {
      site: 'MyCima', original_title: title,
      title: year ? `${usableEnglishTitle || clean} (${year})` : (usableEnglishTitle || clean),
      arabic_title: arabicTitle, english_title: englishTitle,
      year, type: card.type || 'movie', url: url.href,
      poster: card.poster || '', description: text(card.description),
      genres: card.genres || [], available: false,
    };
    return [url.href, result];
  }).filter(([key, result]) => key && result)).values()]
    .filter(movie => (!requestedYear || !movie.year || requestedYear === movie.year)
      && isMatchingMovieTitle(movie.title, query, movie.year));
}

export async function searchMyCima(query, searchPage) {
  const titleQuery = queryWithoutYear(query);
  const searchQueries = [query, ...(titleQuery && titleQuery.toLowerCase() !== query.toLowerCase() ? [titleQuery] : [])];
  const rawCards = new Map();
  for (const searchQuery of searchQueries) {
    const url = `https://mycima.fly/filtering/?keywords=${encodeURIComponent(searchQuery)}`;
    const response = await searchPage.goto(url, { waitUntil: 'domcontentloaded', timeout: 15000 });
    if (!response?.ok() || new URL(searchPage.url()).hostname !== 'mycima.fly') {
      throw new Error('MyCima search is unavailable or redirected.');
    }
    const cards = await searchPage.locator('.BlocksHolder .GridItem .Thumb--GridItem > a[href]')
      .evaluateAll(anchors => anchors.map(anchor => {
        const item = anchor.closest('.GridItem');
        const image = item?.querySelector('img');
        const title = (anchor.innerText || anchor.getAttribute('title') || '').replace(/\s+/g, ' ').trim();
        const pathname = new URL(anchor.href).pathname;
        return {
          title, url: anchor.href,
          poster: image?.currentSrc || image?.src || '',
          description: item?.querySelector('.description,p')?.textContent?.trim() || '',
          year: title.match(/\b(?:19|20)\d{2}\b/)?.[0] || '',
          type: /مسلسل|series/i.test(`${title} ${pathname}`) ? 'series' : 'movie',
          genres: [...(item?.querySelectorAll('.genre a,.Genres a,.genres a') || [])].map(entry => entry.textContent.trim()).filter(Boolean),
        };
      }).filter(card => card.title && card.url));
    for (const card of cards) rawCards.set(card.url, card);
    if (extractMyCimaCards([...rawCards.values()], query).length > 0) break;
  }
  const results = extractMyCimaCards([...rawCards.values()], query).slice(0, 20);
  return {
    results,
    status: results.length ? 'MATCH_FOUND' : rawCards.size ? 'NO_MATCH' : 'NO_RESULTS_RETURNED',
    raw_count: rawCards.size,
  };
}
