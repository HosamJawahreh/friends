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
    return new Response(JSON.stringify({ accepted: true }), {
      status: 202,
      headers: { 'content-type': 'application/json' },
    });
  });

  assert.equal(response.accepted, true);
  assert.equal(request.url, 'https://friends.example/api/import');
  assert.equal(request.options.redirect, 'error');
  assert.equal(request.options.headers.Authorization, `Bearer ${'x'.repeat(40)}`);
  assert.deepEqual(JSON.parse(request.options.body), { ok: true });
  await assert.rejects(postOracleJson('http://friends.example/api/import', 'x'.repeat(40), {}), /endpoint or bearer token is invalid/);
});

test('Oracle API requests can be aborted during a graceful worker shutdown', async () => {
  const controller = new AbortController();
  let requestSignal;
  const request = postOracleJson('https://friends.example/api/tasks/claim', 'x'.repeat(40), undefined, async (_url, options) => {
    requestSignal = options.signal;
    return new Promise((_resolve, reject) => {
      requestSignal.addEventListener('abort', () => reject(new Error('request aborted')), { once: true });
    });
  }, controller.signal);

  await Promise.resolve();
  controller.abort();
  const error = await request.catch(caught => caught);

  assert.equal(requestSignal.aborted, true);
  assert.match(error.message, /no HTTP response over HTTPS/u);
  assert.doesNotMatch(error.message, /friends\.example/u);
});

test('Oracle API diagnostics retain Laravel status, field names and validation errors without sensitive values', async () => {
  const error = await postOracleJson('https://friends.example/api/tasks/example/complete', 'x'.repeat(40), {}, async () => new Response(JSON.stringify({
    message: 'The given data was invalid.',
    errors: {
      'results.0.year': ['The results.0.year field must be an integer.'],
      source_url: ['The URL https://aflaam.com/private-token is not approved. Cookie: private-cookie-value'],
    },
  }), {
    status: 422,
    headers: { 'content-type': 'application/json; charset=utf-8' },
  })).catch(caught => caught);

  assert.equal(error.httpStatus, 422);
  assert.equal(error.contentType, 'application/json');
  assert.equal(error.responseKind, 'JSON');
  assert.match(error.message, /Laravel API HTTP 422/);
  assert.match(error.message, /results\.0\.year=/);
  assert.match(error.message, /source_url=/);
  assert.doesNotMatch(error.message, /private-token|private-cookie-value|x{40}/u);
});

test('Oracle API diagnostics distinguish HTML errors and malformed JSON responses', async () => {
  const htmlError = await postOracleJson('https://friends.example/api/tasks/claim', 'x'.repeat(40), undefined, async () => new Response(
    '<!doctype html><title>Gateway Error</title>',
    { status: 502, headers: { 'content-type': 'text/html; charset=UTF-8' } },
  )).catch(caught => caught);
  assert.equal(htmlError.httpStatus, 502);
  assert.equal(htmlError.responseKind, 'HTML');
  assert.match(htmlError.message, /HTTP 502 \(text\/html; response=HTML\)/u);
  assert.doesNotMatch(htmlError.message, /Gateway Error/u);

  const malformed = await postOracleJson('https://friends.example/api/tasks/heartbeat', 'x'.repeat(40), {}, async () => new Response(
    '{not valid json',
    { status: 200, headers: { 'content-type': 'application/json' } },
  )).catch(caught => caught);
  assert.equal(malformed.httpStatus, 200);
  assert.equal(malformed.responseKind, 'malformed JSON');
});

test('Oracle API transport errors identify the absent HTTP response without printing the URL', async () => {
  const error = await postOracleJson('https://friends.example/private-token', 'x'.repeat(40), {}, async () => {
    throw Object.assign(new Error('fetch failed'), { cause: { code: 'ECONNRESET' } });
  }).catch(caught => caught);

  assert.match(error.message, /no HTTP response over HTTPS \(ECONNRESET\)/u);
  assert.doesNotMatch(error.message, /friends\.example|private-token|x{40}/u);
});
