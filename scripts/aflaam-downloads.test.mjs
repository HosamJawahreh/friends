import test from 'node:test';
import assert from 'node:assert/strict';
import { extractAflaamDownloadOptions, orderAflaamQualities, resolveAflaamDownloads } from './aflaam-downloads.mjs';

function rangeResponse(url, {
  status = 206,
  contentType = 'application/octet-stream',
  total = 822203346,
  contentDisposition = 'attachment; filename="Joker.2019.720p.BluRay.aflaam.com.mp4"',
} = {}) {
  return {
    url: () => url,
    status: () => status,
    headers: () => ({
      'content-type': contentType,
      'content-disposition': contentDisposition,
      'content-length': status === 206 ? '1' : String(total),
      'content-range': status === 206 ? `bytes 0-0/${total}` : '',
      'accept-ranges': 'bytes',
    }),
  };
}

function createContext({ mediaByDownload, rangeResponses }) {
  const pages = [];
  const cookieHosts = [];
  const detailPage = {
    currentUrl: 'https://aflaam.com/movie/920/joker',
    closed: false,
    async route() {},
    mainFrame() { return this; },
    on() {},
    async goto(url) {
      this.currentUrl = url;
      return { ok: () => true };
    },
    url() { return this.currentUrl; },
    locator(selector) {
      if (selector === 'a.link-download[href]') {
        return { evaluateAll: callback => callback([
          ...mediaByDownload.entries(),
        ].map(([downloadUrl, media]) => {
          const quality = downloadUrl.includes('/6119/') ? '1080p مشاهدة تحميل 1.4 GB'
            : downloadUrl.includes('/6120/') ? '720p مشاهدة تحميل 784.1 MB'
              : '480p مشاهدة تحميل 566.6 MB';
          return {
            href: downloadUrl,
            innerText: 'تحميل',
            closest: () => ({ innerText: quality }),
            media,
          };
        })) };
      }
      if (selector === 'a.link.download[href]') {
        const media = mediaByDownload.get(this.currentUrl);
        return { evaluateAll: callback => callback(media ? [{ href: media, innerText: '', getAttribute: () => '' }] : []) };
      }
      return { waitFor: async () => {} };
    },
    async close() { this.closed = true; },
  };

  return {
    pages,
    cookieHosts,
    async newPage() {
      if (pages.length === 0) {
        pages.push(detailPage);
        return detailPage;
      }
      const listeners = new Map();
      let currentUrl = '';
      let requestHeaders = {};
      const page = {
        closed: false,
        async route() {},
        mainFrame() { return this; },
        on(event, callback) {
          const handlers = listeners.get(event) || [];
          handlers.push(callback);
          listeners.set(event, handlers);
        },
        async setExtraHTTPHeaders(headers) { requestHeaders = headers; },
        async evaluate() { return 'Aflaam regression test agent'; },
        async goto(url) {
          currentUrl = url;
          const response = rangeResponses.get(url) || rangeResponse(url, { status: 200 });
          for (const callback of listeners.get('response') || []) {
            callback(response);
          }
          return response;
        },
        url() { return currentUrl; },
        async close() { this.closed = true; },
        get requestHeaders() { return requestHeaders; },
      };
      pages.push(page);
      return page;
    },
    async cookies(url) {
      cookieHosts.push(new URL(url).hostname);
      return [{ name: 'aflaam-session', value: 'scoped' }];
    },
  };
}

test('Aflaam quality comes from the parent qualities group and 720p is preferred', () => {
  const options = extractAflaamDownloadOptions([
    { url: 'https://aflaam.com/download/6119/920/joker', quality: '1080p مشاهدة تحميل 1.4 GB' },
    { url: 'https://aflaam.com/download/6120/920/joker', quality: '720p مشاهدة تحميل 784.1 MB' },
    { url: 'https://aflaam.com/download/6118/920/joker', quality: '480p مشاهدة تحميل 566.6 MB' },
    { url: 'http://aflaam.com/download/999/920/joker', quality: '2160p' },
    { url: 'https://evil.example/download/1/920/joker', quality: '2160p' },
  ]);

  assert.deepEqual(options.map(option => option.quality), ['720p', '1080p', '480p']);
  assert.deepEqual(orderAflaamQualities([{ quality: '480p' }, { quality: '1080p' }]).map(option => option.quality), ['1080p', '480p']);
});

test('Aflaam accepts application/octet-stream after a valid one-byte Range 206 without requiring Content-Disposition', async () => {
  const download720 = 'https://aflaam.com/download/6120/920/joker';
  const mediaUrl = 'https://af2.dl365s.com/dl/joker-720.mp4';
  const context = createContext({
    mediaByDownload: new Map([[download720, mediaUrl]]),
    rangeResponses: new Map([[mediaUrl, rangeResponse(mediaUrl, { contentDisposition: '' })]]),
  });

  const variants = await resolveAflaamDownloads(context, 'https://aflaam.com/movie/920/joker');

  assert.equal(variants[0].quality, '720p');
  assert.equal(variants[0].server, 'af2.dl365s.com');
  assert.equal(variants[0].content_type, 'application/octet-stream');
  assert.equal(variants[0].content_length, 822203346);
  assert.equal(variants[0].supports_range, true);
  assert.equal(variants[0].filename, 'joker-720.mp4');
  assert.deepEqual(context.cookieHosts, ['af2.dl365s.com']);
  assert.equal(context.pages[1].requestHeaders.Range, 'bytes=0-0');
  assert.equal(context.pages.every(page => page.closed), true);
});

test('Aflaam failure diagnostics retain the authorized host, HTTP status and response classification without the signed URL', async () => {
  const download720 = 'https://aflaam.com/download/6120/920/joker';
  const mediaUrl = 'https://af2.dl365s.com/dl/private-signed-token.mp4?token=do-not-log';
  const context = createContext({
    mediaByDownload: new Map([[download720, mediaUrl]]),
    rangeResponses: new Map([[mediaUrl, rangeResponse(mediaUrl, { status: 200 })]]),
  });

  await assert.rejects(
    resolveAflaamDownloads(context, 'https://aflaam.com/movie/920/joker'),
    error => {
      assert.match(error.message, /720p:af2\.dl365s\.com:HTTP_200:unknown:range_status_not_206/u);
      assert.doesNotMatch(error.message, /private-signed-token|do-not-log/u);
      return true;
    },
  );
});

test('Aflaam chooses the highest alternative when 720p does not return a valid Range response', async () => {
  const download1080 = 'https://aflaam.com/download/6119/920/joker';
  const download720 = 'https://aflaam.com/download/6120/920/joker';
  const media1080 = 'https://af2.dl365s.com/dl/joker-1080.mp4';
  const media720 = 'https://af2.dl365s.com/dl/joker-720.mp4';
  const context = createContext({
    mediaByDownload: new Map([[download1080, media1080], [download720, media720]]),
    rangeResponses: new Map([
      [media720, rangeResponse(media720, { status: 200 })],
      [media1080, rangeResponse(media1080)],
    ]),
  });

  const variants = await resolveAflaamDownloads(context, 'https://aflaam.com/movie/920/joker');

  assert.equal(variants[0].quality, '1080p');
  assert.equal(variants[0].url, media1080);
  assert.equal(context.pages.every(page => page.closed), true);
});

test('Aflaam resolves the requested quality first when the user selects another available quality', async () => {
  const download1080 = 'https://aflaam.com/download/6119/920/joker';
  const download720 = 'https://aflaam.com/download/6120/920/joker';
  const media1080 = 'https://af2.dl365s.com/dl/joker-1080.mp4';
  const media720 = 'https://af2.dl365s.com/dl/joker-720.mp4';
  const context = createContext({
    mediaByDownload: new Map([[download1080, media1080], [download720, media720]]),
    rangeResponses: new Map([[media1080, rangeResponse(media1080)], [media720, rangeResponse(media720)]]),
  });

  const variants = await resolveAflaamDownloads(context, 'https://aflaam.com/movie/920/joker', '1080p');

  assert.equal(variants[0].quality, '1080p');
  assert.equal(variants[0].url, media1080);
  assert.equal(context.pages.every(page => page.closed), true);
});

test('Aflaam rejects unapproved media hosts and closes pages after resolver failure', async () => {
  const download720 = 'https://aflaam.com/download/6120/920/joker';
  const foreignMedia = 'https://private.example/movie.mp4';
  const context = createContext({
    mediaByDownload: new Map([[download720, foreignMedia]]),
    rangeResponses: new Map(),
  });

  await assert.rejects(
    resolveAflaamDownloads(context, 'https://aflaam.com/movie/920/joker'),
    /no authorized media host returned a valid Range response/,
  );
  assert.equal(context.pages.every(page => page.closed), true);
});
