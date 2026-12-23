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
    const response = await page.goto(movieUrl, { waitUntil: 'domcontentloaded', timeout: 15000 });
    if (!response?.ok() || !topCinemaHosts.includes(new URL(page.url()).hostname)) {
      throw new Error('TopCinema movie page is unavailable.');
    }
    const downloadPageUrl = await page.locator('a.download[href]').first().getAttribute('href');
    if (!downloadPageUrl) throw new Error('TopCinema did not list a download page.');
    const absoluteDownloadPageUrl = new URL(downloadPageUrl, page.url()).href;
    if (!topCinemaHosts.includes(new URL(absoluteDownloadPageUrl).hostname)) {
      throw new Error('TopCinema download page host is invalid.');
    }
    const downloadResponse = await page.goto(absoluteDownloadPageUrl, { waitUntil: 'domcontentloaded', timeout: 15000 });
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
        const serverResponse = await serverPage.goto(server.href, { waitUntil: 'domcontentloaded', timeout: 15000 });
        if (!serverResponse?.ok() || new URL(serverPage.url()).hostname !== 'down.vidtube.one') continue;
        const direct = await serverPage.locator('a[href*=".mp4"]').evaluateAll(anchors => anchors
          .map(anchor => ({ label: anchor.innerText.replace(/\s+/g, ' ').trim(), url: anchor.href })));
        for (const variant of direct) {
          let directUrl;
          try {
            directUrl = new URL(variant.url);
          } catch {
            continue;
          }
          if (directUrl.protocol === 'https:' && directUrl.hostname.endsWith('.cdn-video.xyz')
              && !directUrl.username && !directUrl.password) {
            results.push({ ...variant, quality: server.label, referer: server.href });
          }
        }
      } finally {
        await serverPage.close().catch(() => {});
      }
    }
    if (results.length === 0) throw new Error('TopCinema download servers returned no direct MP4 files.');
    return results;
  } finally {
    await page.close().catch(() => {});
  }
}
