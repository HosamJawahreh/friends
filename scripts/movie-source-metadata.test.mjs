import assert from 'node:assert/strict';
import test from 'node:test';
import { enrichMovieResult, isMatchingMovieTitle } from './movie-source-metadata.mjs';

test('prefers the matching source-page title, synopsis, and poster over search-card metadata', () => {
  const result = enrichMovieResult({
    title: 'The Equalizer',
    description: 'Unrelated search-card text',
    poster: 'https://static.faselhdcdn.com/cards/wide-banner.jpg',
  }, {
    titles: [
      { value: 'The Equalizer 3 (2023) | FaselHD', source: 'og:title' },
      { value: 'Related recommendations', source: 'h1' },
    ],
    year: '2023-08-30',
    descriptions: ['Robert McCall finds himself at home in Southern Italy.'],
    images: [
      { url: 'https://static.faselhdcdn.com/images/site-logo.png', width: 400, height: 80, className: 'logo' },
      { url: 'https://static.faselhdcdn.com/images/equalizer-3-poster.jpg', width: 600, height: 900, className: 'movie-poster', source: 'img' },
    ],
  }, 'The Equalizer');

  assert.equal(result.title, 'The Equalizer 3 (2023)');
  assert.equal(result.description, 'Robert McCall finds himself at home in Southern Italy.');
  assert.equal(result.poster, 'https://static.faselhdcdn.com/images/equalizer-3-poster.jpg');
});

test('does not replace result metadata with an unrelated source-page heading', () => {
  const result = enrichMovieResult({
    title: 'The Equalizer 2 (2018)',
    description: 'A source-provided synopsis.',
    poster: null,
  }, {
    titles: [{ value: 'Recommended movies', source: 'h1' }],
    descriptions: ['Join our site and watch online.'],
    images: [{ url: 'https://example.com/banner.jpg', width: 1200, height: 400, source: 'img' }],
  }, 'The Equalizer');

  assert.equal(result.title, 'The Equalizer 2 (2018)');
  assert.equal(result.description, 'A source-provided synopsis.');
  assert.equal(result.poster, null);
});

test('rejects a conflicting release year and generic poster metadata', () => {
  const result = enrichMovieResult({
    title: 'The Equalizer 2019',
    description: 'Card description.',
    poster: null,
  }, {
    titles: [{ value: 'The Equalizer (2014)', source: 'og:title' }],
    year: '2014',
    descriptions: ['A synopsis for a different release.'],
    images: [{ url: 'https://example.com/images/movie-banner.jpg', source: 'og:image' }],
  }, 'The Equalizer 2019');

  assert.equal(result.source_title_verified, false);
  assert.equal(result.poster, null);
});

test('matches legitimate sequels and release years without treating title numbers as years', () => {
  assert.equal(isMatchingMovieTitle('The Equalizer 2 (2018)', 'The Equalizer'), true);
  assert.equal(isMatchingMovieTitle('The Equalizer (2014)', 'The Equalizer 2014'), true);
  assert.equal(isMatchingMovieTitle('The Equalizer 2000 (1987)', 'The Equalizer'), false);
  assert.equal(isMatchingMovieTitle('The Equalizer 2000 (1987)', 'The Equalizer 2000'), false);
});
