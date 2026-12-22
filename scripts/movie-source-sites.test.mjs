import assert from 'node:assert/strict';
import test from 'node:test';
import { allowedMovieUrl, sites } from './movie-source-sites.mjs';

const fasel = sites.find(site => site.name === 'FaselHD');

test('FaselHD searches its current canonical host and accepts movie links from both known hosts', () => {
  assert.equal(fasel.origin, 'https://www.faselhd.cc');
  assert.equal(allowedMovieUrl('https://www.faselhd.cc/movies/joker-2019', fasel), true);
  assert.equal(allowedMovieUrl('https://web122112x.faselhdx.life/movies/joker-2019', fasel), true);
});

test('FaselHD rejects nonmovie paths and lookalike hosts', () => {
  assert.equal(allowedMovieUrl('https://www.faselhd.cc/series/joker', fasel), false);
  assert.equal(allowedMovieUrl('https://www.faselhd.cc.evil.example/movies/joker', fasel), false);
  assert.equal(allowedMovieUrl('http://www.faselhd.cc/movies/joker', fasel), false);
});
