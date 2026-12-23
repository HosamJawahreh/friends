import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
  BrowserInfrastructureError,
  ProviderTimeoutError,
  closeActiveContexts,
  connectOverCdpWithRetry,
  disconnectFromCdp,
  waitForAutomaticChallenge,
  withDefaultContext,
  withIsolatedContext,
} from './movie-source-browser-session.mjs';

test('worker disconnect closes only its CDP client connection and leaves the shared browser open', () => {
  let clientConnectionClosed = false;
  let sharedBrowserClosed = false;
  const browser = {
    close() { sharedBrowserClosed = true; },
    _connection: { close() { clientConnectionClosed = true; } },
  };

  assert.equal(disconnectFromCdp(browser), true);
  assert.equal(clientConnectionClosed, true);
  assert.equal(sharedBrowserClosed, false);
});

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

test('worker shutdown closes active contexts and closes a context created after shutdown began', async () => {
  let resolveContext;
  let contextClosed = false;
  const contextCreation = new Promise(resolve => { resolveContext = resolve; });
  const activeContexts = new Set();
  const operation = withIsolatedContext({ newContext: () => contextCreation }, 1000, 1000, async () => {
    assert.fail('a context resolved after shutdown must not start provider work');
  }, activeContexts);

  const cleanup = closeActiveContexts(activeContexts);
  resolveContext({ async close() { contextClosed = true; } });

  await assert.rejects(operation, BrowserInfrastructureError);
  await cleanup;
  assert.equal(contextClosed, true);
  assert.equal(activeContexts.size, 0);
});

test('a stalled context close is shared and bounded so worker shutdown can disconnect from CDP', async () => {
  let closeCalls = 0;
  const activeContexts = new Set();
  const result = await withIsolatedContext({
    async newContext() {
      return { close() { closeCalls++; return new Promise(() => {}); } };
    },
  }, 100, 100, async () => 'result', activeContexts);

  assert.equal(result, 'result');
  assert.equal(closeCalls, 1);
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

test('default CDP context preserves existing pages and closes only worker pages', async () => {
  const existingPage = { closed: false };
  const createdPages = [];
  const context = {
    pages: () => [existingPage, ...createdPages],
    async newPage() {
      const page = {
        closed: false,
        async close() { this.closed = true; },
      };
      createdPages.push(page);

      return page;
    },
    async close() { throw new Error('Default context must remain open'); },
  };
  const browser = { contexts: () => [context] };
  const activeContexts = new Set();

  const result = await withDefaultContext(browser, 100, 100, async scopedContext => {
    assert.equal(scopedContext.pages()[0], existingPage);
    await scopedContext.newPage();

    return 'completed';
  }, activeContexts);

  assert.equal(result, 'completed');
  assert.equal(existingPage.closed, false);
  assert.equal(createdPages[0].closed, true);
  assert.equal(activeContexts.size, 0);
});

test('default CDP context closes worker pages after a provider timeout', async () => {
  let workerPageClosed = false;
  const context = {
    async newPage() {
      return { async close() { workerPageClosed = true; } };
    },
    async close() { throw new Error('Default context must remain open'); },
  };

  await assert.rejects(
    withDefaultContext({ contexts: () => [context] }, 100, 5, async scopedContext => {
      await scopedContext.newPage();
      await new Promise(() => {});
    }),
    ProviderTimeoutError,
  );

  assert.equal(workerPageClosed, true);
});

test('missing default CDP context falls back to an isolated context', async () => {
  let isolatedContextClosed = false;
  const browser = {
    contexts: () => [],
    async newContext() {
      return { async close() { isolatedContextClosed = true; } };
    },
  };

  const result = await withDefaultContext(browser, 100, 100, async () => 'searched');

  assert.equal(result, 'searched');
  assert.equal(isolatedContextClosed, true);
});

test('automatic provider verification may finish without challenge interaction', async () => {
  let title = 'Just a moment...';
  const page = {
    title: async () => title,
    async waitForFunction(callback, argument, options) {
      assert.equal(options.timeout, 20000);
      title = 'Joker 2019 search results';
    },
  };

  assert.equal(await waitForAutomaticChallenge(page, 20000), true);
});

test('a persistent verification page remains blocked after the wait deadline', async () => {
  const page = {
    title: async () => 'Just a moment...',
    waitForFunction: async () => { throw new Error('Timeout exceeded'); },
  };

  assert.equal(await waitForAutomaticChallenge(page, 1000), false);
});
