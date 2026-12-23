export const aflaamHosts = ['aflaam.com'];

export function authorizedMediaHosts() {
  const configuredHosts = Object.hasOwn(process.env, 'MOVIE_AUTHORIZED_MEDIA_HOSTS')
    ? process.env.MOVIE_AUTHORIZED_MEDIA_HOSTS
    : 'af2.dl365s.com';

  return configuredHosts
    .split(',').map(host => host.trim().toLowerCase()).filter(Boolean);
}

export const sites = [{ name: 'Aflaam', origin: 'https://aflaam.com' }];

export function allowedMovieUrl(value) {
  try {
    const url = new URL(value);
    return url.protocol === 'https:' && aflaamHosts.includes(url.hostname)
      && url.port === '' && !url.username && !url.password
      && !url.pathname.startsWith('/wp-json/');
  } catch {
    return false;
  }
}
