export const topCinemaHosts = [
  'web6.topcinema.fan', 'topcineema.com', 'web.topcineema.com', 'topcineema.guru',
];

export const sites = [
  { name: 'TopCinema', origin: 'https://web6.topcinema.fan' },
  { name: 'Shoof Aflam', origin: 'https://shoofaflam.tv' },
];

export function allowedMovieUrl(value) {
  try {
    const url = new URL(value);
    return url.protocol === 'https:' && topCinemaHosts.includes(url.hostname)
      && url.port === '' && !url.username && !url.password
      && !url.pathname.startsWith('/wp-json/');
  } catch {
    return false;
  }
}
