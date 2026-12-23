import test from 'node:test';
import assert from 'node:assert/strict';
import { extractTopCinemaServerOptions, resolveTopCinemaDownloads } from './topcinema-downloads.mjs';

const htmlResponse = url => ({
  url: () => url,
  status: () => 200,
  ok: () => true,
  headers: async () => ({ 'content-type': 'text/html; charset=utf-8', 'content-length': '8400' }),
});

const videoResponse = url => ({
  url: () => url,
  status: () => 200,
  ok: () => true,
  headers: async () => ({
    'content-type': 'video/mp4',
    'content-length': '620144320',
    'content-disposition': 'attachment; filename="joker.mp4"',
    'accept-ranges': 'bytes',
  }),
});

function createPage({ url, links = [], isUpDown = false, videoUrl = 'https://stream.cdn-video.xyz/movie.mp4' }) {
  const listeners = new Map();
  const frame = {};

  return {
    currentUrl: url,
    closed: false,
    async route() {},
    mainFrame: () => frame,
    on(event, callback) {
      const callbacks = listeners.get(event) || [];
      callbacks.push(callback);
      listeners.set(event, callbacks);
    },
    emit(event, value) {
      for (const callback of listeners.get(event) || []) {
        callback(value);
      }
    },
    async goto(target) {
      this.currentUrl = target;
      const response = target === videoUrl ? videoResponse(target) : htmlResponse(target);
      this.emit('response', response);
      return response;
    },
    url() {
      return this.currentUrl;
    },
    async evaluate(callback) {
      return callback === undefined ? undefined : 'Friends Library test agent';
    },
    locator(selector) {
      if (selector === 'a.download[href]') {
        return { first: () => ({ waitFor: async () => {}, getAttribute: async () => '/download/' }) };
      }
      if (selector === 'input[name="method_free"]') {
        return {
          count: async () => Number(isUpDown),
          click: async () => {
            if (isUpDown) {
              this.emit('response', videoResponse(videoUrl));
            }
          },
        };
      }

      return { evaluateAll: async callback => callback(links.map(link => ({ ...link }))) };
    },
    async close() {
      this.closed = true;
    },
  };
}

function contextFor(pages) {
  const cookieCalls = [];
  return {
    cookieCalls,
    async newPage() {
      return pages.shift();
    },
    async cookies(url) {
      cookieCalls.push(url);
      return [{ name: 'media-session', value: 'host-scoped' }];
    },
  };
}

test('TopCinema extracts supported servers and orders 720p ahead of larger options', () => {
  const options = extractTopCinemaServerOptions([
    { label: 'UpDown 1080p', href: 'https://updown.cam/file/1080' },
    { label: 'UpDown 720p', href: 'https://updown.cam/file/720' },
    { label: 'BowFile 720p', href: 'https://bowfile.com/file/720' },
    { label: 'Foreign 2160p', href: 'https://evil.example/file/2160' },
  ]);

  assert.deepEqual(options.map(option => option.quality), ['720p', '720p', '1080p']);
  assert.equal(options.some(option => option.host === 'evil.example'), false);
});

test('TopCinema waits past an HTML server response and returns only the asynchronous MP4 response', async () => {
  process.env.MOVIE_SOURCE_MEDIA_RESPONSE_TIMEOUT_MS = '30';
  process.env.MOVIE_AUTHORIZED_MEDIA_HOSTS = 'cdn-video.xyz,azrak.cddn.space';
  const mediaUrl = 'https://stream.cdn-video.xyz/joker-2019.mp4?token=fresh';
  const moviePage = createPage({ url: 'https://web6.topcinema.fan/joker-2019/' });
  moviePage.locator = selector => selector === 'a.download[href]'
    ? { first: () => ({ waitFor: async () => {}, getAttribute: async () => '/download/' }) }
    : { evaluateAll: async callback => callback([
      { innerText: 'UpDown 1080p', href: 'https://updown.cam/file/1080' },
      { innerText: 'UpDown 720p', href: 'https://updown.cam/file/720' },
    ]) };
  const serverPage = createPage({ url: 'https://updown.cam/file/720', isUpDown: true, videoUrl: mediaUrl });
  const context = contextFor([moviePage, serverPage]);

  try {
    const variants = await resolveTopCinemaDownloads(context, 'https://web6.topcinema.fan/joker-2019/');

    assert.equal(variants.length, 1);
    assert.equal(variants[0].url, mediaUrl);
    assert.equal(variants[0].quality, '720p');
    assert.equal(variants[0].server, 'updown.cam');
    assert.equal(variants[0].content_type, 'video/mp4');
    assert.equal(variants[0].content_length, 620144320);
    assert.equal(variants[0].accept_ranges, 'bytes');
    assert.deepEqual(context.cookieCalls, [mediaUrl]);
    assert.equal(moviePage.closed, true);
    assert.equal(serverPage.closed, true);
  } finally {
    delete process.env.MOVIE_SOURCE_MEDIA_RESPONSE_TIMEOUT_MS;
    delete process.env.MOVIE_AUTHORIZED_MEDIA_HOSTS;
  }
});

test('TopCinema does not accept a successful HTML response as a playable download', async () => {
  process.env.MOVIE_SOURCE_MEDIA_RESPONSE_TIMEOUT_MS = '1';
  process.env.MOVIE_AUTHORIZED_MEDIA_HOSTS = 'cdn-video.xyz';
  const moviePage = createPage({ url: 'https://web6.topcinema.fan/joker-2019/' });
  moviePage.locator = selector => selector === 'a.download[href]'
    ? { first: () => ({ waitFor: async () => {}, getAttribute: async () => '/download/' }) }
    : { evaluateAll: async callback => callback([
      { innerText: 'Download 720p', href: 'https://stream.cdn-video.xyz/landing' },
    ]) };
  const serverPage = createPage({ url: 'https://stream.cdn-video.xyz/landing' });
  const context = contextFor([moviePage, serverPage]);

  try {
    await assert.rejects(
      resolveTopCinemaDownloads(context, 'https://web6.topcinema.fan/joker-2019/'),
      /none returned a validated media response/,
    );
  } finally {
    delete process.env.MOVIE_SOURCE_MEDIA_RESPONSE_TIMEOUT_MS;
    delete process.env.MOVIE_AUTHORIZED_MEDIA_HOSTS;
  }
});

test('TopCinema redirects to a foreign movie host are rejected', async () => {
  const page = createPage({ url: 'https://foreign.example/joker/' });
  page.goto = async url => {
    page.currentUrl = 'https://foreign.example/joker/';
    return htmlResponse(url);
  };

  await assert.rejects(
    resolveTopCinemaDownloads({ newPage: async () => page }, 'https://web6.topcinema.fan/joker/'),
    /movie page is unavailable/,
  );
  assert.equal(page.closed, true);
});

test('unavailable TopCinema pages are rejected', async () => {
  const page = createPage({ url: 'https://web6.topcinema.fan/joker/' });
  page.goto = async url => ({ ...htmlResponse(url), ok: () => false });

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
