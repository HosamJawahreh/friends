import { chromium } from 'playwright-core';
import { spawn } from 'node:child_process';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { enrichMovieResult, isMatchingMovieTitle, movieListingQuery } from './movie-source-metadata.mjs';

const sites = [
  { name: 'FaselHD', origin: 'https://web122112x.faselhdx.life', path: '/movies/' },
  { name: 'EgyDead', origin: 'https://tv10.egydead.live', path: '/' },
];

const normalize = value => value.toLowerCase().replace(/[^\p{L}\p{N}]+/gu, ' ').trim();
const rawWanted = (process.argv[3] || '').trim();
const listingQuery = movieListingQuery(rawWanted);
const listingWanted = normalize(listingQuery);
const requestedSites = new Set((process.argv[4] || '').split(',').map(name => name.trim()).filter(Boolean));
const verificationTitles = (() => {
  const argument = process.argv[5] || '';
  try {
    const titles = JSON.parse(argument);
    if (Array.isArray(titles)) {
      const validTitles = titles.filter(title => typeof title === 'string' && title.trim() !== '');
      if (validTitles.length > 0) {
        return validTitles;
      }
    }
  } catch {
    if (argument.trim() !== '') {
      return [argument.trim()];
    }
  }

  return [rawWanted];
})();
const hasRequestedMovieTitle = title => verificationTitles.some(requestedTitle => isMatchingMovieTitle(title, requestedTitle));
const action = process.argv[2];
let browser;
let chrome;
let profile;

async function openBrowser() {
  if (process.env.MOVIE_SOURCE_CDP_URL) {
    browser = await chromium.connectOverCDP(process.env.MOVIE_SOURCE_CDP_URL);
    return;
  }
  profile = await mkdtemp(join(tmpdir(), 'friends-movie-chrome-'));
  const port = 40000 + Math.floor(Math.random() * 20000);
  const binary = process.env.MOVIE_SOURCE_CHROME || '/usr/bin/google-chrome';
  const flags = [`--remote-debugging-port=${port}`, `--user-data-dir=${profile}`, '--no-first-run', '--no-default-browser-check', '--disable-dev-shm-usage', '--no-sandbox', '--disable-gpu'];
  if (!process.env.DISPLAY) flags.push('--headless=new');
  chrome = spawn(binary, flags, { stdio: ['ignore', 'ignore', 'pipe'] });
  let chromeError = '';
  chrome.stderr.on('data', chunk => { chromeError = (chromeError + chunk.toString()).slice(-1200); });
  chrome.on('error', error => { chromeError = error.message; });
  for (let attempt = 0; attempt < 40; attempt++) {
    try {
      browser = await chromium.connectOverCDP(`http://127.0.0.1:${port}`, { timeout: 1500 });
      return;
    } catch {
      if (chrome.exitCode !== null) break;
      await new Promise(resolve => setTimeout(resolve, 500));
    }
  }
  throw new Error(`Chrome could not start: ${chromeError.trim() || 'No diagnostic output. Check display and process restrictions.'}`);
}

async function pageFor(url, timeout = 30000) {
  const page = await browser.contexts()[0].newPage();
  try {
    const response = await page.goto(url, { waitUntil: 'domcontentloaded', timeout });
    if ([401, 403, 429, 503].includes(response?.status())) throw new Error('ACCESS_BLOCKED: source denied the browser');

    return page;
  } catch (error) {
    if (/timeout|timed out/i.test(error.message)) {
      const title = await page.title().catch(() => '');
      if (/just a moment|attention required|cloudflare|verify you are human/i.test(title)) {
        await page.close().catch(() => {});
        throw new Error('ACCESS_BLOCKED: source challenge');
      }
    }
    await page.close().catch(() => {});
    throw error;
  }
}

function allowed(url, site) {
  try {
    const parsed = new URL(url);
    const hostAllowed = site.name === 'FaselHD' ? /^web\d+x\.faselhdx\.life$/.test(parsed.hostname) : parsed.hostname === 'tv10.egydead.live';
    const isMovie = site.name === 'FaselHD'
      ? parsed.pathname.startsWith('/movies/')
      : /^\/(?:مشاهدة-)?فيلم[-/]/u.test(decodeURIComponent(parsed.pathname));
    return hostAllowed && isMovie && parsed.protocol === 'https:';
  } catch { return false; }
}

async function searchSite(site) {
  const page = await pageFor(`${site.origin}/?s=${encodeURIComponent(rawWanted)}`, 12000);
  try {
    const title = await page.title();
    if (/just a moment|attention required|cloudflare/i.test(title)) throw new Error('ACCESS_BLOCKED: source challenge');
    if (site.name === 'FaselHD' && await page.locator('#postList').count() === 0) throw new Error('The site did not return a movie search page.');
    const entries = await page.locator('a[href]').evaluateAll(links => links.map(link => ({
      url: link.href,
      title: link.querySelector('img')?.alt || link.getAttribute('title') || link.innerText || '',
      poster: link.querySelector('img')?.getAttribute('data-src') || link.querySelector('img')?.src || '',
      description: (link.closest('article, li, .post, .item') || link.parentElement?.parentElement)
        ?.querySelector('.description, .excerpt, .summary, .synopsis, p')?.textContent?.trim() || '',
    })));
    const matches = entries
      .filter(item => allowed(item.url, site))
      .map(item => {
        const title = normalize(item.title);
        const score = isMatchingMovieTitle(item.title, listingQuery)
          ? (title === listingWanted ? 100 : 90)
          : 0;
        return { ...item, score };
      })
      .filter(item => item.score >= 65)
      .sort((left, right) => right.score - left.score)
      .slice(0, 50)
      .map(({ score, ...item }) => ({ ...item, site: site.name }));

    return enrichMatches(matches);
  } finally { await page.close(); }
}

async function enrichMatches(matches) {
  const metadataLimit = 12;
  const concurrency = 4;
  const results = [...matches];
  let nextIndex = 0;

  await Promise.all(Array.from({ length: Math.min(concurrency, metadataLimit, matches.length) }, async () => {
    while (nextIndex < Math.min(metadataLimit, matches.length)) {
      const index = nextIndex++;
      let detailPage;
      try {
        detailPage = await pageFor(matches[index].url, 6000);
        const pageMetadata = await detailPage.evaluate(() => {
          const meta = selector => document.querySelector(selector)?.getAttribute('content')?.trim() || '';
          const absoluteUrl = value => {
            if (typeof value !== 'string' || value.trim() === '') {
              return '';
            }
            try {
              return new URL(value, location.href).href;
            } catch {
              return '';
            }
          };
          const visibleText = selector => [...document.querySelectorAll(selector)]
            .map(element => element.textContent?.replace(/\s+/g, ' ').trim() || '')
            .filter(Boolean);
          const schemaNodes = [];
          const visit = value => {
            if (Array.isArray(value)) {
              value.forEach(visit);
            } else if (value && typeof value === 'object') {
              schemaNodes.push(value);
              if (value['@graph']) visit(value['@graph']);
            }
          };
          for (const script of document.querySelectorAll('script[type="application/ld+json"]')) {
            try {
              visit(JSON.parse(script.textContent || ''));
            } catch {
              continue;
            }
          }
          const movieSchema = schemaNodes.find(item => {
            const types = Array.isArray(item['@type']) ? item['@type'] : [item['@type']];
            return types.some(type => /^(movie|film|videoobject)$/i.test(String(type)));
          }) || {};
          const schemaImages = Array.isArray(movieSchema.image) ? movieSchema.image : [movieSchema.image];
          const images = schemaImages.map(image => ({
            url: absoluteUrl(typeof image === 'string' ? image : image?.url || image?.contentUrl || ''),
            source: 'json-ld',
            className: 'poster',
          }));
          images.push(
            { url: absoluteUrl(meta('meta[property="og:image"]')), source: 'og:image', className: 'poster' },
            { url: absoluteUrl(meta('meta[name="twitter:image"]')), source: 'twitter:image', className: 'poster' },
          );
          const heading = document.querySelector('h1, [itemprop="name"], .movie-title, .entry-title');
          const contentRoot = heading?.closest('article, .single-movie, .movie-details, .post, main')
            || heading?.parentElement?.parentElement;
          const contentImages = contentRoot
            ? [...contentRoot.querySelectorAll('img')].filter(image => {
              const relatedCard = image.closest('.related, .recommendations, .recommended, .movie-card, .movie-item, .related-posts');

              return !relatedCard || relatedCard.contains(heading);
            })
            : [];
          for (const image of contentImages.slice(0, 20)) {
            images.push({
              url: image.currentSrc || image.src,
              alt: image.alt || '',
              className: typeof image.className === 'string' ? image.className : '',
              width: image.naturalWidth || image.width,
              height: image.naturalHeight || image.height,
              source: 'img',
            });
          }

          const headings = [...document.querySelectorAll('h1, [itemprop="name"], .movie-title, .entry-title')]
            .map(element => element.textContent?.replace(/\s+/g, ' ').trim() || '')
            .filter(Boolean)
            .map(value => ({ value, source: 'heading' }));
          const titles = [
            { value: movieSchema.name || '', source: 'json-ld' },
            ...headings,
            { value: meta('meta[property="og:title"]'), source: 'og:title' },
            { value: meta('meta[name="twitter:title"]'), source: 'twitter:title' },
            { value: document.title || '', source: 'title' },
          ].filter(candidate => candidate.value);
          const descriptions = [
            movieSchema.description,
            ...visibleText('[itemprop="description"], .synopsis, .storyline, .plot, .movie-description'),
            meta('meta[property="og:description"]'),
            meta('meta[name="description"]'),
          ].filter(value => typeof value === 'string' && value.trim());

          return {
            titles,
            descriptions,
            images,
            year: movieSchema.datePublished || movieSchema.dateCreated || '',
          };
        });
        const enriched = enrichMovieResult(matches[index], pageMetadata, verificationTitles);
        const { source_title_verified: titleVerified, ...result } = enriched;
        results[index] = titleVerified ? result : null;
      } catch {
        results[index] = hasRequestedMovieTitle(matches[index].title)
          ? {
            ...matches[index],
            metadata_warning: 'Source details could not be checked; the displayed information comes from the search listing.',
          }
          : null;
      } finally {
        await detailPage?.close().catch(() => {});
      }
    }
  }));

  for (let index = metadataLimit; index < matches.length; index++) {
    results[index] = hasRequestedMovieTitle(matches[index].title)
      ? {
        ...matches[index],
        metadata_warning: 'Source details were not checked for this lower-ranked match.',
      }
      : null;
  }

  return results.filter(Boolean);
}

async function resolveFasel(page) {
  const frameUrl = await page.locator('iframe[data-src*="video_player"]').first().getAttribute('data-src');
  if (!frameUrl) throw new Error('FaselHD player is unavailable.');
  const framePage = await pageFor(frameUrl);
  try {
    await framePage.waitForFunction(() => window.hlsPlaylist?.sources?.[0]?.file, null, { timeout: 15000 });
    const master = await framePage.evaluate(() => window.hlsPlaylist.sources[0].file);
    const response = await framePage.request.get(master, { headers: { Referer: page.url() }, timeout: 30000 });
    if (!response.ok()) throw new Error('FaselHD playlist is unavailable.');
    const body = await response.text();
    const lines = body.split(/\r?\n/);
    const variants = [];
    for (let i = 0; i < lines.length; i++) {
      if (!lines[i].startsWith('#EXT-X-STREAM-INF:')) continue;
      const height = Number(lines[i].match(/RESOLUTION=\d+x(\d+)/)?.[1] || 0);
      const next = lines.slice(i + 1).find(line => line.trim() && !line.startsWith('#'));
      if (next) variants.push({ quality: height, url: new URL(next, master).href });
    }
    if (!variants.length) variants.push({ quality: 0, url: master });
    variants.sort((a, b) => (a.quality > 720) - (b.quality > 720) || (a.quality > 720 ? a.quality - b.quality : b.quality - a.quality));
    for (const variant of variants) {
      try {
        const playlist = await framePage.request.get(variant.url, { headers: { Referer: page.url() }, timeout: 15000 });
        if (playlist.ok()) {
          const contents = await playlist.text();
          variant.duration = [...contents.matchAll(/#EXTINF:([\d.]+)/g)].reduce((sum, match) => sum + Number(match[1]), 0);
        }
      } catch { /* FFmpeg will report an unavailable variant. */ }
    }
    return variants;
  } finally { await framePage.close(); }
}

async function resolveStreamHg(url) {
  const host = await pageFor(url);
  try {
    host.on('popup', popup => popup.close().catch(() => {}));
    let masterResponse;
    host.on('response', response => {
      if (response.url().startsWith('https://vsembed.com/e/') && response.url().endsWith('/master.txt')) masterResponse = response;
    });
    for (let click = 0; click < 4 && !masterResponse; click++) {
      await host.locator('#player-button-container').click({ force: true, timeout: 5000 }).catch(() => {});
      await host.waitForTimeout(2500);
    }
    if (!masterResponse) throw new Error('StreamHG player did not expose a playlist.');
    const master = masterResponse.url();
    const lines = (await masterResponse.text()).split(/\r?\n/);
    const variants = [];
    for (let i = 0; i < lines.length; i++) {
      if (!lines[i].startsWith('#EXT-X-STREAM-INF:')) continue;
      const quality = Number(lines[i].match(/RESOLUTION=\d+x(\d+)/)?.[1] || 0);
      const next = lines.slice(i + 1).find(line => line.trim() && !line.startsWith('#'));
      if (!next) continue;
      const variantUrl = new URL(next, master).href;
      const response = await host.request.get(variantUrl, { headers: { Referer: host.url() }, timeout: 15000 });
      if (!response.ok()) continue;
      const contents = await response.text();
      const duration = [...contents.matchAll(/#EXTINF:([\d.]+)/g)].reduce((sum, match) => sum + Number(match[1]), 0);
      const firstSegment = contents.split(/\r?\n/).find(line => line.startsWith('https://'));
      if (duration > 1200 && firstSegment) {
        try {
          const segment = await host.request.get(firstSegment, { timeout: 8000 });
          if (segment.ok() && (await segment.body()).length > 1000) variants.push({ quality, url: variantUrl, duration, format: 'hls', referer: host.url() });
        } catch { /* Ignore streams whose media segments cannot be reached. */ }
      }
    }
    variants.sort((a, b) => (a.quality > 720) - (b.quality > 720) || (a.quality > 720 ? a.quality - b.quality : b.quality - a.quality));
    return variants;
  } finally { await host.close(); }
}

async function resolve(url) {
  const site = sites.find(item => allowed(url, item));
  if (!site) throw new Error('Unsupported movie URL.');
  const page = await pageFor(url);
  try {
    if (site.name === 'FaselHD') return { site: site.name, variants: await resolveFasel(page) };
    const form = page.locator('form:has(input[name="View"])').first();
    if (await form.count()) {
      await Promise.allSettled([page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 20000 }), form.evaluate(element => element.submit())]);
    }
    const links = await page.locator('.serversList [data-link], .serversList a[href], a.ser-link[href]').evaluateAll(elements => elements.map(element => element.dataset.link || element.href).filter(Boolean));
    for (const link of links) {
      let parsed;
      try { parsed = new URL(link); } catch { continue; }
      if (parsed.protocol !== 'https:') continue;
      if (['hgcloud.to', 'streamhg.com'].includes(parsed.hostname)) {
        try {
          const variants = await resolveStreamHg(link);
          if (variants.length) return { site: site.name, variants };
        } catch { /* Try the next host. */ }
      }
      if (/\.(m3u8|mp4)(\?|$)/i.test(link)) return { site: site.name, variants: [{ quality: 0, url: link }] };
    }
    throw new Error('EgyDead has no verified playable stream at present.');
  } finally { await page.close(); }
}

try {
  await openBrowser();
  if (action === 'search') {
    if (!rawWanted) throw new Error('Movie title is required.');
    const results = [];
    const errors = [];
    const providers = [];
    const seen = new Set();
    for (const site of sites.filter(item => requestedSites.size === 0 || requestedSites.has(item.name))) {
      try {
        const matches = await searchSite(site);
        providers.push({ name: site.name, status: matches.length ? 'SUCCESS' : 'NO_RESULTS', count: matches.length });
        for (const match of matches) {
          const key = `${site.name}:${match.title.toLowerCase().replace(/[^\p{Script=Latin}\p{N}]+/gu, ' ').trim() || normalize(match.title)}`;
          if (!seen.has(key)) { results.push(match); seen.add(key); }
        }
      } catch (error) {
        const status = error.message.startsWith('ACCESS_BLOCKED:') ? 'ACCESS_BLOCKED' : /timeout|timed out/i.test(error.message) ? 'TIMEOUT' : 'PROVIDER_ERROR';
        providers.push({ name: site.name, status, message: error.message });
        errors.push(`${site.name}: ${error.message}`);
      }
    }
    console.log(JSON.stringify({ results, errors, providers }));
  } else if (action === 'resolve') {
    console.log(JSON.stringify(await resolve(process.argv[3] || '')));
  } else throw new Error('Unknown action.');
} catch (error) {
  console.error(error.message);
  process.exitCode = 1;
} finally {
  await browser?.close().catch(() => {});
  chrome?.kill();
  if (profile) await rm(profile, { recursive: true, force: true }).catch(() => {});
}
