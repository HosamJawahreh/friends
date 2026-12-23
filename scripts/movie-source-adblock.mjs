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

export async function installMoviePageAdBlocking(page, allowedNavigationHosts = null) {
  await page.route('**/*', route => {
    const request = route.request();
    if (isMoviePageAdRequest(request.url())) {
      return route.abort('blockedbyclient');
    }

    if (allowedNavigationHosts && request.isNavigationRequest() && request.frame() === page.mainFrame()) {
      try {
        const url = new URL(request.url());
        const allowed = url.protocol === 'https:' && allowedNavigationHosts.some(host =>
          url.hostname === host || url.hostname.endsWith(`.${host}`));
        if (!allowed) {
          return route.abort('blockedbyclient');
        }
      } catch {
        return route.abort('blockedbyclient');
      }
    }

    return route.continue();
  });
  page.on('popup', popup => {
    void popup.close().catch(() => {});
  });
}
