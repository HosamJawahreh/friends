import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
  BrowserInfrastructureError,
  ProviderTimeoutError,
  connectOverCdpWithRetry,
  withIsolatedContext,
} from './movie-source-browser-session.mjs';

test('a transient CDP failure reconnects within the bounded retry count', async () => {
  let attempts = 0;
  const browser = { isConnected: () => true };

  const connected = await connectOverCdpWithRetry(async (endpoint, options) => {
    attempts++;
    assert.equal(endpoint, 'ws://chromium.example/devtools');
    assert.equal(options.timeout, 100);
    if (attempts === 1) throw new Error('temporary CDP handshake timeout');

    return browser;
  }, 'ws://chromium.example/devtools', 100, 2, 0);

  assert.equal(connected, browser);
  assert.equal(attempts, 2);
});

test('separate browser contexts are closed and removed from the active registry', async () => {
  const contexts = [];
  const browser = {
    async newContext() {
      const context = {
        closed: false,
        async close() {
          this.closed = true;
        },
      };
      contexts.push(context);

      return context;
    },
  };
  const activeContexts = new Set();
  let concurrentContexts = 0;
  let maximumConcurrentContexts = 0;

  await Promise.all(Array.from({ length: 2 }, () => withIsolatedContext(
    browser,
    100,
    100,
    async () => {
      concurrentContexts++;
      maximumConcurrentContexts = Math.max(maximumConcurrentContexts, concurrentContexts);
      await new Promise(resolve => setTimeout(resolve, 5));
      concurrentContexts--;
    },
    activeContexts,
  )));

  assert.equal(maximumConcurrentContexts, 2);
  assert.equal(contexts.length, 2);
  assert.ok(contexts.every(context => context.closed));
  assert.equal(activeContexts.size, 0);
});

test('a provider timeout closes its context and remains distinct from infrastructure errors', async () => {
  let contextClosed = false;
  const browser = {
    async newContext() {
      return {
        async close() {
          contextClosed = true;
        },
      };
    },
  };

  await assert.rejects(
    withIsolatedContext(browser, 100, 5, () => new Promise(() => {})),
    ProviderTimeoutError,
  );
  assert.equal(contextClosed, true);

  const nextProviderResult = await withIsolatedContext(
    {
      async newContext() {
        return { async close() {} };
      },
    },
    100,
    100,
    async () => 'verified result',
  );
  assert.equal(nextProviderResult, 'verified result');

  await assert.rejects(
    withIsolatedContext({ async newContext() { throw new Error('CDP disconnected'); } }, 100, 5, async () => {}),
    BrowserInfrastructureError,
  );
});
