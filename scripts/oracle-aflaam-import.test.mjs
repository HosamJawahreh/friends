import test from 'node:test';
import assert from 'node:assert/strict';
import { buildAflaamImportPayload, postOracleJson } from './oracle-aflaam-import.mjs';

function resolutionTask() {
  return {
    task_id: 'a31dbe42-b432-4d0b-9a5e-4b8200149fc2',
    attempt: 3,
    operation: 'resolve',
    request: {
      provider: 'Aflaam',
      external_id: '920',
      source_url: 'https://aflaam.com/movie/920/joker',
      title: 'Joker (2019)',
      original_title: 'Joker',
      year: 2019,
      description: 'Arabic synopsis',
      poster_url: 'https://images.aflaam.com/thumb/830x506/uploads/zQJOr.jpeg',
      original_language: 'en',
      subtitle_languages: ['ar'],
      genres: ['Crime', 'Drama'],
      idempotency_key: 'joker-import-2019-0001',
    },
  };
}

function resolvedVariant(overrides = {}) {
  return {
    url: 'https://af2.dl365s.com/download/joker?start_download=1',
    quality: '720p',
    server: 'af2.dl365s.com',
    filename: 'Joker.2019.720p.BluRay.aflaam.com.mp4',
    referer: 'https://aflaam.com/download/6120/920/joker',
    user_agent: 'Oracle Chromium Test UA',
    content_length: 822203346,
    supports_range: true,
    cookie: 'aflaam-session=scoped',
    cookie_host: 'af2.dl365s.com',
    ...overrides,
  };
}

test('import resolution JSON contains the fresh media URL, quality, metadata and scoped headers', () => {
  const payload = buildAflaamImportPayload(resolutionTask(), resolvedVariant());

  assert.equal(payload.provider, 'Aflaam');
  assert.equal(payload.task_id, resolutionTask().task_id);
  assert.equal(payload.attempt, 3);
  assert.equal(payload.selected_quality, '720p');
  assert.equal(payload.fresh_media_url, 'https://af2.dl365s.com/download/joker?start_download=1');
  assert.equal(payload.download_referer, 'https://aflaam.com/download/6120/920/joker');
  assert.equal(payload.user_agent, 'Oracle Chromium Test UA');
  assert.equal(payload.cookie_host, 'af2.dl365s.com');
  assert.deepEqual(payload.subtitle_languages, ['ar']);
  assert.deepEqual(payload.genres, ['Crime', 'Drama']);
});

test('import resolution rejects an unapproved media host and a cookie for another host', () => {
  assert.throws(() => buildAflaamImportPayload(resolutionTask(), resolvedVariant({
    url: 'https://127.0.0.1/private.mp4',
  })), /valid import payload/);
  assert.throws(() => buildAflaamImportPayload(resolutionTask(), resolvedVariant({
    cookie_host: 'aflaam.com',
  })), /valid import payload/);
});

test('Oracle API sender uses authenticated HTTPS JSON and rejects insecure endpoints', async () => {
  let request;
  const response = await postOracleJson('https://friends.example/api/import', 'x'.repeat(40), { ok: true }, async (url, options) => {
    request = { url, options };
    return { status: 202, ok: true, json: async () => ({ accepted: true }) };
  });

  assert.equal(response.accepted, true);
  assert.equal(request.url, 'https://friends.example/api/import');
  assert.equal(request.options.redirect, 'error');
  assert.equal(request.options.headers.Authorization, `Bearer ${'x'.repeat(40)}`);
  assert.deepEqual(JSON.parse(request.options.body), { ok: true });
  await assert.rejects(postOracleJson('http://friends.example/api/import', 'x'.repeat(40), {}), /endpoint or bearer token is invalid/);
});
