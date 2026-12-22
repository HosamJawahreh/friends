export const sites = [
  { name: 'FaselHD', origin: 'https://www.faselhd.cc', path: '/movies/' },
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
