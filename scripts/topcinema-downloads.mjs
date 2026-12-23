import { authorizedMediaHosts, topCinemaDownloadHosts, topCinemaHosts } from './movie-source-sites.mjs';
import { installMoviePageAdBlocking } from './movie-source-adblock.mjs';

const mediaWaitMs = () => Math.max(0, Number(process.env.MOVIE_SOURCE_MEDIA_RESPONSE_TIMEOUT_MS || 8000));

function matchesHost(hostname, allowedHosts) {
  return allowedHosts.some(host => hostname === host || hostname.endsWith(`.${host}`));
}

function secureUrl(value) {
  try {
    const url = new URL(value);
    return url.protocol === 'https:' && !url.username && !url.password ? url : null;
  } catch {
    return null;
  }
}

function qualityRank(value) {
  const match = String(value).match(/(?:^|\D)(\d{3,4})\s*p\b/i)
    || String(value).match(/(?:^|\D)(\d{3,4})\s*(?:HD|FHD|UHD)\b/i);

  return match ? Number(match[1]) : 0;
}

function qualityLabel(value) {
  const rank = qualityRank(value);

  return rank > 0 ? `${rank}p` : 'Quality not stated';
}

export function extractTopCinemaServerOptions(anchors, configuredMediaHosts = authorizedMediaHosts()) {
  const serverHosts = [...topCinemaDownloadHosts, ...configuredMediaHosts];
  const options = [];

  for (const anchor of anchors) {
    const url = secureUrl(anchor.href);
    if (!url || !matchesHost(url.hostname, serverHosts)) {
      continue;
    }

    const label = String(anchor.label || '').replace(/\s+/g, ' ').trim();
    options.push({ href: url.href, label, host: url.hostname, quality: qualityLabel(label) });
  }

  return options.sort((left, right) => {
    const leftRank = qualityRank(left.quality);
    const rightRank = qualityRank(right.quality);

    return Number(rightRank === 720) - Number(leftRank === 720) || rightRank - leftRank;
  });
}

async function responseAsMedia(response, configuredMediaHosts) {
  if (!response) {
    return null;
  }

  const url = secureUrl(response.url());
  if (!url || !matchesHost(url.hostname, configuredMediaHosts) || ![200, 206].includes(response.status())) {
    return null;
  }

  const headers = await response.headers();
  const contentType = String(headers['content-type'] || '').split(';', 1)[0].trim().toLowerCase();
  const contentDisposition = String(headers['content-disposition'] || '').toLowerCase();
  const contentLength = Number(headers['content-length'] || 0);
  const isVideo = contentType.startsWith('video/');
  const isLargeAttachment = contentType === 'application/octet-stream'
    && contentDisposition.includes('attachment') && contentLength >= 10_000_000;

  if (!isVideo && !isLargeAttachment) {
    return null;
  }

  return { url: url.href, headers, contentType, contentLength };
}

async function readLinks(page) {
  return page.locator('a[href]').evaluateAll(anchors => anchors.map(anchor => ({
    label: anchor.innerText.replace(/\s+/g, ' ').trim(),
    href: anchor.href,
  })));
}

async function mediaVariant(context, page, response, server, movieUrl, userAgent) {
  const media = await responseAsMedia(response, authorizedMediaHosts());
  if (!media) {
    return null;
  }

  const cookies = await context.cookies(media.url);
  const serverLabel = server.label || server.host;

  return {
    label: serverLabel,
    quality: server.quality,
    server: server.host,
    url: media.url,
    referer: server.href || movieUrl,
    content_type: media.contentType,
    content_length: media.contentLength,
    accept_ranges: media.headers['accept-ranges'] || '',
    user_agent: userAgent,
    cookie: cookies.map(cookie => `${cookie.name}=${cookie.value}`).join('; '),
    cookie_host: new URL(media.url).hostname,
  };
}

async function resolveServerOption(context, server, movieUrl, userAgent) {
  const page = await context.newPage();
  const mediaHosts = authorizedMediaHosts();
  const navigationHosts = [...topCinemaHosts, ...topCinemaDownloadHosts, ...mediaHosts];
  let activeServer = server;
  let resolveObservedMedia;
  const observedMedia = new Promise(resolve => {
    resolveObservedMedia = resolve;
  });

  page.on('response', response => {
    void responseAsMedia(response, mediaHosts).then(media => {
      if (media) {
        resolveObservedMedia({ response, media });
      }
    }).catch(() => {});
  });
  page.on('download', download => {
    void download.cancel().catch(() => {});
  });

  try {
    await installMoviePageAdBlocking(page, navigationHosts);
    const serverResponse = await page.goto(server.href, { waitUntil: 'commit', timeout: 15000 }).catch(() => null);
    const directVariant = await mediaVariant(context, page, serverResponse, server, movieUrl, userAgent);
    if (directVariant) {
      return directVariant;
    }

    const serverUrl = secureUrl(page.url());
    if (!serverUrl || !matchesHost(serverUrl.hostname, navigationHosts)) {
      return null;
    }

    if (server.host === 'down.vidtube.one') {
      const links = await readLinks(page);
      const directLinks = links.filter(link => {
        const url = secureUrl(link.href);
        return url && matchesHost(url.hostname, mediaHosts);
      });
      const qualityLinks = links.filter(link => {
        const url = secureUrl(link.href);
        return url?.hostname === 'down.vidtube.one' && /^\/d\/[^/]+$/.test(url.pathname);
      }).sort((left, right) => qualityRank(right.label) - qualityRank(left.label));

      for (const link of directLinks) {
        const response = await page.goto(link.href, { waitUntil: 'commit', timeout: 12000 }).catch(() => null);
        const variant = await mediaVariant(context, page, response, server, movieUrl, userAgent);
        if (variant) {
          return variant;
        }
      }

      for (const link of qualityLinks) {
        activeServer = { ...server, quality: qualityLabel(link.label), label: link.label };
        const qualityResponse = await page.goto(link.href, { waitUntil: 'commit', timeout: 12000 }).catch(() => null);
        const qualityVariant = await mediaVariant(context, page, qualityResponse, activeServer, movieUrl, userAgent);
        if (qualityVariant) {
          return qualityVariant;
        }

        for (const directLink of await readLinks(page)) {
          const url = secureUrl(directLink.href);
          if (!url || !matchesHost(url.hostname, mediaHosts)) {
            continue;
          }

          const response = await page.goto(url.href, { waitUntil: 'commit', timeout: 12000 }).catch(() => null);
          const variant = await mediaVariant(context, page, response, activeServer, movieUrl, userAgent);
          if (variant) {
            return variant;
          }
        }
      }

      return null;
    }

    if (server.host === 'updown.cam' || server.host.endsWith('.updown.cam')) {
      const freeDownload = page.locator('input[name="method_free"]');
      if (await freeDownload.count().catch(() => 0) > 0) {
        await freeDownload.click({ timeout: 5000 }).catch(() => {});
      }
    }

    for (const link of await readLinks(page)) {
      const url = secureUrl(link.href);
      if (!url || !matchesHost(url.hostname, navigationHosts) || !/download|تحميل/i.test(link.label)) {
        continue;
      }

      const response = await page.goto(url.href, { waitUntil: 'commit', timeout: 12000 }).catch(() => null);
      const variant = await mediaVariant(context, page, response, server, movieUrl, userAgent);
      if (variant) {
        return variant;
      }
    }

    let timeout;
    const observed = await Promise.race([
      observedMedia,
      new Promise(resolve => {
        timeout = setTimeout(() => resolve(null), mediaWaitMs());
      }),
    ]);
    clearTimeout(timeout);
    if (!observed) {
      return null;
    }

    return {
      label: activeServer.label || activeServer.host,
      quality: activeServer.quality,
      server: activeServer.host,
      url: observed.media.url,
      referer: server.href || movieUrl,
      content_type: observed.media.contentType,
      content_length: observed.media.contentLength,
      accept_ranges: observed.media.headers['accept-ranges'] || '',
      user_agent: userAgent,
      cookie: (await context.cookies(observed.media.url)).map(cookie => `${cookie.name}=${cookie.value}`).join('; '),
      cookie_host: new URL(observed.media.url).hostname,
    };
  } finally {
    await page.close().catch(() => {});
  }
}

export async function resolveTopCinemaDownloads(context, movieUrl) {
  const requestedMovieUrl = secureUrl(movieUrl);
  if (!requestedMovieUrl || !topCinemaHosts.includes(requestedMovieUrl.hostname)) {
    throw new Error('Movie page URL is invalid.');
  }

  const page = await context.newPage();
  try {
    await installMoviePageAdBlocking(page, topCinemaHosts);
    const response = await page.goto(movieUrl, { waitUntil: 'commit', timeout: 15000 });
    if (!response?.ok() || !topCinemaHosts.includes(new URL(page.url()).hostname)) {
      throw new Error('TopCinema movie page is unavailable.');
    }

    await page.locator('a.download[href]').first().waitFor({ state: 'attached', timeout: 8000 });
    const downloadPageUrl = await page.locator('a.download[href]').first().getAttribute('href');
    if (!downloadPageUrl) {
      throw new Error('TopCinema did not list a download page.');
    }

    const absoluteDownloadPageUrl = new URL(downloadPageUrl, page.url());
    if (absoluteDownloadPageUrl.protocol !== 'https:' || !topCinemaHosts.includes(absoluteDownloadPageUrl.hostname)) {
      throw new Error('TopCinema download page host is invalid.');
    }

    const downloadResponse = await page.goto(absoluteDownloadPageUrl.href, { waitUntil: 'commit', timeout: 15000 });
    if (!downloadResponse?.ok() || !topCinemaHosts.includes(new URL(page.url()).hostname)) {
      throw new Error('TopCinema download page is unavailable.');
    }

    const servers = extractTopCinemaServerOptions(await readLinks(page));
    if (servers.length === 0) {
      throw new Error('TopCinema did not list a supported download server.');
    }

    const userAgent = await page.evaluate(() => navigator.userAgent);
    for (const server of servers) {
      const variant = await resolveServerOption(context, server, movieUrl, userAgent);
      if (variant) {
        return [variant];
      }
    }

    throw new Error('TopCinema listed download servers, but none returned a validated media response.');
  } finally {
    await page.close().catch(() => {});
  }
}
