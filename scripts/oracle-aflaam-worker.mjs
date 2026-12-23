import { chromium } from 'playwright-core';
import { pathToFileURL } from 'node:url';
import { extractAflaamExternalId, searchAflaam } from './aflaam.mjs';
import { installMoviePageAdBlocking } from './movie-source-adblock.mjs';
import { resolveAflaamDownloads } from './aflaam-downloads.mjs';
import { aflaamHosts } from './movie-source-sites.mjs';
import {
  closeActiveContexts,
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
const pollIntervalMs = Math.max(100, Number(process.env.ORACLE_TASK_POLL_INTERVAL_MS || 250));
const taskTimeoutMs = Math.max(30000, Number(process.env.ORACLE_TASK_TIMEOUT_MS || 180000));
let stopping = false;
let activeTask = null;
let currentPhase = 'idle';
let shutdownPromise = null;
let shutdownDeadlineTimer = null;
let apiAbortController = new AbortController();
const activeContexts = new Set();
const shutdownGraceMs = 25000;

function safeMessage(error) {
  return String(error?.message || 'Oracle Aflaam task failed.')
    .replace(/https?:\/\/[^\s"']+/giu, '[redacted URL]')
    .replace(/((?:cookie|authorization)\s*:\s*)[^\r\n]+/giu, '$1[redacted]')
    .replace(/(?:bearer\s+)[A-Za-z0-9._~+/-]+=*/giu, 'Bearer [redacted]')
    .slice(0, 450);
}

function taskEndpoint(taskId, action) {
  return `${taskApiBase}/${encodeURIComponent(taskId)}/${action}`;
}

async function claimTask() {
  return postOracleJson(`${taskApiBase}/claim`, taskToken, undefined, fetch, apiAbortController.signal);
}

async function sendHeartbeat() {
  return postOracleJson(
    `${taskApiBase}/heartbeat`,
    taskToken,
    heartbeatPayload(activeTask, currentPhase),
    fetch,
    apiAbortController.signal,
  );
}

export function heartbeatPayload(task, phase) {
  if (!task || task.leaseLost) {
    return { phase: 'idle' };
  }

  return { task_id: task.task_id, phase };
}

function assertTaskLeaseActive(task) {
  if (activeTask?.task_id === task.task_id && activeTask.leaseLost) {
    throw Object.assign(new Error('The Oracle task lease is no longer active.'), { leaseLost: true });
  }
}

async function completeTask(task, payload) {
  try {
    return await postOracleJson(
      taskEndpoint(task.task_id, 'complete'), taskToken, payload, fetch, apiAbortController.signal,
    );
  } catch (error) {
    error.completionAttempted = true;
    throw error;
  }
}

async function failTask(task, errorCode, error) {
  return postOracleJson(taskEndpoint(task.task_id, 'fail'), taskToken, {
    task_id: task.task_id,
    attempt: task.attempt,
    error_code: errorCode,
    message: safeMessage(error),
  }, fetch, apiAbortController.signal);
}

export function searchResultJson(task, outcome) {
  const results = Array.isArray(outcome?.results) ? outcome.results.map(result => {
    const sourceUrl = result.url;
    const externalId = extractAflaamExternalId(sourceUrl);
    const extractedExternalId = String(result.external_id || '').trim();
    if (!externalId) {
      throw new Error('Aflaam result URL does not contain a valid movie or show identifier.');
    }
    if (extractedExternalId && extractedExternalId !== externalId) {
      throw new Error('Aflaam result identifier does not match its detail URL.');
    }

    return {
      external_id: externalId,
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
      source_url: sourceUrl,
      quality_options: Array.isArray(result.quality_options) ? result.quality_options : [],
    };
  }) : [];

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

export function heartbeatRetryDelay(failureCount) {
  const failures = Math.max(1, Math.floor(Number(failureCount) || 1));
  return Math.min(1000 * (2 ** Math.min(failures - 1, 3)), 8000);
}

export function markTaskLeaseLost(task, error) {
  if (!task || error?.httpStatus !== 409) {
    return false;
  }

  task.leaseLost = true;

  return true;
}

export function shouldAcknowledgeTaskFailure(error) {
  return !error?.completionAttempted || error.httpStatus === 422;
}

async function processSearchTask(browser, task) {
  currentPhase = 'searching_aflaam';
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
    activeContexts,
    'Aflaam search',
  );
  assertTaskLeaseActive(task);
  currentPhase = 'returning_results';
  await completeTask(task, searchResultJson(task, outcome));
}

async function processResolveTask(browser, task) {
  currentPhase = 'resolving_download';
  const request = task.request || {};
  const variants = await withIsolatedContext(
    browser,
    10000,
    taskTimeoutMs,
    context => resolveAflaamDownloads(context, request.source_url, request.preferred_quality),
    activeContexts,
    'Aflaam media resolution',
  );
  assertTaskLeaseActive(task);
  const selected = variants.find(variant => variant.quality === request.preferred_quality) || variants[0];
  if (!selected) {
    throw new Error('Aflaam returned no validated downloadable quality.');
  }
  const importPayload = buildAflaamImportPayload(task, selected);
  const acknowledgement = await postOracleJson(
    importEndpoint, importToken, importPayload, fetch, apiAbortController.signal,
  );
  if (acknowledgement?.accepted !== true || !acknowledgement.import_id) {
    throw new Error('Laravel did not acknowledge the import.');
  }
  assertTaskLeaseActive(task);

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
  const startedAt = Date.now();
  activeTask = task;
  try {
    if (task.operation === 'search') {
      await processSearchTask(browser, task);
      process.stdout.write(`task=${task.task_id} operation=search status=completed duration_ms=${Date.now() - startedAt}\n`);
      return;
    }
    if (task.operation === 'resolve') {
      await processResolveTask(browser, task);
      process.stdout.write(`task=${task.task_id} operation=resolve status=accepted duration_ms=${Date.now() - startedAt}\n`);
      return;
    }
    throw new Error('The Oracle task operation is not supported.');
  } catch (error) {
    if (stopping) {
      process.stderr.write(`task=${task.task_id} status=shutdown_interrupted\n`);
      return;
    }
    if (error?.httpStatus === 409) {
      markTaskLeaseLost(activeTask, error);
      process.stderr.write(`task=${task.task_id} status=lease_lost reason=${safeMessage(error)}\n`);
      return;
    }
    if (error?.leaseLost || activeTask?.leaseLost) {
      process.stderr.write(`task=${task.task_id} status=lease_lost reason=${safeMessage(error)}\n`);
      return;
    }
    if (error?.importAccepted) {
      process.stderr.write(`task=${task.task_id} status=callback_pending reason=${safeMessage(error)}\n`);
      return;
    }
    if (!shouldAcknowledgeTaskFailure(error)) {
      process.stderr.write(`task=${task.task_id} operation=${task.operation} status=acknowledgement_pending reason=${safeMessage(error)}\n`);
      return;
    }
    const code = task.operation === 'search' ? 'SEARCH_FAILED' : 'RESOLUTION_FAILED';
    process.stderr.write(`task=${task.task_id} operation=${task.operation} status=failed reason=${safeMessage(error)}\n`);
    try {
      await failTask(task, code, error);
    } catch (acknowledgementError) {
      process.stderr.write(`task=${task.task_id} status=callback_pending reason=${safeMessage(acknowledgementError)}\n`);
    }
  } finally {
    activeTask = null;
    currentPhase = 'idle';
  }
}

async function runHeartbeatLoop() {
  let failures = 0;
  while (!stopping) {
    try {
      await sendHeartbeat();
      if (stopping) return;
      failures = 0;
      await new Promise(resolve => setTimeout(resolve, 5000));
    } catch (error) {
      if (stopping) return;
      if (error?.httpStatus === 409 && activeTask) {
        markTaskLeaseLost(activeTask, error);
        process.stderr.write(`task=${activeTask.task_id} status=lease_lost reason=${safeMessage(error)}\n`);
        failures = 0;
        await new Promise(resolve => setTimeout(resolve, 5000));
        continue;
      }
      failures += 1;
      const retryMs = heartbeatRetryDelay(failures);
      process.stderr.write(`status=heartbeat_retry failures=${failures} retry_ms=${retryMs} reason=${safeMessage(error)}\n`);
      await new Promise(resolve => setTimeout(resolve, retryMs));
    }
  }
}

export async function runWorker() {
  if (!taskApiBase.startsWith('https://') || taskToken.length < 32
    || !importEndpoint.startsWith('https://') || importToken.length < 32) {
    throw new Error('Oracle task or import HTTPS endpoint credentials are not configured.');
  }
  stopping = false;
  shutdownPromise = null;
  shutdownDeadlineTimer = null;
  apiAbortController = new AbortController();
  activeContexts.closing = false;
  let browser = null;
  for (const signal of ['SIGINT', 'SIGTERM']) {
    process.once(signal, () => {
      stopping = true;
      apiAbortController.abort();
      shutdownPromise ||= closeActiveContexts(activeContexts);
      shutdownDeadlineTimer ||= setTimeout(() => {
        process.stderr.write('status=shutdown_deadline_exceeded action=disconnect_and_exit\n');
        disconnectFromCdp(browser);
        process.exit(1);
      }, shutdownGraceMs);
    });
  }

  browser = await connectOverCdpWithRetry(
    (endpoint, options) => chromium.connectOverCDP(endpoint, options),
    cdpEndpoint,
    Number(process.env.ORACLE_CDP_CONNECT_TIMEOUT_MS || 10000),
  );
  process.stdout.write('status=worker_connected cdp=localhost\n');
  const heartbeatLoop = runHeartbeatLoop();

  try {
    while (!stopping) {
      currentPhase = activeTask ? currentPhase : 'claiming';
      try {
        const task = await claimTask();
        if (task?.task_id) {
          activeTask = task;
          currentPhase = 'claiming';
          await processTask(browser, task);
          continue;
        }
      } catch (error) {
        process.stderr.write(`status=poll_retry reason=${safeMessage(error)}\n`);
      }
      if (!activeTask) currentPhase = 'idle';
      await new Promise(resolve => setTimeout(resolve, pollIntervalMs));
    }
  } finally {
    stopping = true;
    apiAbortController.abort();
    await heartbeatLoop;
    await (shutdownPromise ||= closeActiveContexts(activeContexts));
    disconnectFromCdp(browser);
    if (shutdownDeadlineTimer) {
      clearTimeout(shutdownDeadlineTimer);
      shutdownDeadlineTimer = null;
    }
    process.exit(0);
  }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  runWorker().catch(error => {
    process.stderr.write(`status=worker_exit reason=${safeMessage(error)}\n`);
    process.exitCode = 1;
  });
}
