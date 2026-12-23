import test from 'node:test';
import assert from 'node:assert/strict';
import { searchProvider } from './movie-source-provider.mjs';
import { sites } from './movie-source-sites.mjs';

function createDeferred() {
  let resolve;
  const promise = new Promise(fulfill => { resolve = fulfill; });
  return { promise, resolve };
}

function createFakePage(evaluate) {
  let currentUrl = '';
  return {
    closed: false,
    navigations: [],
    async goto(url) {
      currentUrl = url;
      this.navigations.push(url);
      return { ok: () => true };
    },
    url: () => currentUrl,
    evaluate,
    locator: () => ({ waitFor: async () => {} }),
    async route() {},
    on() {},
    async close() {
      this.closed = true;
    },
  };
}

test('TopCinema provider page remains open until metadata lookups settle', async () => {
  const initialSearch = createDeferred();
  const jokerUrl = 'https://web6.topcinema.fan/joker-2019/';
  const page = createFakePage((callback, options) => {
    if (options?.endpoint?.includes('/search?')) return initialSearch.promise.then(data => ({ data }));
    if (options?.endpoint?.includes('/posts/114379')) {
      return Promise.resolve({ data: {
        id: 114379, link: jokerUrl, title: { rendered: 'Joker (2019)' },
        excerpt: { rendered: '<p>Arthur Fleck is the Joker.</p>' },
      } });
    }
    return Promise.resolve({ name: 'Joker (2019)' });
  });
  const topCinema = sites.find(site => site.name === 'TopCinema');
  const search = searchProvider({ newPage: async () => page }, topCinema, 'Joker (2019)');
  await new Promise(resolve => setImmediate(resolve));

  assert.equal(page.closed, false);
  initialSearch.resolve([{ id: 114379, title: 'Joker (2019)', url: jokerUrl }]);
  const results = await search;
  assert.equal(results[0].post_id, 114379);
  assert.equal(page.navigations[0], 'https://web6.topcinema.fan/wp-json/');
  assert.equal(page.closed, true);
});
