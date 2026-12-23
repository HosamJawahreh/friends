import test from 'node:test';
import assert from 'node:assert/strict';
import { installMoviePageAdBlocking, isMoviePageAdRequest } from './movie-source-adblock.mjs';

test('ad request filtering blocks known ad networks but preserves first-party APIs', () => {
  assert.equal(isMoviePageAdRequest('https://pagead2.googlesyndication.com/pagead/js/ads.js'), true);
  assert.equal(isMoviePageAdRequest('https://sub.doubleclick.net/ad.js'), true);
  assert.equal(isMoviePageAdRequest('https://ads.network.example/banner.js'), true);
  assert.equal(isMoviePageAdRequest('https://web6.topcinema.fan/wp-json/wp/v2/search?search=Joker'), false);
  assert.equal(isMoviePageAdRequest('not a URL'), false);
});

test('ad blocking is installed on a worker page and closes popup pages', async () => {
  let routeHandler;
  let popupHandler;
  let adAborted = false;
  let apiContinued = false;
  const page = {
    async route(pattern, handler) {
      assert.equal(pattern, '**/*');
      routeHandler = handler;
    },
    on(event, handler) {
      assert.equal(event, 'popup');
      popupHandler = handler;
    },
  };

  await installMoviePageAdBlocking(page);
  await routeHandler({
    request: () => ({ url: () => 'https://ads.doubleclick.net/ad.js' }),
    abort: async reason => { adAborted = reason === 'blockedbyclient'; },
    continue: async () => {},
  });
  await routeHandler({
    request: () => ({ url: () => 'https://web6.topcinema.fan/wp-json/wp/v2/posts/114379?_embed=1' }),
    abort: async () => {},
    continue: async () => { apiContinued = true; },
  });
  let popupClosed = false;
  popupHandler({ close: async () => { popupClosed = true; } });
  await new Promise(resolve => setImmediate(resolve));

  assert.equal(adAborted, true);
  assert.equal(apiContinued, true);
  assert.equal(popupClosed, true);
});
