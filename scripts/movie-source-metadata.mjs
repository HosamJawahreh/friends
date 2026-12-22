const normalize = value => value.toLowerCase().replace(/[^\p{L}\p{N}]+/gu, ' ').trim();

function cleanTitle(value) {
  return String(value ?? '')
    .replace(/\s*(?:\||–|—| - )\s*(?:FaselHD|EgyDead|Internet Archive)\b.*$/iu, '')
    .replace(/^(?:(?:watch|stream|download|مشاهدة|تحميل)\s+)*(?:(?:movie|film|فيلم)\s+)/iu, '')
    .replace(/\s+(?:مترجم|مدبلج|كامل|اونلاين|online|full movie|watch online|1080p|720p)(?=\s|$).*$/iu, '')
    .trim();
}

function titleKey(value) {
  let title = normalize(cleanTitle(value).replace(/\s*\(\s*(?:19|20)\d{2}\s*\)\s*$/u, ''));
  const releaseYear = titleYear(value);
  if (releaseYear && title.endsWith(` ${releaseYear}`)) {
    title = title.slice(0, -releaseYear.length).trim();
  }

  return title.replace(/^\s*(?:the|a|an)\s+/u, '').trim();
}

function titleYear(value) {
  const title = cleanTitle(value).trim();
  const parenthesizedYear = title.match(/\(((?:19|20)\d{2})\)$/u)?.[1];
  if (parenthesizedYear) {
    return parenthesizedYear;
  }

  const withoutClosingParenthesis = title.replace(/\)$/u, '').trim();
  const trailingYear = withoutClosingParenthesis.match(/(?:^|\s)((?:19|20)\d{2})$/u)?.[1];
  if (!trailingYear || trailingYear === withoutClosingParenthesis) {
    return '';
  }

  return Number(trailingYear) <= new Date().getFullYear() + 1 ? trailingYear : '';
}

function metadataYear(value) {
  return String(value ?? '').match(/\b(?:19|20)\d{2}\b/)?.[0] || '';
}

function titleMatchScore(candidate, requested, pageYear = '') {
  const candidateYear = titleYear(candidate) || metadataYear(pageYear);
  const requestedYear = titleYear(requested);
  if (requestedYear && candidateYear && candidateYear !== requestedYear) {
    return 0;
  }

  const exactCandidate = normalize(cleanTitle(candidate)).replace(/^\s*(?:the|a|an)\s+/u, '').trim();
  const exactRequested = normalize(cleanTitle(requested)).replace(/^\s*(?:the|a|an)\s+/u, '').trim();
  if (exactCandidate === exactRequested) {
    return 100;
  }
  if (requestedYear && candidateYear !== requestedYear) {
    return 0;
  }

  const candidateKey = titleKey(candidate);
  const requestedKey = titleKey(requestedYear ? cleanTitle(requested).replace(requestedYear, '') : requested);
  if (!candidateKey || !requestedKey) {
    return 0;
  }
  if (candidateKey === requestedKey) {
    return 100;
  }
  if (requestedYear && candidateKey === `${requestedKey} 1`) {
    return 90;
  }
  if (requestedYear) {
    return 0;
  }

  const remainder = candidateKey.startsWith(`${requestedKey} `)
    ? candidateKey.slice(requestedKey.length + 1)
    : '';

  if (/^(?:[1-9]\d?|ii|iii|iv|v)$/u.test(remainder)) {
    return 90;
  }

  const candidateWords = candidateKey.split(' ');
  const requestedWords = requestedKey.split(' ');
  const matchStartsAt = candidateWords.findIndex((_, index) =>
    candidateWords.slice(index, index + requestedWords.length).join(' ') === requestedKey,
  );

  return matchStartsAt > 0 && matchStartsAt + requestedWords.length === candidateWords.length ? 70 : 0;
}

export function movieListingQuery(query) {
  const withoutYear = titleYear(query)
    ? cleanTitle(query).replace(/\s*\(?\b(?:19|20)\d{2}\b\)?\s*$/u, '').trim()
    : '';

  return withoutYear || query.trim();
}

function cleanDescription(value) {
  const description = String(value ?? '').replace(/\s+/gu, ' ').trim();

  return description.length >= 35 && !/\b(?:subscribe|sign up|watch online|download now)\b/iu.test(description)
    ? description
    : '';
}

function safePoster(candidate) {
  try {
    const url = new URL(candidate.url);
    const hint = `${url.pathname} ${candidate.alt} ${candidate.className} ${candidate.source}`;
    if (url.protocol !== 'https:' || /\b(?:logo|avatar|favicon|sprite|banner)\b/iu.test(hint)) {
      return null;
    }

    const width = Number(candidate.width) || 0;
    const height = Number(candidate.height) || 0;
    if ((width > 0 && width < 100) || (height > 0 && height < 120)) {
      return null;
    }
    if (width > 0 && height > 0 && height / width < 1.05 && !/\b(?:poster|cover)\b/iu.test(hint)) {
      return null;
    }

    return { url: url.href, score: (/\b(?:poster|cover)\b/iu.test(hint) ? 100 : 0) + (height > 0 && width > 0 && height / width >= 1.2 ? 40 : 0) + (candidate.source === 'json-ld' ? 20 : 0) };
  } catch {
    return null;
  }
}

export function enrichMovieResult(result, pageMetadata, requestedTitle) {
  const requestedTitles = (Array.isArray(requestedTitle) ? requestedTitle : [requestedTitle])
    .filter(title => typeof title === 'string' && title.trim() !== '');
  const year = metadataYear(pageMetadata.year) || titleYear(result.title);
  const matchingTitle = (pageMetadata.titles ?? [])
    .flatMap(candidate => requestedTitles.map(requested => ({
      title: cleanTitle(candidate.value),
      score: titleMatchScore(candidate.value, requested, year),
      requested,
    })))
    .filter(candidate => candidate.score > 0)
    .sort((left, right) => right.score - left.score)
    .find(candidate => candidate.title);
  const title = matchingTitle?.title;
  const firstInstallmentAlias = matchingTitle && year
    && titleKey(matchingTitle.title) === `${titleKey(matchingTitle.requested)} 1`;
  let selectedTitle = title;
  if (firstInstallmentAlias) {
    selectedTitle = matchingTitle.requested;
  } else if (title && year && !/\b(?:19|20)\d{2}\b/u.test(title)) {
    selectedTitle = `${title} (${year})`;
  }
  const description = (pageMetadata.descriptions ?? []).map(cleanDescription).find(Boolean);
  const poster = (pageMetadata.images ?? [])
    .map(safePoster)
    .filter(Boolean)
    .sort((left, right) => right.score - left.score)[0]?.url;

  return {
    ...result,
    title: selectedTitle || result.title,
    description: description || result.description,
    poster: poster || result.poster,
    source_title_verified: Boolean(title),
  };
}

export function isMatchingMovieTitle(candidate, requested, pageYear = '') {
  return titleMatchScore(candidate, requested, pageYear) > 0;
}
