import { searchTopCinema } from './topcinema.mjs';
import { aflaamHosts, myCimaHosts, topCinemaHosts } from './movie-source-sites.mjs';
import { installMoviePageAdBlocking } from './movie-source-adblock.mjs';
import { extractTopCinemaMicrodata } from './topcinema-microdata.mjs';
import { searchMyCima } from './mycima.mjs';
import { searchAflaam } from './aflaam.mjs';

export async function searchProvider(context, site, query) {
  const page = await context.newPage();
  try {
    const navigationHosts = site.name === 'Aflaam' ? aflaamHosts
      : site.name === 'MyCima' ? myCimaHosts
        : topCinemaHosts;
    await installMoviePageAdBlocking(page, navigationHosts);
    if (site.name === 'MyCima') {
      return await searchMyCima(query, page);
    }
    if (site.name === 'Aflaam') {
      return await searchAflaam(query, page, site.origin);
    }
    const landingUrl = new URL('/wp-json/', site.origin).href;
    const landing = await page.goto(landingUrl, {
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
    const readMicrodata = async url => {
      const response = await page.goto(url, {
        waitUntil: 'commit', timeout: Number(process.env.MOVIE_SOURCE_NAVIGATION_TIMEOUT_MS || 12000),
      });
      if (!response?.ok() || !topCinemaHosts.includes(new URL(page.url()).hostname)) {
        throw new Error('TopCinema movie page is unavailable or redirected.');
      }
      await page.locator('[itemscope][itemtype*="schema.org/Movie"]')
        .waitFor({ state: 'attached', timeout: 5000 })
        .catch(() => {});
      return page.evaluate(extractTopCinemaMicrodata);
    };
    return await searchTopCinema(query, requestJson, readMicrodata, actualOrigin);
  } finally {
    await page.close().catch(() => {});
  }
}
