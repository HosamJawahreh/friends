import assert from 'node:assert/strict';
import test from 'node:test';
import { allowedMovieUrl, faselOrigin, sites } from './movie-source-sites.mjs';

const fasel = sites.find(site => site.name === 'FaselHD');

test('FaselHD searches its reachable movie mirror and accepts movie links from both known hosts', () => {
  assert.equal(fasel.origin, 'https://web122218x.faselhdx.life');
  assert.equal(allowedMovieUrl('https://www.faselhd.cc/movies/joker-2019', fasel), true);
  assert.equal(allowedMovieUrl('https://web122112x.faselhdx.life/movies/joker-2019', fasel), true);
});

test('FaselHD mirror override accepts only a movie source origin', () => {
  assert.equal(faselOrigin('https://web123x.faselhdx.life'), 'https://web123x.faselhdx.life');
  assert.equal(faselOrigin('https://evil.example'), 'https://web122218x.faselhdx.life');
  assert.equal(faselOrigin('https://web123x.faselhdx.life/movies/joker'), 'https://web122218x.faselhdx.life');
});

test('FaselHD rejects nonmovie paths and lookalike hosts', () => {
  assert.equal(allowedMovieUrl('https://www.faselhd.cc/series/joker', fasel), false);
  assert.equal(allowedMovieUrl('https://www.faselhd.cc.evil.example/movies/joker', fasel), false);
  assert.equal(allowedMovieUrl('http://www.faselhd.cc/movies/joker', fasel), false);
});
