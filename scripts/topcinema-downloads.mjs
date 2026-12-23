import { topCinemaHosts } from './movie-source-sites.mjs';
import { installMoviePageAdBlocking } from './movie-source-adblock.mjs';

export async function resolveTopCinemaDownloads(context, movieUrl) {
  let requestedMovieUrl;
  try {
    requestedMovieUrl = new URL(movieUrl);
  } catch {
    throw new Error('Movie page URL is invalid.');
  }
  if (requestedMovieUrl.protocol !== 'https:' || !topCinemaHosts.includes(requestedMovieUrl.hostname)
      || requestedMovieUrl.username || requestedMovieUrl.password) {
    throw new Error('Movie page URL is invalid.');
  }

  const page = await context.newPage();
  try {
    await installMoviePageAdBlocking(page);
    const response = await page.goto(movieUrl, { waitUntil: 'commit', timeout: 15000 });
    if (!response?.ok() || !topCinemaHosts.includes(new URL(page.url()).hostname)) {
      throw new Error('TopCinema movie page is unavailable.');
    }
    await page.locator('a.download[href]').first().waitFor({ state: 'attached', timeout: 8000 });
    const downloadPageUrl = await page.locator('a.download[href]').first().getAttribute('href');
    if (!downloadPageUrl) throw new Error('TopCinema did not list a download page.');
    const absoluteDownloadPageUrl = new URL(downloadPageUrl, page.url()).href;
    if (!topCinemaHosts.includes(new URL(absoluteDownloadPageUrl).hostname)) {
      throw new Error('TopCinema download page host is invalid.');
    }
    const downloadResponse = await page.goto(absoluteDownloadPageUrl, { waitUntil: 'commit', timeout: 15000 });
    if (!downloadResponse?.ok() || !topCinemaHosts.includes(new URL(page.url()).hostname)) {
      throw new Error('TopCinema download page is unavailable.');
    }
    const servers = await page.locator('a[href]').evaluateAll(anchors => anchors
      .map(anchor => ({
        label: anchor.innerText.replace(/\s+/g, ' ').trim(),
        href: anchor.href,
      }))
      .filter(item => new URL(item.href).hostname === 'down.vidtube.one' && /\/d\//.test(new URL(item.href).pathname)));
    const results = [];
    for (const server of servers) {
      const serverPage = await context.newPage();
      try {
        await installMoviePageAdBlocking(serverPage);
        const serverResponse = await serverPage.goto(server.href, { waitUntil: 'commit', timeout: 15000 });
        if (!serverResponse?.ok() || new URL(serverPage.url()).hostname !== 'down.vidtube.one') continue;
        const serverLinks = await serverPage.locator('a[href]').evaluateAll(anchors => anchors
          .map(anchor => ({ label: anchor.innerText.replace(/\s+/g, ' ').trim(), url: anchor.href })));
        const direct = serverLinks.filter(item => /\.cdn-video\.xyz$/i.test(new URL(item.url).hostname));
        const qualities = serverLinks.filter(item => new URL(item.url).hostname === 'down.vidtube.one'
          && /^\/d\/[^/]+$/.test(new URL(item.url).pathname) && !/\.html$/i.test(new URL(item.url).pathname));
        for (const quality of qualities) {
          const qualityResponse = await serverPage.goto(quality.url, { waitUntil: 'commit', timeout: 15000 });
          if (!qualityResponse?.ok() || new URL(serverPage.url()).hostname !== 'down.vidtube.one') continue;
          const links = await serverPage.locator('a[href]').evaluateAll(anchors => anchors
            .map(anchor => ({ label: anchor.innerText.replace(/\s+/g, ' ').trim(), url: anchor.href })));
          direct.push(...links.filter(item => /\.cdn-video\.xyz$/i.test(new URL(item.url).hostname)).map(item => ({ ...item, label: quality.label })));
        }
        for (const variant of direct) {
          let directUrl;
          try {
            directUrl = new URL(variant.url);
          } catch {
            continue;
          }
          if (directUrl.protocol === 'https:' && directUrl.hostname.endsWith('.cdn-video.xyz')
              && !directUrl.username && !directUrl.password) {
            results.push({ ...variant, quality: variant.label && variant.label !== 'Direct Download Link' ? variant.label : server.label, referer: server.href });
          }
        }
      } finally {
        await serverPage.close().catch(() => {});
      }
    }
    if (results.length === 0) throw new Error('TopCinema download servers returned no direct MP4 files.');
    const resolution = value => Number(String(value).match(/(?:^|\D)(\d{3,4})\s*p\b/i)?.[1] || 0);
    return results.sort((left, right) => Number(resolution(right.quality) === 720) - Number(resolution(left.quality) === 720)
      || resolution(right.quality) - resolution(left.quality));
  } finally {
    await page.close().catch(() => {});
  }
}
