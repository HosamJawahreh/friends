import { chromium } from 'playwright-core';
import { searchAflaam } from './aflaam.mjs';
import { installMoviePageAdBlocking } from './movie-source-adblock.mjs';
import { resolveAflaamDownloads } from './aflaam-downloads.mjs';
import { aflaamHosts } from './movie-source-sites.mjs';
import {
  connectOverCdpWithRetry,
  disconnectFromCdp,
  withIsolatedContext,
} from './movie-source-browser-session.mjs';
import { buildAflaamImportPayload, postOracleJson } from './oracle-aflaam-import.mjs';

const taskApiBase = (process.env.ORACLE_TASK_API_ENDPOINT || '').replace(/\/+$/u, '');
const taskToken = process.env.ORACLE_WORKER_TOKEN || '';
const importEndpoint = process.env.ORACLE_MOVIE_IMPORT_ENDPOINT || '';
const importToken = process.env.ORACLE_MOVIE_IMPORT_TOKEN || '';
const cdpEndpoint = process.env.ORACLE_CHROMIUM_CDP_URL || 'http://127.0.0.1:9222';
const pollIntervalMs = Math.max(500, Number(process.env.ORACLE_TASK_POLL_INTERVAL_MS || 2000));
const taskTimeoutMs = Math.max(30000, Number(process.env.ORACLE_TASK_TIMEOUT_MS || 180000));
let stopping = false;

for (const signal of ['SIGINT', 'SIGTERM']) {
  process.on(signal, () => {
    stopping = true;
  });
}

function safeMessage(error) {
  return String(error?.message || 'Oracle Aflaam task failed.')
    .replace(/https?:\/\/[^\s"']+/giu, '[redacted URL]')
    .replace(/((?:cookie|authorization)\s*:\s*)[^\r\n]+/giu, '$1[redacted]')
    .slice(0, 450);
}

function taskEndpoint(taskId, action) {
  return `${taskApiBase}/${encodeURIComponent(taskId)}/${action}`;
}

async function claimTask() {
  return postOracleJson(`${taskApiBase}/claim`, taskToken, undefined);
}

async function completeTask(task, payload) {
  return postOracleJson(taskEndpoint(task.task_id, 'complete'), taskToken, payload);
}

async function failTask(task, errorCode, error) {
  return postOracleJson(taskEndpoint(task.task_id, 'fail'), taskToken, {
    task_id: task.task_id,
    attempt: task.attempt,
    error_code: errorCode,
    message: safeMessage(error),
  });
}

function searchResultJson(task, outcome) {
  const results = Array.isArray(outcome?.results) ? outcome.results.map(result => ({
    external_id: String(result.external_id || ''),
    title: result.title,
    original_title: result.original_title || result.title,
    year: result.year ? Number(result.year) : null,
    type: 'movie',
    description: result.description || '',
    poster_url: result.poster || null,
    genres: Array.isArray(result.genres) ? result.genres : [],
    director: Array.isArray(result.director) ? result.director : [],
    writers: Array.isArray(result.writers) ? result.writers : [],
    cast: Array.isArray(result.cast) ? result.cast : [],
    imdb_rating: result.imdb_rating ? Number(result.imdb_rating) : null,
    original_language: result.original_language || null,
    subtitle_languages: Array.isArray(result.subtitle_languages) ? result.subtitle_languages : [],
    source_url: result.url,
    quality_options: Array.isArray(result.quality_options) ? result.quality_options : [],
  })) : [];

  return {
    task_id: task.task_id,
    attempt: task.attempt,
    provider: 'Aflaam',
    query: task.request.query,
    search_status: outcome?.status || (results.length ? 'MATCH_FOUND' : 'NO_RESULTS_RETURNED'),
    raw_count: Number(outcome?.raw_count || 0),
    results,
  };
}

async function processSearchTask(browser, task) {
  if (typeof task.request?.query !== 'string' || task.request.query.trim() === '') {
    throw new Error('The Aflaam search task has no query.');
  }
  const outcome = await withIsolatedContext(
    browser,
    10000,
    taskTimeoutMs,
    async context => {
      const page = await context.newPage();
      try {
        await installMoviePageAdBlocking(page, [...aflaamHosts]);
        return await searchAflaam(task.request.query, page);
      } finally {
        await page.close().catch(() => {});
      }
    },
    new Set(),
    'Aflaam search',
  );
  await completeTask(task, searchResultJson(task, outcome));
}

async function processResolveTask(browser, task) {
  const request = task.request || {};
  const variants = await withIsolatedContext(
    browser,
    10000,
    taskTimeoutMs,
    context => resolveAflaamDownloads(context, request.source_url, request.preferred_quality),
    new Set(),
    'Aflaam media resolution',
  );
  const selected = variants.find(variant => variant.quality === request.preferred_quality) || variants[0];
  if (!selected) {
    throw new Error('Aflaam returned no validated downloadable quality.');
  }
  const importPayload = buildAflaamImportPayload(task, selected);
  const acknowledgement = await postOracleJson(importEndpoint, importToken, importPayload);
  if (acknowledgement?.accepted !== true || !acknowledgement.import_id) {
    throw new Error('Laravel did not acknowledge the import.');
  }

  try {
    await completeTask(task, {
      task_id: task.task_id,
      attempt: task.attempt,
      accepted: true,
      import_id: acknowledgement.import_id,
      queue_status: acknowledgement.queue_status,
    });
  } catch (error) {
    error.importAccepted = true;
    throw error;
  }
}

async function processTask(browser, task) {
  try {
    if (task.operation === 'search') {
      await processSearchTask(browser, task);
      process.stdout.write(`task=${task.task_id} operation=search status=completed\n`);
      return;
    }
    if (task.operation === 'resolve') {
      await processResolveTask(browser, task);
      process.stdout.write(`task=${task.task_id} operation=resolve status=accepted\n`);
      return;
    }
    throw new Error('The Oracle task operation is not supported.');
  } catch (error) {
    if (error?.importAccepted) {
      process.stderr.write(`task=${task.task_id} status=callback_pending\n`);
      return;
    }
    const code = task.operation === 'search' ? 'SEARCH_FAILED' : 'RESOLUTION_FAILED';
    process.stderr.write(`task=${task.task_id} operation=${task.operation} status=failed reason=${safeMessage(error)}\n`);
    try {
      await failTask(task, code, error);
    } catch {
      process.stderr.write(`task=${task.task_id} status=callback_pending\n`);
    }
  }
}

async function runWorker() {
  if (!taskApiBase.startsWith('https://') || taskToken.length < 32
    || !importEndpoint.startsWith('https://') || importToken.length < 32) {
    throw new Error('Oracle task or import HTTPS endpoint credentials are not configured.');
  }
  const browser = await connectOverCdpWithRetry(
    (endpoint, options) => chromium.connectOverCDP(endpoint, options),
    cdpEndpoint,
    Number(process.env.ORACLE_CDP_CONNECT_TIMEOUT_MS || 10000),
  );

  try {
    while (!stopping) {
      try {
        const task = await claimTask();
        if (task?.task_id) {
          await processTask(browser, task);
          continue;
        }
      } catch (error) {
        process.stderr.write(`status=poll_retry reason=${safeMessage(error)}\n`);
      }
      await new Promise(resolve => setTimeout(resolve, pollIntervalMs));
    }
  } finally {
    disconnectFromCdp(browser);
  }
}

runWorker().catch(error => {
  process.stderr.write(`status=worker_exit reason=${safeMessage(error)}\n`);
  process.exitCode = 1;
});
