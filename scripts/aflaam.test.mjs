import test from 'node:test';
import assert from 'node:assert/strict';
import {
  extractAflaamCards,
  extractAflaamExternalId,
  extractAflaamQualityOptions,
  normalizeAflaamDetail,
  searchAflaam,
} from './aflaam.mjs';

const jokerCard = {
  title: 'Joker',
  type: 'movie',
  url: 'https://aflaam.com/movie/920/joker',
  poster: 'https://images.aflaam.com/thumb/212x300/uploads/zQJOr.jpeg',
  imdb_rating: '8.5',
};

test('Aflaam result extraction accepts movie and series detail cards and removes duplicate or foreign links', () => {
  const cards = extractAflaamCards([
    jokerCard,
    { ...jokerCard, title: 'Duplicate Joker' },
    { title: 'A series', url: 'https://aflaam.com/series/12/example' },
    { title: 'Foreign', url: 'https://evil.example/movie/1/foreign' },
    { title: 'Category', url: 'https://aflaam.com/category/20/drama' },
  ]);

  assert.equal(cards.length, 2);
  assert.equal(cards[0].external_id, '920');
  assert.equal(cards[0].type, 'movie');
  assert.equal(cards[1].type, 'series');
  assert.equal(cards[1].external_id, '12');
});

test('Aflaam external IDs are the numeric identifiers in approved movie or series detail URLs', () => {
  assert.equal(extractAflaamExternalId('https://aflaam.com/movie/920/joker'), '920');
  assert.equal(extractAflaamExternalId('https://aflaam.com/series/12/example'), '12');
  assert.equal(extractAflaamExternalId('https://evil.example/movie/920/joker'), '');
  assert.equal(extractAflaamExternalId('https://aflaam.com/movie/joker'), '');
});

test('Aflaam matches the detail-page release year and rejects a title with a conflicting year', () => {
  const result = normalizeAflaamDetail(jokerCard, {
    title: 'Joker', year: '2019', description: 'Arabic plot summary.',
    poster: 'https://images.aflaam.com/thumb/830x506/uploads/zQJOr.jpeg',
    original_language: 'الإنجليزية', subtitle_language: 'العربية',
  }, 'joker 2019');
  const sequel = normalizeAflaamDetail(jokerCard, {
    title: 'Joker: Folie à Deux', year: '2024',
  }, 'joker 2019');

  assert.equal(result.title, 'Joker (2019)');
  assert.equal(result.year, '2019');
  assert.equal(result.poster, 'https://images.aflaam.com/thumb/830x506/uploads/zQJOr.jpeg');
  assert.equal(result.original_language, 'en');
  assert.equal(result.subtitle_language, 'ar');
  assert.equal(sequel, null);
});

test('Aflaam searches the full query, retries without the year, and filters the returned sequel', async () => {
  const visits = [];
  const page = {
    currentUrl: '',
    detail: null,
    async goto(url) {
      this.currentUrl = url;
      visits.push(url);
      return { ok: () => true };
    },
    url() {
      return this.currentUrl;
    },
    locator(selector) {
      if (selector === 'a.box[href]') {
        return {
          evaluateAll: callback => callback(this.currentUrl.includes('/search?q=joker') && !this.currentUrl.includes('2019')
            ? [jokerCard, {
              title: 'Joker: Folie à Deux',
              url: 'https://aflaam.com/movie/2195/joker-folie-a-deux',
              poster: 'https://images.aflaam.com/joker-folie.jpg',
            }].map(card => ({
              href: card.url,
              pathname: new URL(card.url).pathname,
              querySelector: selectorName => selectorName === '.entry-title'
                ? { textContent: card.title }
                : selectorName === '.entry-image img, img'
                  ? { currentSrc: card.poster, src: card.poster, getAttribute: () => '' }
                  : selectorName === '.label.rating'
                    ? { textContent: '8.5' }
                    : null,
            }))
            : []),
        };
      }
      if (selector === 'a.link-download[href]') {
        return { evaluateAll: async () => [] };
      }
      return { waitFor: async () => {} };
    },
    async evaluate() {
      return this.currentUrl.includes('/920/')
        ? { title: 'Joker', year: '2019', description: 'Arabic description.' }
        : { title: 'Joker: Folie à Deux', year: '2024' };
    },
  };

  const outcome = await searchAflaam('joker 2019', page);

  assert.deepEqual(visits.slice(0, 2).map(url => new URL(url).searchParams.get('q')), ['joker 2019', 'joker']);
  assert.equal(outcome.status, 'MATCH_FOUND');
  assert.equal(outcome.results.length, 1);
  assert.equal(outcome.results[0].title, 'Joker (2019)');
});

test('Aflaam navigation uses a 30-second timeout and retries one transient failure', async () => {
  const calls = [];
  const page = {
    currentUrl: '',
    async goto(url, options) {
      calls.push({ url, options });
      if (calls.length === 1) {
        throw new Error('net::ERR_CONNECTION_RESET');
      }
      this.currentUrl = url;
      return { ok: () => true };
    },
    url() {
      return this.currentUrl;
    },
    locator(selector) {
      if (selector === 'a.box[href]') {
        return { evaluateAll: async () => [] };
      }
      return { waitFor: async () => {} };
    },
  };

  const outcome = await searchAflaam('ride along', page);

  assert.equal(calls.length, 2);
  assert.deepEqual(calls.map(call => call.options.timeout), [30000, 30000]);
  assert.equal(outcome.status, 'NO_RESULTS_RETURNED');
});

test('Aflaam search JSON quality options read quality from the parent group and omit media URLs', () => {
  const options = extractAflaamQualityOptions([
    { url: 'https://aflaam.com/download/6119/920/joker', quality_group: '1.4 GB 1080p' },
    { url: 'https://aflaam.com/download/6120/920/joker', quality_group: '784.1 MB 720p' },
    { url: 'https://aflaam.com/download/6118/920/joker', quality_group: '566.6 MB 480p' },
    { url: 'https://cdn.aflaam.com/video.mp4', quality_group: '1080p' },
  ]);

  assert.deepEqual(options.map(option => [option.quality, option.displayed_size]), [
    ['720p', '784.1 MB'], ['1080p', '1.4 GB'], ['480p', '566.6 MB'],
  ]);
  assert.equal('media_url' in options[0], false);
});
