export const topCinemaHosts = [
  'web6.topcinema.fan', 'topcineema.com', 'web.topcineema.com', 'topcineema.guru',
];
export const myCimaHosts = ['mycima.fly'];
export const myCimaMediaHosts = ['azrak.cddn.space'];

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
