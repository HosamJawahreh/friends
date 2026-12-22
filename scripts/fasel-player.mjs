export async function resolveFaselPlayer(page, navigationTimeoutMs, httpTimeoutMs, isBrowserInfrastructureError) {
  const subscriptionPrompt = page.locator('.fp-card .fp-later');
  if (await subscriptionPrompt.isVisible()) {
    await subscriptionPrompt.click({ timeout: navigationTimeoutMs });
  }

  const player = page.locator('iframe[name="player_iframe"][data-src*="video_player"]').first();
  if (await player.count() === 0) throw new Error('FaselHD player is unavailable.');

  await page.locator('.videoRow').scrollIntoViewIfNeeded({ timeout: navigationTimeoutMs });
  const playerFrame = await (await player.elementHandle()).contentFrame();
  if (!playerFrame) throw new Error('FaselHD player frame is unavailable.');

  await playerFrame.waitForURL(/\/video_player(?:\?|$)/, { timeout: navigationTimeoutMs });
  await playerFrame.waitForFunction(() => window.hlsPlaylist?.sources?.[0]?.file, null, { timeout: 15000 });
  const master = await playerFrame.evaluate(() => window.hlsPlaylist.sources[0].file);
  const response = await page.request.get(master, { headers: { Referer: page.url() }, timeout: httpTimeoutMs });
  if (!response.ok()) throw new Error('FaselHD playlist is unavailable.');

  const lines = (await response.text()).split(/\r?\n/);
  const variants = [];
  for (let index = 0; index < lines.length; index++) {
    if (!lines[index].startsWith('#EXT-X-STREAM-INF:')) continue;
    const quality = Number(lines[index].match(/RESOLUTION=\d+x(\d+)/)?.[1] || 0);
    const next = lines.slice(index + 1).find(line => line.trim() && !line.startsWith('#'));
    if (next) variants.push({ quality, url: new URL(next, master).href });
  }

  if (!variants.length) variants.push({ quality: 0, url: master });
  variants.sort((a, b) => (a.quality > 720) - (b.quality > 720) || (a.quality > 720 ? a.quality - b.quality : b.quality - a.quality));
  for (const variant of variants) {
    try {
      const playlist = await page.request.get(variant.url, { headers: { Referer: page.url() }, timeout: httpTimeoutMs });
      if (playlist.ok()) {
        const contents = await playlist.text();
        variant.duration = [...contents.matchAll(/#EXTINF:([\d.]+)/g)].reduce((sum, match) => sum + Number(match[1]), 0);
      }
    } catch (error) {
      if (isBrowserInfrastructureError(error)) throw error;
    }
  }

  return variants;
}
