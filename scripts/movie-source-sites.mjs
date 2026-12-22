export function faselOrigin(value) {
  try {
    const origin = new URL(value);
    if (origin.protocol === 'https:'
      && /^web\d+x\.faselhdx\.life$/.test(origin.hostname)
      && origin.pathname === '/'
      && !origin.search
      && !origin.hash) {
      return origin.origin;
    }
  } catch {
    // Invalid source configuration falls back to the last verified mirror.
  }

  return 'https://web122218x.faselhdx.life';
}

export const sites = [
  { name: 'FaselHD', origin: faselOrigin(process.env.MOVIE_SOURCE_FASEL_ORIGIN), path: '/movies/' },
  { name: 'EgyDead', origin: 'https://tv10.egydead.live', path: '/' },
];

export function allowedMovieUrl(url, site) {
  try {
    const parsed = new URL(url);
    const hostAllowed = site.name === 'FaselHD'
      ? parsed.hostname === 'www.faselhd.cc' || /^web\d+x\.faselhdx\.life$/.test(parsed.hostname)
      : parsed.hostname === 'tv10.egydead.live';
    const isMovie = site.name === 'FaselHD'
      ? parsed.pathname.startsWith('/movies/')
      : /^\/(?:مشاهدة-)?فيلم[-/]/u.test(decodeURIComponent(parsed.pathname));

    return hostAllowed && isMovie && parsed.protocol === 'https:';
  } catch {
    return false;
  }
}
