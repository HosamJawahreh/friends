import { isMatchingMovieTitle } from './movie-source-metadata.mjs';

const origin = 'https://shoofaflam.tv';
const text = value => String(value ?? '').replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();

export function normalizeShoofMovie(entry) {
  if (!entry || entry.type !== 'movie' || !/^[a-z0-9-]+$/i.test(entry.slug || '')) return null;
  const year = String(entry.year || '');
  const title = text(entry.title_en || entry.title_ar);
  const posterPath = String(entry.poster_path || '');
  const poster = posterPath.startsWith('https://') ? posterPath
    : posterPath.startsWith('/') ? `https://image.tmdb.org/t/p/w500${posterPath}` : '';
  return {
    site: 'Shoof Aflam', original_title: title, title: year ? `${title} (${year})` : title,
    year, url: `${origin}/embed/${entry.slug}/`, poster,
    description: text(entry.description || ''),
    genres: Array.isArray(entry.genres) ? entry.genres : entry.genre ? [text(entry.genre)] : [],
    director: [], writers: [], cast: [], displayed_rating: entry.rating ?? null,
    available: false,
  };
}

export async function searchShoofAflam(query, requestJson) {
  const firstLetter = query.trim().charAt(0).toLowerCase();
  const endpoint = /^[a-z]$/.test(firstLetter)
    ? `${origin}/api/search/${firstLetter}.json`
    : `${origin}/api/titles.json`;
  const payload = await requestJson(endpoint);
  const entries = Array.isArray(payload) ? payload : Array.isArray(payload?.titles) ? payload.titles : [];
  return entries.map(normalizeShoofMovie)
    .filter(movie => movie && isMatchingMovieTitle(movie.title, query, movie.year))
    .slice(0, 20);
}
