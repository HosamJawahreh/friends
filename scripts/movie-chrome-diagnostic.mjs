import { chromium } from 'playwright-core';
import { spawn } from 'node:child_process';
import { constants } from 'node:fs';
import { access, mkdtemp, readFile, rm, stat } from 'node:fs/promises';
import { createConnection } from 'node:net';
import { tmpdir } from 'node:os';
import { delimiter, join } from 'node:path';

const browserLogs = [];
const capturedOutputLimit = 12000;

const addBrowserLog = (type, message, stack = '') => {
  if (browserLogs.length < 100) {
    browserLogs.push({
      type,
      message: String(message).slice(0, 2000),
      ...(stack ? { stack: String(stack).slice(0, 4000) } : {}),
    });
  }
};

const errorDetails = error => ({
  name: typeof error?.name === 'string' ? error.name : null,
  message: typeof error?.message === 'string' ? error.message : String(error ?? ''),
  stack: typeof error?.stack === 'string' ? error.stack : '',
});

const readRlimitAs = async path => {
  try {
    const contents = await readFile(path, 'utf8');
    const match = contents.match(/^Max address space\s+(\S+)\s+(\S+)/m);

    return match ? { soft: match[1], hard: match[2] } : null;
  } catch {
    return null;
  }
};

const isExecutableAccessible = async path => {
  if (!path) return false;

  try {
    if (!(await stat(path)).isFile()) return false;
    await access(path, constants.X_OK);
    return true;
  } catch {
    return false;
  }
};

const createChildRecord = () => ({
  pid: null,
  exit_code: null,
  exit_signal: null,
  spawn_error: null,
  stderr: '',
  stderr_truncated: false,
  stdout: '',
  stdout_truncated: false,
  rlimit_as: null,
  cdp_port_ever_available: false,
  timed_out: false,
  closed: false,
});

const appendCapturedOutput = (record, field, truncatedField, chunk) => {
  const combined = record[field] + chunk.toString();
  record[truncatedField] ||= combined.length > capturedOutputLimit;
  record[field] = combined.slice(-capturedOutputLimit);
};

const spawnTrackedChrome = (binary, flags, captureStdout = false) => {
  const record = createChildRecord();
  const child = spawn(binary, flags, {
    stdio: ['ignore', captureStdout ? 'pipe' : 'ignore', 'pipe'],
  });
  record.pid = child.pid ?? null;

  child.stderr.on('data', chunk => appendCapturedOutput(record, 'stderr', 'stderr_truncated', chunk));
  child.stdout?.on('data', chunk => appendCapturedOutput(record, 'stdout', 'stdout_truncated', chunk));
  child.on('error', error => {
    record.spawn_error = errorDetails(error);
  });
  child.on('exit', (code, signal) => {
    record.exit_code = code;
    record.exit_signal = signal;
  });

  let resolveClosed;
  const closed = new Promise(resolve => {
    resolveClosed = resolve;
  });
  child.once('close', (code, signal) => {
    record.exit_code = code;
    record.exit_signal = signal;
    record.closed = true;
    resolveClosed();
  });

  return { child, record, closed };
};

const captureChildLimits = async record => {
  if (record.pid === null || record.closed) return;

  record.rlimit_as = await readRlimitAs(`/proc/${record.pid}/limits`);
};

const portIsOpen = port => new Promise(resolve => {
  const socket = createConnection({ host: '127.0.0.1', port });
  let settled = false;
  const finish = isOpen => {
    if (settled) return;
    settled = true;
    socket.destroy();
    resolve(isOpen);
  };

  socket.setTimeout(250);
  socket.once('connect', () => finish(true));
  socket.once('error', () => finish(false));
  socket.once('timeout', () => finish(false));
});

const delay = milliseconds => new Promise(resolve => setTimeout(resolve, milliseconds));

const waitForChild = async (trackedChild, timeout) => {
  await Promise.race([trackedChild.closed, delay(timeout)]);
  if (trackedChild.record.closed) return;

  trackedChild.record.timed_out = true;
  trackedChild.child.kill('SIGTERM');
  await Promise.race([trackedChild.closed, delay(2000)]);

  if (!trackedChild.record.closed) {
    trackedChild.child.kill('SIGKILL');
    await Promise.race([trackedChild.closed, delay(1000)]);
  }
};

const makeChromeFlags = (profile, port) => {
  const flags = [
    `--remote-debugging-port=${port}`,
    `--user-data-dir=${profile}`,
    '--no-first-run',
    '--no-default-browser-check',
    '--disable-dev-shm-usage',
    '--no-sandbox',
    '--disable-gpu',
  ];
  if (!process.env.DISPLAY) flags.push('--headless=new');

  return flags;
};

const libraryDirectory = (process.env.LD_LIBRARY_PATH || '').split(delimiter).find(Boolean) || null;
const isLibraryDirectoryAccessible = async path => {
  if (!path) return null;

  try {
    if (!(await stat(path)).isDirectory()) return false;
    await access(path, constants.R_OK | constants.X_OK);
    return true;
  } catch {
    return false;
  }
};

const nodeRlimitAs = await readRlimitAs('/proc/self/limits');
const report = {
  status: 'failed',
  chrome_executable_accessible: await isExecutableAccessible(process.env.MOVIE_SOURCE_CHROME),
  configured_library_directory_accessible: await isLibraryDirectoryAccessible(libraryDirectory),
  navigation_succeeded: false,
  node_rlimit_as: nodeRlimitAs,
  chrome_pid: null,
  chrome_exit_code: null,
  chrome_exit_signal: null,
  chrome_rlimit_as: null,
  rlimit_as_matches: null,
  cdp_port_ever_available: false,
  launch_exception: null,
  spawn_exception: null,
  browser_logs: browserLogs,
  stderr: '',
  stderr_truncated: false,
  direct_test: null,
};

let browser;
let profile;
let trackedChrome;

try {
  const chromePath = process.env.MOVIE_SOURCE_CHROME || '';
  if (!chromePath) throw new Error('No local Chrome executable is configured.');

  profile = await mkdtemp(join(tmpdir(), 'friends-movie-chrome-diagnostic-'));
  const port = 40000 + Math.floor(Math.random() * 20000);
  trackedChrome = spawnTrackedChrome(chromePath, makeChromeFlags(profile, port));
  report.chrome_pid = trackedChrome.record.pid;
  await captureChildLimits(trackedChrome.record);

  for (let attempt = 0; attempt < 40; attempt++) {
    await captureChildLimits(trackedChrome.record);
    if (await portIsOpen(port)) report.cdp_port_ever_available = true;

    try {
      browser = await chromium.connectOverCDP(`http://127.0.0.1:${port}`, { timeout: 1500 });
      report.cdp_port_ever_available = true;
      browser.on('disconnected', () => addBrowserLog('browser-disconnected', 'Browser disconnected.'));
      break;
    } catch (error) {
      report.launch_exception = errorDetails(error);
      if (trackedChrome.record.closed
        || trackedChrome.record.exit_code !== null
        || trackedChrome.record.exit_signal !== null
        || trackedChrome.record.spawn_error !== null) {
        break;
      }
      await delay(500);
    }
  }

  if (!browser) {
    report.status = 'failed';
  } else {
    const page = await browser.contexts()[0].newPage();
    page.on('console', message => addBrowserLog(`console-${message.type()}`, message.text()));
    page.on('pageerror', error => addBrowserLog('page-error', error.message, error.stack));
    await page.goto('data:text/html,<title>Chromium%20diagnostic</title><p>Playwright%20connected</p>', {
      waitUntil: 'domcontentloaded',
      timeout: 30000,
    });
    report.navigation_succeeded = true;
    report.status = 'passed';
  }
} catch (error) {
  report.launch_exception = errorDetails(error);
} finally {
  if (browser) {
    try {
      await browser.close();
    } catch (error) {
      addBrowserLog('browser-close-error', error.message, error.stack);
      report.status = 'failed';
    }
  }

  if (trackedChrome) {
    await waitForChild(trackedChrome, 2000);
    report.chrome_exit_code = trackedChrome.record.exit_code;
    report.chrome_exit_signal = trackedChrome.record.exit_signal;
    report.chrome_rlimit_as = trackedChrome.record.rlimit_as;
    report.spawn_exception = trackedChrome.record.spawn_error;
    report.stderr = trackedChrome.record.stderr;
    report.stderr_truncated = trackedChrome.record.stderr_truncated;
  }

  if (profile) {
    try {
      await rm(profile, { recursive: true, force: true });
    } catch (error) {
      addBrowserLog('profile-cleanup-error', error.message, error.stack);
    }
  }
}

const runDumpDomTest = async () => {
  const chromePath = process.env.MOVIE_SOURCE_CHROME || '';
  if (!chromePath) return null;

  const test = {
    pid: null,
    exit_code: null,
    exit_signal: null,
    spawn_error: null,
    stdout: '',
    stdout_truncated: false,
    stderr: '',
    stderr_truncated: false,
    rlimit_as: null,
    cdp_port_ever_available: false,
    timed_out: false,
  };
  let testProfile;

  try {
    testProfile = await mkdtemp(join(tmpdir(), 'friends-movie-chrome-dump-dom-'));
    const port = 40000 + Math.floor(Math.random() * 20000);
    const flags = [...makeChromeFlags(testProfile, port), '--dump-dom', 'about:blank'];
    const trackedTest = spawnTrackedChrome(chromePath, flags, true);
    test.pid = trackedTest.record.pid;
    await captureChildLimits(trackedTest.record);

    const deadline = Date.now() + 15000;
    while (!trackedTest.record.closed && Date.now() < deadline) {
      await captureChildLimits(trackedTest.record);
      if (await portIsOpen(port)) test.cdp_port_ever_available = true;
      await Promise.race([trackedTest.closed, delay(100)]);
    }

    if (!trackedTest.record.closed) {
      trackedTest.record.timed_out = true;
      await waitForChild(trackedTest, 0);
    }

    test.exit_code = trackedTest.record.exit_code;
    test.exit_signal = trackedTest.record.exit_signal;
    test.spawn_error = trackedTest.record.spawn_error;
    test.stdout = trackedTest.record.stdout;
    test.stdout_truncated = trackedTest.record.stdout_truncated;
    test.stderr = trackedTest.record.stderr;
    test.stderr_truncated = trackedTest.record.stderr_truncated;
    test.rlimit_as = trackedTest.record.rlimit_as;
    test.cdp_port_ever_available ||= trackedTest.record.cdp_port_ever_available;
    test.timed_out ||= trackedTest.record.timed_out;
  } catch (error) {
    test.spawn_error = errorDetails(error);
  } finally {
    if (testProfile) {
      try {
        await rm(testProfile, { recursive: true, force: true });
      } catch (error) {
        addBrowserLog('dump-dom-profile-cleanup-error', error.message, error.stack);
      }
    }
  }

  return test;
};

report.direct_test = await runDumpDomTest();
const directTestRlimitAs = report.direct_test?.rlimit_as ?? null;
if (report.chrome_rlimit_as === null && directTestRlimitAs !== null) {
  report.chrome_rlimit_as = directTestRlimitAs;
}
report.rlimit_as_matches = report.node_rlimit_as !== null
  && report.chrome_rlimit_as !== null
  ? report.node_rlimit_as.soft === report.chrome_rlimit_as.soft
    && report.node_rlimit_as.hard === report.chrome_rlimit_as.hard
  : null;

console.log(JSON.stringify(report));
if (report.status !== 'passed') process.exitCode = 1;
