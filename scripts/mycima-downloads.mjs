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
    await installMoviePageAdBlocking(page);
    const response = await page.goto(movieUrl, { waitUntil: 'domcontentloaded', timeout: 20000 });
    if (!response?.ok() || new URL(page.url()).hostname !== 'mycima.fly') throw new Error('MyCima movie page is unavailable.');
    const options = await page.locator('a[href*="secure_stream"]').evaluateAll(anchors => anchors.map(anchor => ({
      label: anchor.innerText.replace(/\s+/g, ' ').trim(), url: anchor.href,
    })).filter(option => option.label));
    const variants = [];
    for (const option of orderMyCimaQualities(options)) {
      let downloadPromise;
      try {
        downloadPromise = page.waitForEvent('download', { timeout: 25000 });
        await page.goto(option.url, { waitUntil: 'commit', timeout: 20000 });
        const download = await downloadPromise;
        const finalUrl = download.url();
        if (!safeHost(finalUrl)) { await download.cancel().catch(() => {}); continue; }
        const mediaResponse = mediaResponses.find(item => item.url() === finalUrl)
          || mediaResponses.find(item => item.url().split('?')[0] === finalUrl.split('?')[0]);
        const headers = mediaResponse ? await mediaResponse.headers() : {};
        if (!mediaResponse || mediaResponse.status() !== 200
          || !String(headers['content-type'] || '').toLowerCase().startsWith('video/mp4')
          || !String(headers['content-disposition'] || '').toLowerCase().includes('attachment')) {
          await download.cancel().catch(() => {});
          continue;
        }
        variants.push({ label: download.suggestedFilename(), quality: option.label, url: finalUrl,
          referer: movieUrl, content_type: headers['content-type'],
          content_length: Number(headers['content-length'] || 0), accept_ranges: headers['accept-ranges'] || '' });
        await download.cancel().catch(() => {});
        break;
      } catch {
        if (downloadPromise) await downloadPromise.catch(() => {});
      }
    }
    return variants;
  } finally {
    await page.close().catch(() => {});
  }
}
