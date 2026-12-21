import { chromium } from 'playwright-core';
import { spawn } from 'node:child_process';
import { constants } from 'node:fs';
import { access, mkdtemp, rm, stat } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { delimiter, join } from 'node:path';

const browserLogs = [];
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

const report = {
  status: 'failed',
  chrome_executable_accessible: await isExecutableAccessible(process.env.MOVIE_SOURCE_CHROME),
  configured_library_directory_accessible: await isLibraryDirectoryAccessible(libraryDirectory),
  navigation_succeeded: false,
  launch_exception: null,
  spawn_exception: null,
  browser_logs: browserLogs,
  stderr: '',
};

let browser;
let chrome;
let profile;
let connectionException;

try {
  const chromePath = process.env.MOVIE_SOURCE_CHROME || '';
  if (!chromePath) throw new Error('No local Chrome executable is configured.');

  profile = await mkdtemp(join(tmpdir(), 'friends-movie-chrome-diagnostic-'));
  const port = 40000 + Math.floor(Math.random() * 20000);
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

  chrome = spawn(chromePath, flags, { stdio: ['ignore', 'ignore', 'pipe'] });
  chrome.stderr.on('data', chunk => {
    report.stderr = (report.stderr + chunk.toString()).slice(-12000);
  });
  chrome.on('error', error => {
    report.spawn_exception = errorDetails(error);
  });

  for (let attempt = 0; attempt < 40; attempt++) {
    try {
      browser = await chromium.connectOverCDP(`http://127.0.0.1:${port}`, { timeout: 1500 });
      browser.on('disconnected', () => addBrowserLog('browser-disconnected', 'Browser disconnected.'));
      break;
    } catch (error) {
      connectionException = error;
      if (chrome.exitCode !== null || report.spawn_exception !== null) break;
      await new Promise(resolve => setTimeout(resolve, 500));
    }
  }

  if (!browser) {
    report.launch_exception = errorDetails(connectionException || report.spawn_exception);
    throw new Error('Chromium CDP connection failed.');
  }

  const page = await browser.contexts()[0].newPage();
  page.on('console', message => addBrowserLog(`console-${message.type()}`, message.text()));
  page.on('pageerror', error => addBrowserLog('page-error', error.message, error.stack));
  await page.goto('data:text/html,<title>Chromium%20diagnostic</title><p>Playwright%20connected</p>', {
    waitUntil: 'domcontentloaded',
    timeout: 30000,
  });
  report.navigation_succeeded = true;
  report.status = 'passed';
} catch (error) {
  if (report.launch_exception === null) {
    report.launch_exception = errorDetails(error);
  }
} finally {
  if (browser) {
    try {
      await browser.close();
    } catch (error) {
      addBrowserLog('browser-close-error', error.message, error.stack);
      report.status = 'failed';
    }
  }

  chrome?.kill();
  if (profile) {
    try {
      await rm(profile, { recursive: true, force: true });
    } catch (error) {
      addBrowserLog('profile-cleanup-error', error.message, error.stack);
    }
  }
}

console.log(JSON.stringify(report));
if (report.status !== 'passed') process.exitCode = 1;
