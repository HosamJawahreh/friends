export function extractTopCinemaMicrodata() {
  const movie = document.querySelector('[itemscope][itemtype*="schema.org/Movie"]');
  if (!movie) return {};
  const value = element => element?.getAttribute('content') || element?.getAttribute('src')
    || element?.getAttribute('href') || element?.textContent?.trim() || '';
  const one = property => value(movie.querySelector(`[itemprop="${property}"]`));
  const many = property => [...movie.querySelectorAll(`[itemprop="${property}"]`)]
    .map(element => ({ name: value(element.querySelector('[itemprop="name"]') || element) }));
  return {
    name: one('name'), datePublished: one('datePublished'), image: one('image'),
    description: one('description'),
    genre: [...document.querySelectorAll('a[href*="/genre/"]')]
      .map(element => String(element.textContent ?? '').trim())
      .filter(Boolean),
    director: many('director'), author: many('author'), actor: many('actor'),
    imdbRating: one('ratingValue'),
  };
}
