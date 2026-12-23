const advertisingDomains = [
  'adform.net',
  'adnxs.com',
  'adskeeper.co.uk',
  'amazon-adsystem.com',
  'criteo.com',
  'doubleclick.net',
  'exoclick.com',
  'googleadservices.com',
  'googlesyndication.com',
  'outbrain.com',
  'popads.net',
  'propellerads.com',
  'taboola.com',
  'trafficjunky.com',
];

export function isMoviePageAdRequest(requestUrl) {
  try {
    const hostname = new URL(requestUrl).hostname.toLowerCase();
    return /(?:^|[.-])(?:ad|ads|adserver|adservice|advert|advertising|bannerads?)(?:[.-]|$)/.test(hostname)
      || advertisingDomains.some(domain => hostname === domain || hostname.endsWith(`.${domain}`));
  } catch {
    return false;
  }
}

export async function installMoviePageAdBlocking(page) {
  await page.route('**/*', route => {
    if (isMoviePageAdRequest(route.request().url())) {
      return route.abort('blockedbyclient');
    }

    return route.continue();
  });
  page.on('popup', popup => {
    void popup.close().catch(() => {});
  });
}
