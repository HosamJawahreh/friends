import { chromium } from 'playwright-core';
import { connectOverCdpWithRetry, withDefaultContext, withIsolatedContext } from './movie-source-browser-session.mjs';
import { searchTopCinema } from './topcinema.mjs';
import { searchShoofAflam } from './shoofaflam.mjs';
import { resolveTopCinemaDownloads } from './topcinema-downloads.mjs';
import { sites, topCinemaHosts } from './movie-source-sites.mjs';

const action = process.argv[2];
const query = (process.argv[3] || '').trim();
const requested = new Set((process.argv[4] || 'TopCinema,Shoof Aflam').split(',').map(value => value.trim()));
const cdp = process.env.MOVIE_SOURCE_CDP_URL;
let browser;

async function searchProvider(context, site) {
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
    if (site.name === 'Shoof Aflam') return searchShoofAflam(query, requestJson);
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
    return searchTopCinema(query, requestJson, readMicrodata, actualOrigin);
  } finally {
    await page.close().catch(() => {});
  }
}

async function run() {
  if (action === 'resolve') {
    if (!cdp) throw new Error('The Oracle Chromium CDP tunnel is required for TopCinema downloads.');
    browser = await connectOverCdpWithRetry(
      (endpoint, options) => chromium.connectOverCDP(endpoint, options),
      cdp, Number(process.env.MOVIE_SOURCE_CDP_CONNECT_TIMEOUT_MS || 10000),
    );
    try {
      const inContext = process.env.MOVIE_SOURCE_USE_DEFAULT_CONTEXT === '0' ? withIsolatedContext : withDefaultContext;
      const downloads = await inContext(browser,
        Number(process.env.MOVIE_SOURCE_CONTEXT_TIMEOUT_MS || 10000),
        Number(process.env.MOVIE_SOURCE_RESOLVE_TIMEOUT_MS || 120000),
        context => resolveTopCinemaDownloads(context, process.argv[3] || ''), new Set(), 'TopCinema download lookup');
      console.log(JSON.stringify({ site: 'TopCinema', variants: downloads }));
    } finally {
      await browser?.close().catch(() => {});
    }
    return;
  }
  if (action !== 'search' || !query || [...requested].some(name => !sites.some(site => site.name === name))) {
    throw new Error('Only configured movie metadata providers can be searched.');
  }
  if (!cdp) throw new Error('The Oracle Chromium CDP tunnel is required for movie search.');
  const selected = sites.filter(site => requested.has(site.name));
  try {
    browser = await connectOverCdpWithRetry(
      (endpoint, options) => chromium.connectOverCDP(endpoint, options),
      cdp, Number(process.env.MOVIE_SOURCE_CDP_CONNECT_TIMEOUT_MS || 10000),
    );
    const inContext = process.env.MOVIE_SOURCE_USE_DEFAULT_CONTEXT === '0' ? withIsolatedContext : withDefaultContext;
    const report = await inContext(browser,
      Number(process.env.MOVIE_SOURCE_CONTEXT_TIMEOUT_MS || 10000),
      Number(process.env.MOVIE_SOURCE_OVERALL_SEARCH_TIMEOUT_MS || 150000),
      async context => {
        const outcomes = await Promise.all(selected.map(async site => {
          try {
            const matches = await searchProvider(context, site);
            return {
              results: matches,
              provider: { name: site.name, status: matches.length ? 'SUCCESS' : 'NO_RESULTS', count: matches.length },
            };
          } catch (error) {
            return {
              results: [],
              provider: { name: site.name, status: 'PROVIDER_ERROR', message: error.message },
              error: `${site.name}: ${error.message}`,
            };
          }
        }));

        return {
          results: outcomes.flatMap(outcome => outcome.results),
          providers: outcomes.map(outcome => outcome.provider),
          errors: outcomes.flatMap(outcome => outcome.error ? [outcome.error] : []),
        };
      }, new Set());
    console.log(JSON.stringify(report));
  } finally {
    await browser?.close().catch(() => {});
  }
}

run().catch(error => {
  console.error(error.message);
  process.exitCode = 1;
});
