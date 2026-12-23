import test from 'node:test';
import assert from 'node:assert/strict';
import { sites, allowedMovieUrl } from './movie-source-sites.mjs';

test('MyCima is primary and TopCinema is the fallback metadata provider', () => {
  assert.deepEqual(sites.map(site => site.name), ['MyCima', 'TopCinema']);
  assert.equal(allowedMovieUrl('https://web6.topcinema.fan/joker/'), true);
  assert.equal(allowedMovieUrl('http://web6.topcinema.fan/joker/'), false);
  assert.equal(allowedMovieUrl('https://web6.topcinema.fan/wp-json/wp/v2/posts/114379'), false);
});
