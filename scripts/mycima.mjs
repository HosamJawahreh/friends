import { isMatchingMovieTitle, cleanTitle } from './movie-source-metadata.mjs';

const text = value => String(value ?? '').replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
const yearFrom = value => String(value ?? '').match(/\b((?:19|20)\d{2})\b/)?.[1] || '';

export function extractMyCimaCards(cards, query) {
  const requestedYear = yearFrom(query);
  return cards.map(card => {
    const title = text(card.title);
    const year = String(card.year || yearFrom(title));
    const clean = cleanTitle(title).replace(/\s*\(?\b(?:19|20)\d{2}\b\)?\s*$/u, '').trim();
    const arabicTitle = title.match(/[\u0600-\u06ff][^|–—]*/u)?.[0]?.trim() || '';
    const englishTitle = title.match(/[A-Za-z][A-Za-z0-9:'’!,. -]*/u)?.[0]?.replace(/\s*\(?\b(?:19|20)\d{2}\b\)?\s*$/u, '').trim() || '';
    return {
      site: 'MyCima', original_title: title,
      title: year ? `${englishTitle || clean} (${year})` : (englishTitle || clean),
      arabic_title: arabicTitle, english_title: englishTitle,
      year, type: card.type || 'movie', url: card.url,
      poster: card.poster || '', description: text(card.description),
      genres: card.genres || [], available: false,
    };
  }).filter(movie => movie.url && (!requestedYear || !movie.year || requestedYear === movie.year)
    && isMatchingMovieTitle(movie.title, query, movie.year));
}

export async function searchMyCima(query, searchPage) {
  const url = `https://mycima.fly/filtering/?keywords=${encodeURIComponent(query)}`;
  const response = await searchPage.goto(url, { waitUntil: 'domcontentloaded', timeout: 15000 });
  if (!response?.ok() || new URL(searchPage.url()).hostname !== 'mycima.fly') {
    throw new Error('MyCima search is unavailable or redirected.');
  }
  const cards = await searchPage.locator('a[href]').evaluateAll(anchors => anchors.flatMap(anchor => {
    let card = anchor.closest('article, .MovieBlock, .movie-block, .GridItem, .Thumb, .post, .MovieBox, .movie-card');
    if (!card) {
      let parent = anchor.parentElement;
      for (let depth = 0; parent && depth < 4 && !card; depth += 1, parent = parent.parentElement) {
        if (parent.querySelector('img') && parent.textContent.trim().length >= 4) card = parent;
      }
    }
    const image = card?.querySelector('img');
    const title = card?.querySelector('h2,h3,.title,.Title')?.textContent?.trim() || anchor.getAttribute('title') || image?.alt || '';
    if (!card || !image || !title || !anchor.href.includes('mycima.fly') || anchor.pathname === '/') return [];
    return [{ title, url: anchor.href, poster: image.currentSrc || image.src,
      description: card.querySelector('p,.description')?.textContent?.trim() || '',
      year: card.textContent.match(/\b(?:19|20)\d{2}\b/)?.[0] || '',
      type: /مسلسل|series/i.test(card.textContent) ? 'series' : 'movie',
      genres: [...card.querySelectorAll('.genre a,.Genres a,.genres a')].map(item => item.textContent.trim()).filter(Boolean) }];
  }));
  const unique = [...new Map(cards.map(card => [card.url, card])).values()];
  return extractMyCimaCards(unique, query).slice(0, 20);
}
