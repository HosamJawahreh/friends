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
  const deadline = new Promise((resolve, reject) => {
    timer = setTimeout(() => reject(timeoutError()), timeoutMs);
  });

  try {
    return await Promise.race([task, deadline]);
  } finally {
    clearTimeout(timer);
  }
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
  let context;

  try {
    context = await withTimeout(
      () => contextCreation,
      contextTimeoutMs,
      () => new BrowserInfrastructureError('Browser context creation timed out.'),
    );
  } catch (error) {
    contextCreation.then(createdContext => createdContext.close().catch(() => {}), () => {});
    if (error instanceof BrowserInfrastructureError) {
      throw error;
    }

    throw new BrowserInfrastructureError('Browser context creation failed.', { cause: error });
  }

  activeContexts?.add(context);
  try {
    return await withTimeout(
      () => operation(context),
      operationTimeoutMs,
      () => new ProviderTimeoutError(`${operationName} timed out.`),
    );
  } finally {
    await context.close().catch(() => {});
    activeContexts?.delete(context);
  }
}

export function isBrowserInfrastructureError(error) {
  return error instanceof BrowserInfrastructureError
    || /browser.*(?:disconnected|closed)|connection.*closed|target.*closed|protocol error/i.test(String(error?.message ?? ''));
}
