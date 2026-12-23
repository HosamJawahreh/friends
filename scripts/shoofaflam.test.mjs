import test from 'node:test';
import assert from 'node:assert/strict';
import { searchShoofAflam } from './shoofaflam.mjs';

test('Shoof Aflam returns the matching movie and excludes sequels and series', async () => {
  let requested;
  const results = await searchShoofAflam('Joker (2019)', async url => {
    requested = url;
    return [
      { slug: 'joker-2019', title_en: 'Joker', year: 2019, type: 'movie', poster_path: '/joker.jpg', genre: 'crime' },
      { slug: 'joker-2024', title_en: 'Joker: Folie à Deux', year: 2024, type: 'movie' },
      { slug: 'joker-series', title_en: 'Joker', year: 2019, type: 'series' },
    ];
  });
  assert.equal(requested, 'https://shoofaflam.tv/api/search/j.json');
  assert.equal(results.length, 1);
  assert.equal(results[0].title, 'Joker (2019)');
  assert.equal(results[0].poster, 'https://image.tmdb.org/t/p/w500/joker.jpg');
  assert.deepEqual(results[0].genres, ['crime']);
  assert.equal(results[0].available, false);
});
