import test from 'node:test';
import assert from 'node:assert/strict';
import { resolveTopCinemaDownloads } from './topcinema-downloads.mjs';

function createPage({ finalUrl, statusOk = true, downloadHref = '/download/', anchors = [] }) {
  return {
    finalUrl,
    closed: false,
    async goto() {
      return { ok: () => statusOk };
    },
    url() {
      return this.finalUrl;
    },
    locator(selector) {
      if (selector === 'a.download[href]') {
        return { first: () => ({ getAttribute: async () => downloadHref, waitFor: async () => {} }) };
      }
      return { first: () => ({ waitFor: async () => {} }), evaluateAll: async callback => callback(anchors) };
    },
    async route() {},
    on() {},
    async close() {
      this.closed = true;
    },
  };
}

test('TopCinema server pages resolve only approved direct CDN variants', async () => {
  const moviePage = createPage({ finalUrl: 'https://web6.topcinema.fan/joker/' });
  moviePage.locator = selector => selector === 'a.download[href]'
    ? { first: () => ({ getAttribute: async () => '/download/', waitFor: async () => {} }) }
    : { evaluateAll: async callback => callback([
      { innerText: '1080p FHD · 2.3 GB', href: 'https://down.vidtube.one/d/abc' },
      { innerText: 'foreign', href: 'https://evil.example/d/abc' },
    ]) };
  const serverPage = createPage({
    finalUrl: 'https://down.vidtube.one/d/abc',
    anchors: [
      { innerText: 'Direct Download Link', href: 'https://stream.cdn-video.xyz/movie.mp4?token=short' },
      { innerText: 'Unapproved', href: 'https://stream.evil.example/movie.mp4' },
    ],
  });
  serverPage.goto = async url => {
    serverPage.finalUrl = url;
    return { ok: () => true };
  };
  serverPage.locator = () => ({ evaluateAll: async callback => callback(serverPage.finalUrl.endsWith('_x')
    ? [{ innerText: 'Direct Download Link', href: 'https://stream.cdn-video.xyz/joker-1080.mp4' }]
    : [
      { innerText: 'Direct Download Link', href: 'https://stream.cdn-video.xyz/joker.mp4?token=short' },
      { innerText: '1080p FHD 2.3 GB', href: 'https://down.vidtube.one/d/abc_x' },
    ]) });
  const pages = [moviePage, serverPage];
  const context = { newPage: async () => pages.shift() };

  const results = await resolveTopCinemaDownloads(context, 'https://web6.topcinema.fan/joker/');

  assert.deepEqual(results.map(result => result.quality), ['1080p FHD · 2.3 GB', '1080p FHD 2.3 GB']);
  assert.equal(moviePage.closed, true);
  assert.equal(serverPage.closed, true);
});

test('TopCinema redirects to a foreign host are rejected', async () => {
  const page = createPage({ finalUrl: 'https://foreign.example/joker/' });
  await assert.rejects(
    resolveTopCinemaDownloads({ newPage: async () => page }, 'https://web6.topcinema.fan/joker/'),
    /movie page is unavailable/,
  );
  assert.equal(page.closed, true);
});

test('unavailable TopCinema pages are rejected', async () => {
  const page = createPage({ finalUrl: 'https://web6.topcinema.fan/joker/', statusOk: false });
  await assert.rejects(
    resolveTopCinemaDownloads({ newPage: async () => page }, 'https://web6.topcinema.fan/joker/'),
    /movie page is unavailable/,
  );
  assert.equal(page.closed, true);
});

test('foreign TopCinema URLs are rejected before browser navigation', async () => {
  let pageOpened = false;
  await assert.rejects(
    resolveTopCinemaDownloads({ newPage: async () => { pageOpened = true; } }, 'https://topcinema.fan.example/joker/'),
    /Movie page URL is invalid/,
  );
  assert.equal(pageOpened, false);
});
