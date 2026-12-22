import assert from 'node:assert/strict';
import test from 'node:test';
import { resolveFaselPlayer } from './fasel-player.mjs';

test('FaselHD resolves a playable variant from the embedded movie player', async () => {
  const calls = [];
  const playerFrame = {
    waitForURL: async () => { calls.push('frame-navigation'); },
    waitForFunction: async () => { calls.push('playlist-ready'); },
    evaluate: async () => 'https://media.example/master.m3u8',
  };
  const player = {
    count: async () => 1,
    elementHandle: async () => ({ contentFrame: async () => playerFrame }),
  };
  const page = {
    url: () => 'https://web122112x.faselhdx.life/movies/joker',
    locator: selector => selector === '.videoRow'
      ? { scrollIntoViewIfNeeded: async () => { calls.push('scroll-player'); } }
      : selector === '.fp-card .fp-later'
        ? { isVisible: async () => true, click: async () => { calls.push('dismiss-subscription'); } }
        : { first: () => player },
    request: {
      get: async url => {
        calls.push(url);
        if (url.endsWith('master.m3u8')) {
          return { ok: () => true, text: async () => '#EXTM3U\n#EXT-X-STREAM-INF:RESOLUTION=1280x720\n720.m3u8' };
        }
        return { ok: () => true, text: async () => '#EXTM3U\n#EXTINF:3600,\nsegment.ts' };
      },
    },
  };

  const variants = await resolveFaselPlayer(page, 12000, 12000, () => false);

  assert.deepEqual(variants, [{ quality: 720, url: 'https://media.example/720.m3u8', duration: 3600 }]);
  assert.deepEqual(calls.slice(0, 4), ['dismiss-subscription', 'scroll-player', 'frame-navigation', 'playlist-ready']);
  assert.equal(calls.includes('https://media.example/master.m3u8'), true);
});

test('FaselHD reports a missing embedded player', async () => {
  const page = { locator: selector => selector === '.fp-card .fp-later'
    ? { isVisible: async () => false }
    : { first: () => ({ count: async () => 0 }) } };

  await assert.rejects(resolveFaselPlayer(page, 12000, 12000, () => false), /player is unavailable/);
});
