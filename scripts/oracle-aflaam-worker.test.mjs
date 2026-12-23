import test from 'node:test';
import assert from 'node:assert/strict';
import {
  heartbeatPayload,
  heartbeatRetryDelay,
  markTaskLeaseLost,
  searchResultJson,
  shouldAcknowledgeTaskFailure,
} from './oracle-aflaam-worker.mjs';

test('Aflaam search completion derives the Laravel external_id from the canonical detail URL', () => {
  const payload = searchResultJson({
    task_id: 'a31dbe42-b432-4d0b-9a5e-4b8200149fc2',
    attempt: 2,
    request: { query: 'joker 2019' },
  }, {
    status: 'MATCH_FOUND',
    raw_count: 1,
    results: [{
      title: 'Joker (2019)',
      original_title: 'Joker',
      year: '2019',
      description: 'Synopsis',
      poster: 'https://images.aflaam.com/joker.jpg',
      genres: ['Crime'],
      url: 'https://aflaam.com/movie/920/joker',
      quality_options: [{
        quality: '720p',
        displayed_size: '784 MB',
        download_page_url: 'https://aflaam.com/download/6120/920/joker',
      }],
    }],
  });

  assert.deepEqual(payload, {
    task_id: 'a31dbe42-b432-4d0b-9a5e-4b8200149fc2',
    attempt: 2,
    provider: 'Aflaam',
    query: 'joker 2019',
    search_status: 'MATCH_FOUND',
    raw_count: 1,
    results: [{
      external_id: '920',
      title: 'Joker (2019)',
      original_title: 'Joker',
      year: 2019,
      type: 'movie',
      description: 'Synopsis',
      poster_url: 'https://images.aflaam.com/joker.jpg',
      genres: ['Crime'],
      director: [],
      writers: [],
      cast: [],
      imdb_rating: null,
      original_language: null,
      subtitle_languages: [],
      source_url: 'https://aflaam.com/movie/920/joker',
      quality_options: [{
        quality: '720p',
        displayed_size: '784 MB',
        download_page_url: 'https://aflaam.com/download/6120/920/joker',
      }],
    }],
  });
});

test('Aflaam completion refuses missing or conflicting identifiers when the detail URL has no valid ID', () => {
  const task = {
    task_id: 'a31dbe42-b432-4d0b-9a5e-4b8200149fc2',
    attempt: 1,
    request: { query: 'joker 2019' },
  };

  assert.throws(() => searchResultJson(task, {
    status: 'MATCH_FOUND',
    raw_count: 1,
    results: [{ title: 'Joker (2019)', url: 'https://aflaam.com/movie/joker' }],
  }), /does not contain a valid movie or show identifier/u);

  assert.throws(() => searchResultJson(task, {
    status: 'MATCH_FOUND',
    raw_count: 1,
    results: [{ external_id: '921', title: 'Joker (2019)', url: 'https://aflaam.com/movie/920/joker' }],
  }), /does not match its detail URL/u);
});

test('heartbeat retries use bounded exponential delays', () => {
  assert.deepEqual([1, 2, 3, 4, 5, 9].map(heartbeatRetryDelay), [1000, 2000, 4000, 8000, 8000, 8000]);
});

test('a task lease conflict ends task-specific heartbeats and reports only the worker idle heartbeat', () => {
  const task = { task_id: 'task-1' };
  assert.deepEqual(heartbeatPayload(task, 'searching_aflaam'), {
    task_id: 'task-1', phase: 'searching_aflaam',
  });
  assert.equal(markTaskLeaseLost(task, Object.assign(new Error('lease expired'), { httpStatus: 409 })), true);
  assert.deepEqual(heartbeatPayload(task, 'searching_aflaam'), { phase: 'idle' });
  assert.equal(markTaskLeaseLost(task, Object.assign(new Error('transient body read failure'), { httpStatus: 200 })), false);
  assert.deepEqual(heartbeatPayload(null, 'idle'), { phase: 'idle' });
});

test('a completion is not followed by a duplicate failure acknowledgement unless Laravel explicitly rejected validation', () => {
  assert.equal(shouldAcknowledgeTaskFailure(new Error('navigation failed')), true);
  assert.equal(shouldAcknowledgeTaskFailure(Object.assign(new Error('validation failed'), {
    completionAttempted: true,
    httpStatus: 422,
  })), true);
  assert.equal(shouldAcknowledgeTaskFailure(Object.assign(new Error('response lost'), {
    completionAttempted: true,
  })), false);
  assert.equal(shouldAcknowledgeTaskFailure(Object.assign(new Error('server error'), {
    completionAttempted: true,
    httpStatus: 500,
  })), false);
  assert.equal(shouldAcknowledgeTaskFailure(Object.assign(new Error('lease expired'), {
    completionAttempted: true,
    httpStatus: 409,
  })), false);
});
