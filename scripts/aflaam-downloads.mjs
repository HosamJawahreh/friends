import { authorizedMediaHosts, aflaamHosts } from './movie-source-sites.mjs';
import { installMoviePageAdBlocking } from './movie-source-adblock.mjs';

const qualityRank = value => Number(String(value).match(/(?:^|\D)(\d{3,4})\s*p\b/iu)?.[1] || 0);

export function orderAflaamQualities(options) {
  return [...options].sort((left, right) => Number(qualityRank(right.quality) === 720) - Number(qualityRank(left.quality) === 720)
    || qualityRank(right.quality) - qualityRank(left.quality));
}

export function extractAflaamDownloadOptions(anchors) {
  const uniqueOptions = new Map();
  for (const anchor of anchors) {
    let url;
    try {
      url = new URL(anchor.url);
    } catch {
      continue;
    }

    if (url.protocol !== 'https:' || !aflaamHosts.includes(url.hostname)
      || !/^\/download\/\d+\/\d+\/[a-z0-9-]+\/?$/iu.test(url.pathname)) {
      continue;
    }

    const quality = String(anchor.quality || '').match(/(?:^|\D)(\d{3,4})\s*p\b/iu)?.[1];
    if (!quality) {
      continue;
    }

    uniqueOptions.set(url.href, {
      url: url.href,
      quality: `${quality}p`,
      label: String(anchor.label || '').replace(/\s+/gu, ' ').trim(),
    });
  }

  return orderAflaamQualities([...uniqueOptions.values()]);
}

function isAuthorizedMediaUrl(value) {
  try {
    const url = new URL(value);
    return url.protocol === 'https:' && url.port === '' && !url.username && !url.password
      && authorizedMediaHosts().some(host => url.hostname === host || url.hostname.endsWith(`.${host}`));
  } catch {
    return false;
  }
}

function rangeResponseDetails(response) {
  if (!response) {
    return { accepted: false, host: 'unknown', status: 0, contentType: 'unknown', reason: 'missing_response' };
  }

  let host = 'unknown';
  try {
    host = new URL(response.url()).hostname;
  } catch {
    return { accepted: false, host, status: response.status(), contentType: 'unknown', reason: 'invalid_response_url' };
  }
  const status = response.status();
  if (!isAuthorizedMediaUrl(response.url())) {
    return { accepted: false, host, status, contentType: 'unknown', reason: 'unauthorized_host' };
  }
  if (status !== 206) {
    return { accepted: false, host, status, contentType: 'unknown', reason: 'range_status_not_206' };
  }

  const headers = response.headers();
  const contentRange = String(headers['content-range'] || '');
  const match = contentRange.match(/^bytes 0-0\/(\d+)$/iu);
  const contentType = String(headers['content-type'] || '').split(';', 1)[0].trim().toLowerCase();
  if (!match) {
    return { accepted: false, host, status, contentType: contentType || 'unknown', reason: 'invalid_content_range' };
  }
  if (!contentType.startsWith('video/') && contentType !== 'application/octet-stream') {
    return { accepted: false, host, status, contentType: contentType || 'unknown', reason: 'unsupported_content_type' };
  }

  return {
    accepted: true,
    url: response.url(),
    host,
    status,
    headers,
    contentType,
    contentLength: Number(match[1]),
  };
}

function downloadFilename(contentDisposition, fallbackUrl) {
  const extended = String(contentDisposition || '').match(/filename\*\s*=\s*UTF-8''([^;]+)/iu)?.[1];
  if (extended) {
    try {
      return decodeURIComponent(extended.trim().replace(/^"|"$/gu, ''));
    } catch {
      // Use the regular filename or URL path when the encoded filename is malformed.
    }
  }

  const standard = String(contentDisposition || '').match(/filename\s*=\s*(?:"([^"]+)"|([^;]+))/iu);
  const filename = standard?.[1] || standard?.[2]?.trim();
  if (filename) {
    return filename;
  }

  return new URL(fallbackUrl).pathname.split('/').filter(Boolean).at(-1) || 'movie-download';
}

export async function resolveAflaamDownloads(context, movieUrl, preferredQuality = '720p') {
  let source;
  try {
    source = new URL(movieUrl);
  } catch {
    throw new Error('Aflaam movie page URL is invalid.');
  }
  if (source.protocol !== 'https:' || !aflaamHosts.includes(source.hostname)
    || source.username || source.password || !/^\/movie\/\d+\/[a-z0-9-]+\/?$/iu.test(source.pathname)) {
    throw new Error('Aflaam movie page URL is invalid.');
  }

  const detailPage = await context.newPage();
  const mediaHosts = authorizedMediaHosts();
  const responseDiagnostics = [];
  try {
    await installMoviePageAdBlocking(detailPage, [...aflaamHosts]);
    const detailResponse = await detailPage.goto(source.href, { waitUntil: 'domcontentloaded', timeout: 20000 });
    if (!detailResponse?.ok() || !aflaamHosts.includes(new URL(detailPage.url()).hostname)) {
      throw new Error('Aflaam movie page is unavailable or redirected.');
    }

    const rawOptions = await detailPage.locator('a.link-download[href]').evaluateAll(anchors => anchors.map(anchor => ({
      url: anchor.href,
      label: anchor.innerText.replace(/\s+/g, ' ').trim(),
      quality: anchor.closest('.qualities')?.innerText.replace(/\s+/g, ' ').trim() || '',
    })));
    const options = extractAflaamDownloadOptions(rawOptions);
    options.sort((left, right) => Number(right.quality === preferredQuality) - Number(left.quality === preferredQuality)
      || Number(right.quality === '720p') - Number(left.quality === '720p')
      || Number(right.quality.replace('p', '')) - Number(left.quality.replace('p', '')));
    if (options.length === 0) {
      throw new Error('Aflaam did not list a supported download quality.');
    }

    for (const option of options) {
      const pageResponse = await detailPage.goto(option.url, { waitUntil: 'domcontentloaded', timeout: 20000 }).catch(() => null);
      if (!pageResponse?.ok() || !aflaamHosts.includes(new URL(detailPage.url()).hostname)) {
        continue;
      }

      const mediaLinks = await detailPage.locator('a.link.download[href]').evaluateAll(anchors => anchors.map(anchor => ({
        url: anchor.href,
        label: anchor.getAttribute('download') || anchor.innerText.replace(/\s+/g, ' ').trim(),
      })));

      for (const mediaLink of mediaLinks) {
        if (!isAuthorizedMediaUrl(mediaLink.url)) {
          continue;
        }

        const probePage = await context.newPage();
        const responses = [];
        try {
          await installMoviePageAdBlocking(probePage, [...aflaamHosts, ...mediaHosts]);
          probePage.on('response', response => {
            responses.push(response);
          });
          probePage.on('download', download => {
            void download.cancel().catch(() => {});
          });
          await probePage.setExtraHTTPHeaders({
            Range: 'bytes=0-0',
            Referer: detailPage.url(),
          });
          const userAgent = await probePage.evaluate(() => navigator.userAgent);
          await probePage.goto(mediaLink.url, { waitUntil: 'commit', timeout: 20000 }).catch(() => null);
          let rangeDetails = null;
          for (const response of responses.reverse()) {
            const candidate = rangeResponseDetails(response);
            if (!candidate.accepted) {
              responseDiagnostics.push({
                quality: option.quality,
                host: candidate.host,
                status: candidate.status,
                content_type: candidate.contentType,
                reason: candidate.reason,
              });
              continue;
            }
            rangeDetails = candidate;
            break;
          }
          if (!rangeDetails || rangeDetails.contentLength <= 0) {
            continue;
          }

          const cookies = await context.cookies(rangeDetails.url);
          const disposition = rangeDetails.headers['content-disposition'] || '';
          return [{
            url: rangeDetails.url,
            quality: option.quality,
            server: new URL(rangeDetails.url).hostname,
            label: downloadFilename(disposition, rangeDetails.url),
            filename: downloadFilename(disposition, rangeDetails.url),
            content_type: rangeDetails.contentType,
            content_length: rangeDetails.contentLength,
            accept_ranges: rangeDetails.headers['accept-ranges'] || '',
            supports_range: true,
            referer: detailPage.url(),
            user_agent: userAgent,
            cookie: cookies.map(cookie => `${cookie.name}=${cookie.value}`).join('; '),
            cookie_host: new URL(rangeDetails.url).hostname,
          }];
        } finally {
          await probePage.close().catch(() => {});
        }
      }
    }

    const diagnostic = responseDiagnostics.slice(-6).map(item =>
      `${item.quality}:${item.host}:HTTP_${item.status}:${item.content_type}:${item.reason}`,
    ).join('; ');
    throw new Error(`Aflaam listed download qualities, but no authorized media host returned a valid Range response${diagnostic ? ` (${diagnostic})` : ''}.`);
  } finally {
    await detailPage.close().catch(() => {});
  }
}
