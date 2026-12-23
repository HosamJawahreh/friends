import assert from 'node:assert/strict';
import test from 'node:test';
import { buildOracleMovieImportPayload, resolveAndSubmitOracleMovieImport, submitOracleMovieImport } from './oracle-movie-handoff.mjs';

const movie = {
  provider: 'Aflaam',
  external_id: '920',
  source_url: 'https://aflaam.com/movie/920/joker',
  title: 'Joker',
  year: '2019',
  sources: { Aflaam: 'https://aflaam.com/movie/920/joker', MyCima: 'https://mycima.fly/movie/joker-2019' },
};
const variant = {
  url: 'https://af2.dl365s.com/download/joker-720',
  quality: '720p',
  server: 'af2.dl365s.com',
  filename: 'Joker.2019.720p.BluRay.aflaam.com.mp4',
  referer: 'https://aflaam.com/download/6120/920/joker',
  user_agent: 'Playwright test browser',
  content_length: 822203346,
  supports_range: true,
};

test('import payload carries validated file metadata and only destination-scoped cookies', () => {
  const payload = buildOracleMovieImportPayload(movie, {
    ...variant,
    cookie: 'aflaam-session=allowed',
    cookie_host: 'af2.dl365s.com',
  }, 'joker-2019-import-0001');

  assert.equal(payload.provider, 'Aflaam');
  assert.equal(payload.media_url, variant.url);
  assert.equal(payload.content_length, 822203346);
  assert.equal(payload.supports_range, true);
  assert.equal(payload.cookie_host, 'af2.dl365s.com');
  assert.equal(payload.fallback_sources.MyCima, movie.sources.MyCima);
  assert.equal('download_url' in payload, false);
});

test('unscoped cookies or unapproved media hosts are rejected before handoff', () => {
  assert.throws(() => buildOracleMovieImportPayload(movie, {
    ...variant,
    cookie: 'session=wrong-host',
    cookie_host: 'aflaam.com',
  }), /not scoped/);
  assert.throws(() => buildOracleMovieImportPayload(movie, {
    ...variant,
    url: 'https://127.0.0.1/private.mp4',
  }), /local validation/);
});

test('provider fallback sends the first provider that resolves a validated file and returns its acknowledgement', async () => {
  const tried = [];
  const payloads = [];
  const result = await resolveAndSubmitOracleMovieImport({
    movie,
    resolveProvider: async provider => {
      tried.push(provider);
      if (provider === 'Aflaam') throw new Error('download expired');
      return [{ ...variant, quality: '1080p', server: 'azrak.cddn.space', url: 'https://azrak.cddn.space/start_download=1' }];
    },
    submit: async payload => {
      payloads.push(payload);
      return { import_id: 17, accepted: true, queue_status: 'queued', duplicate: false };
    },
  });

  assert.deepEqual(tried, ['Aflaam', 'MyCima']);
  assert.equal(payloads[0].provider, 'MyCima');
  assert.equal(result.acknowledgement.import_id, 17);
  assert.equal(result.quality, '1080p');
});

test('InterServer handoff uses HTTPS bearer auth and rejects redirects without returning the token', async () => {
  let request;
  const acknowledgement = await submitOracleMovieImport({ title: 'Joker' }, {
    endpoint: 'https://friends.example/api/internal/oracle/v1/movie-imports',
    token: 'a'.repeat(48),
    fetchImplementation: async (url, options) => {
      request = { url, options };
      return { ok: true, async json() { return { import_id: 9, accepted: true, queue_status: 'queued' }; } };
    },
  });

  assert.equal(request.options.method, 'POST');
  assert.equal(request.options.redirect, 'error');
  assert.equal(request.options.headers.Authorization, `Bearer ${'a'.repeat(48)}`);
  assert.deepEqual(acknowledgement, { import_id: 9, accepted: true, queue_status: 'queued', duplicate: false });
  await assert.rejects(submitOracleMovieImport({}, {
    endpoint: 'https://friends.example/import', token: 'b'.repeat(48),
    fetchImplementation: async () => { throw new Error('secret should not appear in surfaced error'); },
  }), error => !error.message.includes('bbbb'));
});
