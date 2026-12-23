export class BrowserInfrastructureError extends Error {
  constructor(message, options = {}) {
    super(message, options);
    this.name = 'BrowserInfrastructureError';
  }
}

export class ProviderTimeoutError extends Error {
  constructor(message) {
    super(message);
    this.name = 'ProviderTimeoutError';
  }
}

const contextClosePromises = new WeakMap();

function closeContext(context) {
  let closePromise = contextClosePromises.get(context);
  if (!closePromise) {
    closePromise = Promise.resolve().then(() => context.close());
    closePromise.catch(() => {});
    contextClosePromises.set(context, closePromise);
  }

  return closePromise;
}

async function closeContextWithin(context, timeoutMs) {
  await withTimeout(
    () => closeContext(context),
    timeoutMs,
    () => new BrowserInfrastructureError('Browser context cleanup timed out.'),
  );
}

export function disconnectFromCdp(browser) {
  const connection = browser?._connection;
  if (typeof connection?.close !== 'function') {
    return false;
  }

  connection.close();
  return true;
}

export async function closeActiveContexts(activeContexts, timeoutMs = 5000) {
  activeContexts.closing = true;
  const contexts = [...activeContexts];
  activeContexts.clear();

  await Promise.allSettled(contexts.map(async contextOrCreation => {
    if (contextOrCreation && typeof contextOrCreation.then === 'function') {
      try {
        const createdContext = await withTimeout(
          () => contextOrCreation,
          timeoutMs,
          () => new BrowserInfrastructureError('Pending browser context cleanup timed out.'),
        );
        await closeContextWithin(createdContext, timeoutMs).catch(() => {});
      } catch {
        contextOrCreation.then(createdContext => closeContextWithin(createdContext, timeoutMs).catch(() => {}), () => {});
      }

      return;
    }

    await closeContextWithin(contextOrCreation, timeoutMs);
  }));
}

export async function connectOverCdpWithRetry(connect, endpoint, timeoutMs, attempts = 2, baseDelayMs = 250) {
  let lastError;

  for (let attempt = 1; attempt <= attempts; attempt++) {
    try {
      return await connect(endpoint, { timeout: timeoutMs });
    } catch (error) {
      lastError = error;
      if (attempt < attempts) {
        await new Promise(resolve => setTimeout(resolve, baseDelayMs * (2 ** (attempt - 1))));
      }
    }
  }

  throw new BrowserInfrastructureError('CDP connection failed after bounded retries.', { cause: lastError });
}

export async function withTimeout(operation, timeoutMs, timeoutError) {
  let timer;
  const task = Promise.resolve().then(operation);
  task.catch(() => {});
  const deadline = new Promise((resolve, reject) => {
    timer = setTimeout(() => reject(timeoutError()), timeoutMs);
  });

  try {
    return await Promise.race([task, deadline]);
  } finally {
    clearTimeout(timer);
  }
}

export async function waitForAutomaticChallenge(page, timeoutMs) {
  const challengeTitle = /just a moment|attention required|cloudflare|verify you are human/i;
  if (!challengeTitle.test(await page.title().catch(() => ''))) {
    return false;
  }

  try {
    await page.waitForFunction(
      () => !/just a moment|attention required|cloudflare|verify you are human/i.test(document.title)
        && document.readyState !== 'loading',
      null,
      { timeout: timeoutMs, polling: 250 },
    );
  } catch {
    return false;
  }

  return !challengeTitle.test(await page.title().catch(() => ''));
}

export async function withIsolatedContext(
  browser,
  contextTimeoutMs,
  operationTimeoutMs,
  operation,
  activeContexts = null,
  operationName = 'Provider search',
) {
  const contextCreation = browser.newContext();
  const cleanupTimeoutMs = Math.min(5000, Math.max(100, contextTimeoutMs));
  let context;
  activeContexts?.add(contextCreation);

  try {
    context = await withTimeout(
      () => contextCreation,
      contextTimeoutMs,
      () => new BrowserInfrastructureError('Browser context creation timed out.'),
    );
  } catch (error) {
    contextCreation.then(createdContext => {
      activeContexts?.delete(contextCreation);
      return closeContextWithin(createdContext, cleanupTimeoutMs).catch(() => {});
    }, () => {
      activeContexts?.delete(contextCreation);
    });
    if (error instanceof BrowserInfrastructureError) {
      throw error;
    }

    throw new BrowserInfrastructureError('Browser context creation failed.', { cause: error });
  }

  activeContexts?.delete(contextCreation);
  if (activeContexts?.closing) {
    await closeContextWithin(context, cleanupTimeoutMs).catch(() => {});
    throw new BrowserInfrastructureError('Browser context creation completed during worker shutdown.');
  }
  activeContexts?.add(context);
  try {
    return await withTimeout(
      () => operation(context),
      operationTimeoutMs,
      () => new ProviderTimeoutError(`${operationName} timed out.`),
    );
  } finally {
    await closeContextWithin(context, cleanupTimeoutMs).catch(() => {});
    activeContexts?.delete(context);
  }
}

export async function withDefaultContext(
  browser,
  contextTimeoutMs,
  operationTimeoutMs,
  operation,
  activeContexts = null,
  operationName = 'Provider search',
) {
  const context = browser.contexts()[0];
  if (!context) {
    return withIsolatedContext(browser, contextTimeoutMs, operationTimeoutMs, operation, activeContexts, operationName);
  }

  const pages = new Set();
  let closed = false;
  const lease = {
    async close() {
      closed = true;
      await Promise.all([...pages].map(page => page.close().catch(() => {})));
      pages.clear();
    },
  };
  const scopedContext = new Proxy(context, {
    get(target, property) {
      if (property === 'newPage') {
        return async (...arguments_) => {
          if (closed) throw new BrowserInfrastructureError('Browser page operation has ended.');
          const page = await target.newPage(...arguments_);
          if (closed) {
            await page.close().catch(() => {});
            throw new BrowserInfrastructureError('Browser page operation has ended.');
          }
          pages.add(page);

          return page;
        };
      }

      const value = Reflect.get(target, property, target);
      return typeof value === 'function' ? value.bind(target) : value;
    },
  });

  activeContexts?.add(lease);
  try {
    return await withTimeout(
      () => operation(scopedContext),
      operationTimeoutMs,
      () => new ProviderTimeoutError(`${operationName} timed out.`),
    );
  } finally {
    await lease.close();
    activeContexts?.delete(lease);
  }
}

export function isBrowserInfrastructureError(error) {
  return error instanceof BrowserInfrastructureError
    || /browser.*(?:disconnected|closed)|connection.*closed|target.*closed|protocol error/i.test(String(error?.message ?? ''));
}
