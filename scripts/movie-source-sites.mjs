export const topCinemaHosts = [
  'web6.topcinema.fan', 'topcineema.com', 'web.topcineema.com', 'topcineema.guru',
];
export const myCimaHosts = ['mycima.fly'];
export const myCimaMediaHosts = ['azrak.cddn.space'];
export const topCinemaDownloadHosts = [
  'down.vidtube.one', 'updown.cam', 'bowfile.com', 'down.mdiaload.com',
  'nitroflare.com', '1fichier.com', '1cloudfile.com', 'ddownload.com',
];

export function authorizedMediaHosts() {
  const configuredHosts = Object.hasOwn(process.env, 'MOVIE_AUTHORIZED_MEDIA_HOSTS')
    ? process.env.MOVIE_AUTHORIZED_MEDIA_HOSTS
    : 'cdn-video.xyz,azrak.cddn.space';

  return configuredHosts
    .split(',').map(host => host.trim().toLowerCase()).filter(Boolean);
}

export const sites = [
  { name: 'MyCima', origin: 'https://mycima.fly' },
  { name: 'TopCinema', origin: 'https://web6.topcinema.fan' },
];

export function allowedMovieUrl(value) {
  try {
    const url = new URL(value);
    return url.protocol === 'https:' && [...topCinemaHosts, ...myCimaHosts].includes(url.hostname)
      && url.port === '' && !url.username && !url.password
      && !url.pathname.startsWith('/wp-json/');
  } catch {
    return false;
  }
}
