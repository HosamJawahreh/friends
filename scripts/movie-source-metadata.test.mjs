import assert from 'node:assert/strict';
import test from 'node:test';
import { enrichMovieResult, isMatchingMovieTitle, movieListingQuery } from './movie-source-metadata.mjs';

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

test('verifies a yearless source listing against the canonical page year', () => {
  const result = enrichMovieResult({
    title: 'Joker',
    description: 'Source listing description.',
    poster: null,
  }, {
    titles: [{ value: 'Joker', source: 'og:title' }],
    year: '2019-10-04',
    descriptions: ['A verified 2019 film synopsis.'],
    images: [],
  }, 'Joker (2019)');

  assert.equal(result.title, 'Joker (2019)');
  assert.equal(result.source_title_verified, true);
});

test('uses a matching year on the provider listing when the detail page omits it', () => {
  const result = enrichMovieResult({
    title: 'Joker (2019)',
    description: 'Provider listing description.',
    poster: null,
  }, {
    titles: [{ value: 'Joker', source: 'heading' }],
    descriptions: ['A verified source-page synopsis.'],
    images: [],
  }, ['Joker (2019)']);

  assert.equal(result.title, 'Joker (2019)');
  assert.equal(result.source_title_verified, true);
});

test('matches year-qualified searches against provider listings without release years', () => {
  assert.equal(movieListingQuery('Joker (2019)'), 'Joker');
  assert.equal(movieListingQuery('The Equalizer 3 (2023)'), 'The Equalizer 3');
  assert.equal(movieListingQuery('Blade Runner 2049'), 'Blade Runner 2049');
  assert.equal(movieListingQuery('1917'), '1917');
});

test('uses all catalog film identities to verify the correct sequel and year', () => {
  const requestedTitles = [
    'The Equalizer (2014)',
    'The Equalizer 2 (2018)',
    'The Equalizer 3 (2023)',
  ];
  const result = enrichMovieResult({
    title: 'The Equalizer 2',
    description: 'Provider listing description.',
    poster: null,
  }, {
    titles: [{ value: 'The Equalizer 2', source: 'heading' }],
    year: '2018-08-16',
    descriptions: ['A verified synopsis for the second film in the series.'],
    images: [],
  }, requestedTitles);
  const ambiguousResult = enrichMovieResult({
    title: 'The Equalizer',
    description: 'Provider listing description.',
    poster: null,
  }, {
    titles: [{ value: 'The Equalizer', source: 'heading' }],
    year: '2018-08-16',
    descriptions: [],
    images: [],
  }, requestedTitles);

  assert.equal(result.source_title_verified, true);
  assert.equal(result.title, 'The Equalizer 2 (2018)');
  assert.equal(ambiguousResult.source_title_verified, false);
});

test('matches legitimate sequels and release years without treating title numbers as years', () => {
  assert.equal(isMatchingMovieTitle('فيلم Joker 2019 مترجم', 'Joker'), true);
  assert.equal(isMatchingMovieTitle('فيلم Joker 2019 مترجم', 'Joker 2020'), false);
  assert.equal(isMatchingMovieTitle('مشاهدة فيلم Joker 1 2019 مترجم', 'Joker (2019)'), true);
  assert.equal(isMatchingMovieTitle('مشاهدة فيلم Joker 2 2019 مترجم', 'Joker (2019)'), false);
  assert.equal(isMatchingMovieTitle('The Equalizer 2 (2018)', 'The Equalizer'), true);
  assert.equal(isMatchingMovieTitle('The Equalizer (2014)', 'The Equalizer 2014'), true);
  assert.equal(isMatchingMovieTitle('The Equalizer 2 (2018)', 'The Equalizer (2018)'), false);
  assert.equal(isMatchingMovieTitle('The Equalizer 2000 (1987)', 'The Equalizer'), false);
  assert.equal(isMatchingMovieTitle('The Equalizer 2000 (1987)', 'The Equalizer 2000'), false);
});

test('uses the requested film title for a verified first-installment alias', () => {
  const result = enrichMovieResult({
    title: 'مشاهدة فيلم Joker 1 2019 مترجم',
    poster: null,
    description: '',
  }, {
    titles: [{ value: 'مشاهدة فيلم Joker 1 2019 مترجم', source: 'og:title' }],
    year: '2019',
    descriptions: ['Joker is a 2019 psychological thriller starring Joaquin Phoenix.'],
    images: [],
  }, ['Joker (2019)']);

  assert.equal(result.title, 'Joker (2019)');
  assert.equal(result.source_title_verified, true);
});
