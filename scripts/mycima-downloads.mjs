import { myCimaHosts, myCimaMediaHosts } from './movie-source-sites.mjs';
import { installMoviePageAdBlocking } from './movie-source-adblock.mjs';

const qualityRank = label => {
  const match = String(label).match(/(?:^|\D)(\d{3,4})\s*p\b/i) || String(label).match(/(\d{3,4})\s*[x×]\s*\d+/i);
  return match ? Number(match[1]) : 0;
};

export function orderMyCimaQualities(options) {
  return [...options].sort((a, b) => (Number(qualityRank(b.label) === 720) - Number(qualityRank(a.label) === 720))
    || qualityRank(b.label) - qualityRank(a.label));
}

const safeHost = value => {
  try { return myCimaMediaHosts.includes(new URL(value).hostname); } catch { return false; }
};

export async function resolveMyCimaDownloads(context, movieUrl) {
  const source = new URL(movieUrl);
  if (source.protocol !== 'https:' || !myCimaHosts.includes(source.hostname) || source.username || source.password) {
    throw new Error('MyCima movie page URL is invalid.');
  }
  const page = await context.newPage();
  const mediaResponses = [];
  page.on('response', response => {
    try {
      if (safeHost(response.url())) mediaResponses.push(response);
    } catch {}
  });
  try {
    await installMoviePageAdBlocking(page, myCimaHosts);
    const response = await page.goto(movieUrl, { waitUntil: 'domcontentloaded', timeout: 20000 });
    if (!response?.ok() || new URL(page.url()).hostname !== 'mycima.fly') throw new Error('MyCima movie page is unavailable.');
    const options = await page.locator('a[href*="secure_stream"]').evaluateAll(anchors => anchors.map(anchor => ({
      label: anchor.innerText.replace(/\s+/g, ' ').trim(), url: anchor.href,
    })).filter(option => option.label));
    const variants = [];
    for (const option of orderMyCimaQualities(options)) {
      const downloadPage = await context.newPage();
      try {
        await installMoviePageAdBlocking(downloadPage, [...myCimaHosts, ...myCimaMediaHosts]);
        const mediaResponses = [];
        downloadPage.on('response', mediaResponse => {
          if (safeHost(mediaResponse.url())) mediaResponses.push(mediaResponse);
        });
        const userAgent = await downloadPage.evaluate(() => navigator.userAgent);
        const downloadPromise = downloadPage.waitForEvent('download', { timeout: 25000 });
        try {
          await downloadPage.goto(option.url, { waitUntil: 'commit', timeout: 20000 });
        } catch {
          // Chromium can abort the navigation after it has emitted the download event.
        }
        const download = await downloadPromise;
        const finalUrl = download.url();
        if (!safeHost(finalUrl)) { await download.cancel().catch(() => {}); continue; }
        let mediaResponse;
        let headers = {};
        for (const candidate of mediaResponses) {
          const sameResponse = candidate.url() === finalUrl || candidate.url().split('?')[0] === finalUrl.split('?')[0];
          if (!sameResponse || candidate.status() !== 200) continue;
          const candidateHeaders = await candidate.headers();
          if (String(candidateHeaders['content-type'] || '').toLowerCase().startsWith('video/mp4')
            && String(candidateHeaders['content-disposition'] || '').toLowerCase().includes('attachment')) {
            mediaResponse = candidate;
            headers = candidateHeaders;
            break;
          }
        }
        if (!mediaResponse) {
          await download.cancel().catch(() => {});
          continue;
        }
        const cookies = await context.cookies(finalUrl);
        variants.push({ label: download.suggestedFilename(), quality: option.label, url: finalUrl,
          referer: movieUrl, content_type: headers['content-type'],
          content_length: Number(headers['content-length'] || 0), accept_ranges: headers['accept-ranges'] || '',
          user_agent: userAgent,
          cookie: cookies.map(cookie => `${cookie.name}=${cookie.value}`).join('; '),
          cookie_host: new URL(finalUrl).hostname });
        await download.cancel().catch(() => {});
        break;
      } catch {
        continue;
      } finally {
        await downloadPage.close().catch(() => {});
      }
    }
    return variants;
  } finally {
    await page.close().catch(() => {});
  }
}
