import test from 'node:test';
import assert from 'node:assert/strict';
import { allowedMovieUrl, sites } from './movie-source-sites.mjs';
import { normalizeTopCinemaPost, searchTopCinema } from './topcinema.mjs';

const origin = 'https://web6.topcinema.fan';
const joker = {
  id: 114379, title: 'فيلم Joker 2019 مترجم اون لاين', url: `${origin}/joker-2019/`,
};
const sequel = {
  id: 200000, title: 'Joker: Folie à Deux (2024)', url: `${origin}/joker-folie-a-deux-2024/`,
};
const post = {
  id: 114379, link: joker.url, title: { rendered: 'فيلم Joker 2019 مترجم اون لاين' },
  date: '2025-01-01T10:00:00', excerpt: { rendered: '<p>A film about Arthur Fleck.</p>' },
  _embedded: { 'wp:featuredmedia': [{ source_url: `${origin}/poster.jpg` }] },
};
const microdata = {
  name: 'فيلم Joker 2019 مترجم اون لاين', datePublished: '01-10-2024', genre: ['Crime', 'Drama'],
  director: [{ name: 'Todd Phillips' }], actor: [{ name: 'Joaquin Phoenix' }, { name: 'Robert De Niro' }],
  author: [{ name: 'Todd Phillips' }, { name: 'Scott Silver' }],
  imdbRating: '8.4', aggregateRating: { ratingValue: '9.9' }, duration: 'PT45M',
};

test('TopCinema is the sole registered site and rejects lookalike or redirected hosts', () => {
  assert.deepEqual(sites.map(site => site.name), ['TopCinema', 'Shoof Aflam']);
  assert.equal(allowedMovieUrl(joker.url), true);
  assert.equal(allowedMovieUrl('https://topcineema.guru/joker-2019/'), true);
  assert.equal(allowedMovieUrl('https://web6.topcinema.fan.evil.example/joker/'), false);
  assert.equal(allowedMovieUrl('https://unavailable.example/joker/'), false);
});

test('Joker 2019 search fetches post 114379 and excludes the 2024 sequel', async () => {
  const requests = [];
  const results = await searchTopCinema('Joker (2019)', async url => {
    requests.push(url);
    return url.includes('/search?') ? [joker, sequel] : post;
  }, async () => microdata);
  assert.equal(requests[0], `${origin}/wp-json/wp/v2/search?search=Joker&per_page=100`);
  assert.equal(requests[1], `${origin}/wp-json/wp/v2/posts/114379?_embed=1`);
  assert.equal(requests.length, 2);
  assert.equal(results.length, 1);
  assert.equal(results[0].post_id, 114379);
  assert.equal(results[0].title, 'Joker (2019)');
  assert.equal(results[0].available, false);
});

test('movie metadata uses release year rather than article date and never trusts duration', () => {
  const result = normalizeTopCinemaPost(post, microdata);
  assert.equal(result.year, '2019');
  assert.equal(result.poster, `${origin}/poster.jpg`);
  assert.deepEqual(result.director, ['Todd Phillips']);
  assert.deepEqual(result.cast, ['Joaquin Phoenix', 'Robert De Niro']);
  assert.deepEqual(result.genres, ['Crime', 'Drama']);
  assert.deepEqual(result.writers, ['Todd Phillips', 'Scott Silver']);
  assert.equal(result.imdb_rating, '8.4');
  assert.equal('duration' in result, false);
});

test('unavailable search and foreign post links do not produce results', async () => {
  await assert.rejects(searchTopCinema('Joker', async () => { throw new Error('unavailable'); }, async () => ({})), /unavailable/);
  const results = await searchTopCinema('Joker', async url => url.includes('/search?') ? [joker] : { ...post, link: 'https://foreign.example/joker/' }, async () => ({}));
  assert.deepEqual(results, []);
});

test('TopCinema bounds detail requests for broad results to avoid closing a live browser request', async () => {
  const entries = Array.from({ length: 30 }, (_, index) => ({
    id: index + 1,
    title: `Joker ${index + 1}`,
    url: `${origin}/joker-${index + 1}/`,
  }));
  const requests = [];
  const results = await searchTopCinema('Joker', async url => {
    requests.push(url);
    if (url.includes('/search?')) return entries;
    const id = Number(url.match(/posts\/(\d+)/)?.[1]);
    return {
      id, link: `${origin}/joker-${id}/`, title: { rendered: `Joker ${id}` },
      excerpt: { rendered: '<p>Joker story synopsis with enough detail.</p>' },
    };
  }, async () => ({}));

  assert.equal(results.length, 4);
  assert.equal(requests.length, 5);
});
