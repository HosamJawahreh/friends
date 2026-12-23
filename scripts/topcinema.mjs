import { allowedMovieUrl, sites } from './movie-source-sites.mjs';
import { cleanTitle, isMatchingMovieTitle, movieListingQuery } from './movie-source-metadata.mjs';

const defaultOrigin = sites.find(site => site.name === 'TopCinema').origin;
const text = value => String(value ?? '').replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
const yearFrom = value => String(value ?? '').match(/\b((?:19|20)\d{2})\b/)?.[1] || '';
const names = value => (Array.isArray(value) ? value : value ? [value] : [])
  .map(item => text(typeof item === 'object' ? item.name : item)).filter(Boolean);

export function normalizeTopCinemaPost(post, microdata = {}) {
  if (!Number.isInteger(post?.id) || !allowedMovieUrl(post?.link)) return null;
  const originalTitle = text(microdata.name || post.title?.rendered || post.title);
  const year = yearFrom(originalTitle);
  const title = cleanTitle(originalTitle).replace(/\s*\(?\b(?:19|20)\d{2}\b\)?\s*$/u, '').trim();
  const poster = microdata.image || post._embedded?.['wp:featuredmedia']?.[0]?.source_url || '';
  const rating = microdata.imdbRating || '';
  return {
    site: 'TopCinema', post_id: post.id, original_title: originalTitle,
    title: year ? `${title} (${year})` : title, year, url: post.link,
    poster: /^https:\/\//i.test(poster) ? poster : '',
    description: text(microdata.description || post.excerpt?.rendered || post.content?.rendered),
    genres: names(microdata.genre), director: names(microdata.director),
    writers: names(microdata.author || microdata.writer), cast: names(microdata.actor),
    imdb_rating: rating ? String(rating) : '', available: false,
  };
}

export async function searchTopCinema(query, requestJson, readMicrodata, origin = defaultOrigin) {
  const searchUrl = `${origin}/wp-json/wp/v2/search?search=${encodeURIComponent(movieListingQuery(query))}&per_page=100`;
  const entries = await requestJson(searchUrl);
  if (!Array.isArray(entries)) throw new Error('TopCinema search returned invalid JSON.');
  const requestedYear = yearFrom(query);
  const searchWords = movieListingQuery(query).toLowerCase().split(/\s+/).filter(Boolean);
  const candidates = entries
    .filter(entry => {
      if (!Number.isInteger(entry.id) || !allowedMovieUrl(entry.url || entry.link)) return false;
      const listingTitle = text(entry.title);
      const listingYear = yearFrom(listingTitle);
      if (requestedYear && listingYear && requestedYear !== listingYear) return false;

      return isMatchingMovieTitle(listingTitle, query)
        || searchWords.every(word => listingTitle.toLowerCase().includes(word));
    })
    .sort((left, right) => Number(yearFrom(right.title) === requestedYear) - Number(yearFrom(left.title) === requestedYear))
    .slice(0, 4);
  const results = [];
  for (const entry of candidates) {
    const post = await requestJson(`${origin}/wp-json/wp/v2/posts/${entry.id}?_embed=1`);
    if (!allowedMovieUrl(post?.link)) continue;
    const microdata = await readMicrodata(post.link);
    const result = normalizeTopCinemaPost(post, microdata);
    if (result && isMatchingMovieTitle(result.title, query, result.year)) {
      results.push(result);
      if (results.length === 4) break;
    }
  }
  return results;
}
