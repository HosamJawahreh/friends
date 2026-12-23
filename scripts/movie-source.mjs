import { chromium } from 'playwright-core';
import { connectOverCdpWithRetry, withDefaultContext, withIsolatedContext } from './movie-source-browser-session.mjs';
import { searchProvider } from './movie-source-provider.mjs';
import { resolveTopCinemaDownloads } from './topcinema-downloads.mjs';
import { resolveMyCimaDownloads } from './mycima-downloads.mjs';
import { sites } from './movie-source-sites.mjs';

const action = process.argv[2];
const query = (process.argv[3] || '').trim();
const requested = new Set((process.argv[4] || 'MyCima,TopCinema').split(',').map(value => value.trim()));
const cdp = process.env.MOVIE_SOURCE_CDP_URL;
let browser;

async function run() {
  if (action === 'resolve') {
    const provider = process.argv[4] || 'MyCima';
    if (!sites.some(site => site.name === provider)) throw new Error('Movie provider is not configured.');
    if (!cdp) throw new Error('The Oracle Chromium CDP tunnel is required for movie downloads.');
    browser = await connectOverCdpWithRetry(
      (endpoint, options) => chromium.connectOverCDP(endpoint, options),
      cdp, Number(process.env.MOVIE_SOURCE_CDP_CONNECT_TIMEOUT_MS || 10000),
    );
    try {
      const inContext = process.env.MOVIE_SOURCE_USE_DEFAULT_CONTEXT === '0' ? withIsolatedContext : withDefaultContext;
      const downloads = await inContext(browser,
        Number(process.env.MOVIE_SOURCE_CONTEXT_TIMEOUT_MS || 10000),
        Number(process.env.MOVIE_SOURCE_RESOLVE_TIMEOUT_MS || 120000),
        context => provider === 'MyCima'
          ? resolveMyCimaDownloads(context, process.argv[3] || '')
          : resolveTopCinemaDownloads(context, process.argv[3] || ''), new Set(), `${provider} download lookup`);
      console.log(JSON.stringify({ site: provider, status: downloads.length ? 'SUCCESS' : 'NO_VALID_DOWNLOAD', variants: downloads }));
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
            const outcome = await searchProvider(context, site, query);
            const matches = Array.isArray(outcome) ? outcome : outcome.results;
            return {
              results: matches,
              provider: {
                name: site.name,
                status: Array.isArray(outcome) ? (matches.length ? 'SUCCESS' : 'NO_RESULTS') : outcome.status,
                count: matches.length,
                ...(Array.isArray(outcome) ? {} : { raw_count: outcome.raw_count }),
              },
            };
          } catch (error) {
            return {
              results: [],
              provider: { name: site.name, status: site.name === 'MyCima' ? 'SEARCH_FAILED' : 'PROVIDER_ERROR', message: error.message },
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
