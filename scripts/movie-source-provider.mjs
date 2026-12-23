import { searchTopCinema } from './topcinema.mjs';
import { searchShoofAflam } from './shoofaflam.mjs';
import { topCinemaHosts } from './movie-source-sites.mjs';

export async function searchProvider(context, site, query) {
  const page = await context.newPage();
  try {
    const landing = await page.goto(site.origin, {
      waitUntil: 'domcontentloaded', timeout: Number(process.env.MOVIE_SOURCE_NAVIGATION_TIMEOUT_MS || 12000),
    });
    const actualOrigin = new URL(page.url()).origin;
    const isExpectedHost = site.name === 'TopCinema'
      ? topCinemaHosts.includes(new URL(page.url()).hostname)
      : actualOrigin === site.origin;
    if (!landing?.ok() || !isExpectedHost) {
      throw new Error(`${site.name} host is unavailable or redirected.`);
    }
    const requestJson = async url => {
      if (new URL(url).origin !== actualOrigin) throw new Error('Provider API host is invalid.');
      const result = await page.evaluate(async ({ endpoint, timeoutMs }) => {
        const response = await fetch(endpoint, {
          redirect: 'manual', signal: AbortSignal.timeout(timeoutMs),
        });
        if (response.type === 'opaqueredirect' || response.status >= 300 && response.status < 400) {
          return { error: 'Provider API redirected.' };
        }
        if (!response.ok) return { error: `Provider API returned HTTP ${response.status}.` };
        return { data: await response.json() };
      }, { endpoint: url, timeoutMs: Number(process.env.MOVIE_SOURCE_HTTP_TIMEOUT_MS || 12000) });
      if (result.error) throw new Error(result.error);
      return result.data;
    };
    if (site.name === 'Shoof Aflam') {
      return await searchShoofAflam(query, requestJson);
    }
    const readMicrodata = async url => {
      const response = await page.goto(url, {
        waitUntil: 'domcontentloaded', timeout: Number(process.env.MOVIE_SOURCE_NAVIGATION_TIMEOUT_MS || 12000),
      });
      if (!response?.ok() || !topCinemaHosts.includes(new URL(page.url()).hostname)) {
        throw new Error('TopCinema movie page is unavailable or redirected.');
      }
      return page.evaluate(() => {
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
          genre: [...document.querySelectorAll('a[href*="/genre/"]')].map(element => element.textContent.trim()).filter(Boolean),
          director: many('director'), author: many('author'), actor: many('actor'),
          imdbRating: one('ratingValue'),
        };
      });
    };
    return await searchTopCinema(query, requestJson, readMicrodata, actualOrigin);
  } finally {
    await page.close().catch(() => {});
  }
}
