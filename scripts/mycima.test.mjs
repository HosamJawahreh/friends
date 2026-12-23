import test from 'node:test';
import assert from 'node:assert/strict';
import { extractMyCimaCards, searchMyCima } from './mycima.mjs';
import { orderMyCimaQualities, resolveMyCimaDownloads } from './mycima-downloads.mjs';
import { sites } from './movie-source-sites.mjs';

test('MyCima is registered before TopCinema and searches with the verified keywords endpoint', async () => {
  assert.deepEqual(sites.map(site => site.name), ['MyCima', 'TopCinema']);
  let visited;
  const page = {
    goto: async url => { visited = url; return { ok: () => true }; },
    url: () => 'https://mycima.fly/filtering/?keywords=Joker',
    locator: () => ({ evaluateAll: async callback => callback([]) }),
  };
  await searchMyCima('Joker 2019', page);
  assert.equal(visited, 'https://mycima.fly/filtering/?keywords=Joker%202019');
});

test('MyCima cards filter navigation noise and reject a conflicting release year', () => {
  const result = extractMyCimaCards([
    { title: 'Joker: Folie à Deux 2024', url: 'https://mycima.fly/joker-2024/', poster: 'https://mycima.fly/poster.jpg' },
    { title: 'Joker 2019', url: 'https://mycima.fly/joker-2019/' },
    { title: 'Action Movies', url: 'https://mycima.fly/category/action/' },
  ], 'Joker 2019');
  assert.equal(result.length, 1);
  assert.equal(result[0].title, 'Joker (2019)');
});

test('MyCima quality ordering prefers 720p, otherwise keeps the highest valid resolution', () => {
  const options = [{ label: 'تحميل 480p SD' }, { label: 'تحميل مباشر 720p HD' }, { label: 'تحميل 1080p' }];
  assert.deepEqual(orderMyCimaQualities(options).map(option => option.label), [
    'تحميل مباشر 720p HD', 'تحميل 1080p', 'تحميل 480p SD',
  ]);
  assert.deepEqual(orderMyCimaQualities([options[0], options[2]]).map(option => option.label), [
    'تحميل 1080p', 'تحميل 480p SD',
  ]);
});

test('MyCima requires a browser download event and returns only the verified media host', async () => {
  const listeners = {};
  const detailPage = {
    goto: async () => ({ ok: () => true }),
    url: () => 'https://mycima.fly/movie/',
    locator: () => ({ evaluateAll: async () => [
      { label: 'تحميل مباشر 480p SD', url: 'https://mycima.fly/secure_stream/480' },
      { label: 'تحميل مباشر 720p HD', url: 'https://mycima.fly/secure_stream/720' },
    ] }),
    route: async () => {}, on() {}, close: async () => {},
  };
  const downloadPage = {
    goto: async () => {
      listeners.response({
        url: () => 'https://azrak.cddn.space/download/token?start_download=1',
        status: () => 200,
        headers: async () => ({ 'content-type': 'text/plain', 'content-length': '5' }),
      });
      listeners.response({
        url: () => 'https://azrak.cddn.space/download/token?start_download=1',
        status: () => 200,
        headers: async () => ({ 'content-type': 'video/mp4', 'content-disposition': 'attachment; filename="movie.mp4"', 'content-length': '620144320', 'accept-ranges': 'bytes' }),
      });
      throw new Error('net::ERR_ABORTED after download event');
    },
    evaluate: async () => 'Oracle Chrome User-Agent',
    waitForEvent: async () => ({
      url: () => 'https://azrak.cddn.space/download/token?start_download=1',
      suggestedFilename: () => 'movie.mp4', cancel: async () => {},
    }),
    route: async () => {}, on: (name, callback) => { listeners[name] = callback; }, close: async () => {},
  };
  const context = { newPage: async () => [detailPage, downloadPage].shift(),
    cookies: async () => [{ name: 'session', value: 'short-lived' }] };
  let nextPage = 0;
  context.newPage = async () => [detailPage, downloadPage][nextPage++];
  const variants = await resolveMyCimaDownloads(context, 'https://mycima.fly/movie/');
  assert.equal(variants.length, 1);
  assert.equal(variants[0].quality, 'تحميل مباشر 720p HD');
  assert.equal(new URL(variants[0].url).hostname, 'azrak.cddn.space');
  assert.equal(variants[0].content_length, 620144320);
  assert.equal(variants[0].user_agent, 'Oracle Chrome User-Agent');
  assert.equal(variants[0].cookie, 'session=short-lived');
});

test('MyCima rejects an unapproved media redirect and closes its page', async () => {
  const listeners = {};
  const page = {
    goto: async () => ({ ok: () => true }), url: () => 'https://mycima.fly/movie/',
    locator: () => ({ evaluateAll: async () => [{ label: '720p', url: 'https://mycima.fly/secure_stream/720' }] }),
    waitForEvent: async () => ({ url: () => 'https://evil.example/file.mp4', suggestedFilename: () => 'movie.mp4', cancel: async () => {} }),
    route: async () => {}, on: (name, callback) => { listeners[name] = callback; }, close: async () => { page.closed = true; },
  };
  assert.deepEqual(await resolveMyCimaDownloads({ newPage: async () => page }, 'https://mycima.fly/movie/'), []);
  assert.equal(page.closed, true);
});
