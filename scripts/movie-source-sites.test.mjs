import test from 'node:test';
import assert from 'node:assert/strict';
import { sites, allowedMovieUrl, authorizedMediaHosts } from './movie-source-sites.mjs';

test('Aflaam is the only registered provider and its detail URLs are restricted', () => {
  assert.deepEqual(sites.map(site => site.name), ['Aflaam']);
  assert.equal(allowedMovieUrl('https://aflaam.com/movie/920/joker'), true);
  assert.equal(allowedMovieUrl('http://aflaam.com/movie/920/joker'), false);
  assert.equal(allowedMovieUrl('https://evil.example/movie/920/joker'), false);
  assert.equal(allowedMovieUrl('https://aflaam.com/wp-json/wp/v2/posts/920'), false);
});

test('authorized Aflaam media hosts come from the environment allowlist', () => {
  const original = process.env.MOVIE_AUTHORIZED_MEDIA_HOSTS;
  process.env.MOVIE_AUTHORIZED_MEDIA_HOSTS = 'af2.dl365s.com,cdn.aflaam-media.example';
  assert.deepEqual(authorizedMediaHosts(), ['af2.dl365s.com', 'cdn.aflaam-media.example']);
  if (original === undefined) delete process.env.MOVIE_AUTHORIZED_MEDIA_HOSTS;
  else process.env.MOVIE_AUTHORIZED_MEDIA_HOSTS = original;
});
