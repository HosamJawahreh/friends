import { chromium } from 'playwright-core';
import { readFile } from 'node:fs/promises';
import { connectOverCdpWithRetry, disconnectFromCdp, withDefaultContext, withIsolatedContext } from './movie-source-browser-session.mjs';
import { searchProvider } from './movie-source-provider.mjs';
import { resolveTopCinemaDownloads } from './topcinema-downloads.mjs';
import { resolveMyCimaDownloads } from './mycima-downloads.mjs';
import { resolveAflaamDownloads } from './aflaam-downloads.mjs';
import { resolveAndSubmitOracleMovieImport } from './oracle-movie-handoff.mjs';
import { sites } from './movie-source-sites.mjs';

const action = process.argv[2];
const query = (process.argv[3] || '').trim();
const requested = new Set((process.argv[4] || 'Aflaam,MyCima,TopCinema').split(',').map(value => value.trim()));
const cdp = process.env.MOVIE_SOURCE_CDP_URL;
let browser;

async function run() {
  if (action === 'handoff') {
    const request = JSON.parse(await readFile(0, 'utf8'));
    if (!request || typeof request !== 'object' || !request.title || !request.sources
      || typeof request.sources !== 'object' || Array.isArray(request.sources)) {
      throw new Error('Oracle import request is invalid.');
    }
    if (!cdp) throw new Error('The Oracle Chromium CDP endpoint is not configured.');
    browser = await connectOverCdpWithRetry(
      (endpoint, options) => chromium.connectOverCDP(endpoint, options),
      cdp, Number(process.env.MOVIE_SOURCE_CDP_CONNECT_TIMEOUT_MS || 10000),
    );
    const inContext = process.env.MOVIE_SOURCE_USE_DEFAULT_CONTEXT === '1' ? withDefaultContext : withIsolatedContext;
    const acknowledgement = await inContext(
      browser,
      Number(process.env.MOVIE_SOURCE_CONTEXT_TIMEOUT_MS || 10000),
      (Number(process.env.MOVIE_SOURCE_RESOLVE_TIMEOUT_MS || 120000) * 3) + 20000,
      context => resolveAndSubmitOracleMovieImport({
        movie: request,
        resolveProvider: async (provider, movieUrl) => provider === 'Aflaam'
          ? resolveAflaamDownloads(context, movieUrl)
          : provider === 'MyCima'
            ? resolveMyCimaDownloads(context, movieUrl)
            : resolveTopCinemaDownloads(context, movieUrl),
      }),
      new Set(),
      'Oracle movie import handoff',
    );
    console.log(JSON.stringify(acknowledgement));
    return;
  }

  if (action === 'resolve') {
    const provider = process.argv[4] || 'Aflaam';
    if (!sites.some(site => site.name === provider)) throw new Error('Movie provider is not configured.');
    if (!cdp) throw new Error('The Oracle Chromium CDP tunnel is required for movie downloads.');
    browser = await connectOverCdpWithRetry(
      (endpoint, options) => chromium.connectOverCDP(endpoint, options),
      cdp, Number(process.env.MOVIE_SOURCE_CDP_CONNECT_TIMEOUT_MS || 10000),
    );
    const inContext = process.env.MOVIE_SOURCE_USE_DEFAULT_CONTEXT === '1' ? withDefaultContext : withIsolatedContext;
    const downloads = await inContext(browser,
      Number(process.env.MOVIE_SOURCE_CONTEXT_TIMEOUT_MS || 10000),
      Number(process.env.MOVIE_SOURCE_RESOLVE_TIMEOUT_MS || 120000),
      context => provider === 'Aflaam'
        ? resolveAflaamDownloads(context, process.argv[3] || '')
        : provider === 'MyCima'
          ? resolveMyCimaDownloads(context, process.argv[3] || '')
          : resolveTopCinemaDownloads(context, process.argv[3] || ''), new Set(), `${provider} download lookup`);
    console.log(JSON.stringify({ site: provider, status: downloads.length ? 'VALID_DOWNLOAD_FOUND' : 'NO_VALID_DOWNLOAD', variants: downloads }));
    return;
  }
  if (action !== 'search' || !query || [...requested].some(name => !sites.some(site => site.name === name))) {
    throw new Error('Only configured movie metadata providers can be searched or handed off.');
  }
  if (!cdp) throw new Error('The Oracle Chromium CDP tunnel is required for movie search.');
  const selected = sites.filter(site => requested.has(site.name));
  browser = await connectOverCdpWithRetry(
    (endpoint, options) => chromium.connectOverCDP(endpoint, options),
    cdp, Number(process.env.MOVIE_SOURCE_CDP_CONNECT_TIMEOUT_MS || 10000),
  );
  const inContext = process.env.MOVIE_SOURCE_USE_DEFAULT_CONTEXT === '1' ? withDefaultContext : withIsolatedContext;
  const report = await inContext(browser,
    Number(process.env.MOVIE_SOURCE_CONTEXT_TIMEOUT_MS || 10000),
    Number(process.env.MOVIE_SOURCE_OVERALL_SEARCH_TIMEOUT_MS || 150000),
    async context => {
      const outcomes = [];
      for (const site of selected) {
        try {
          const outcome = await searchProvider(context, site, query);
          const matches = Array.isArray(outcome) ? outcome : outcome.results;
          outcomes.push({
            results: matches,
            provider: {
              name: site.name,
              status: Array.isArray(outcome) ? (matches.length ? 'SUCCESS' : 'NO_RESULTS') : outcome.status,
              count: matches.length,
              ...(Array.isArray(outcome) ? {} : { raw_count: outcome.raw_count }),
            },
          });
        } catch (error) {
          outcomes.push({
            results: [],
            provider: { name: site.name, status: 'PROVIDER_ERROR', message: error.message },
            error: `${site.name}: ${error.message}`,
          });
        }
      }

      return {
        results: outcomes.flatMap(outcome => outcome.results),
        providers: outcomes.map(outcome => outcome.provider),
        errors: outcomes.flatMap(outcome => outcome.error ? [outcome.error] : []),
      };
    }, new Set());
  console.log(JSON.stringify(report));
}

run().catch(error => {
  const safeMessage = String(error?.message || 'Movie source worker failed.')
    .replace(/https?:\/\/[^\s"']+/giu, '[redacted URL]')
    .replace(/(cookie|authorization)\s*:\s*[^\r\n]+/giu, (_match, header) => `${header}: [redacted]`);
  const providerErrors = Array.isArray(error?.providerErrors)
    ? ` ${JSON.stringify(error.providerErrors.map(({ provider, reason }) => ({ provider, reason: String(reason || '').slice(0, 300) })))}`
    : '';
  process.stderr.write(`${safeMessage}${providerErrors}\n`);
  process.exitCode = 1;
}).finally(async () => {
  if (browser) {
    disconnectFromCdp(browser);
  }
  await new Promise(resolve => process.stdout.write('', resolve));
  await new Promise(resolve => process.stderr.write('', resolve));
  process.exit(process.exitCode || 0);
});
