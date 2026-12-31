// Keep the ranking and excerpts in sync with shield-docs/src/search/index.mjs. Only loading differs.
import MiniSearch from 'minisearch';

const stop = new Set('a an the this that my i you your me we it can could should would is was am are do does did have had has if when how why where what to of with in for on at and or by from'.split(' '));

export const options = {
  fields: ['title', 'heads', 'description', 'body', 'legacy'],
  storeFields: ['title', 'description', 'sections', 'latestRelease'],
  processTerm(term) {
    const word = term.toLowerCase();
    return stop.has(word) ? null : word;
  },
  searchOptions: {
    prefix: (term) => term.length >= 2,
    fuzzy: (term) => term.length >= 4 ? 0.2 : false,
  },
};

const tokenize = MiniSearch.getDefault('tokenize');
const discontinued = '/guides/discontinued/';
const upgrades = '/guides/upgrades/';
export const releasePath = /^\/guides\/upgrades\/(v\d+(?:-\d+)+)\/$/;
export const componentSlug = (id) => id.match(/^\/components\/([^/]+)\/$/)?.[1];

const normalize = (text) => tokenize(text.toLowerCase()).filter(Boolean).join(' ');

function matchesOverview(id, title, phrase) {
  const slug = componentSlug(id);
  return slug && (phrase === normalize(slug) || phrase === normalize(title));
}

// Only boost whole navigation requests. Keep older guides searchable, and
// leave the newest release neutral because it can be the only documentation.
function ranking(index, query, phrase) {
  const archive = /\b(?:archive[ds]?|historical|discontinued)\b/i.test(query);
  const releases = /\b(?:upgrades?|releases?)\b/i.test(query);
  const versions = [];
  for (const [, version] of query.matchAll(/\bv?(\d+(?:\.\d+)+)\b/gi)) {
    const parts = version.split('.');
    if (parts.length > 3) continue; // Ignore IP addresses.
    const exact = upgrades + 'v' + parts.join('-') + '/';
    const family = upgrades + 'v' + parts[0] + '-' + parts[1];
    // Prefer a dedicated guide, then the minor release. A family may
    // have only patch guides. The separator keeps 1.1 distinct from 1.10.
    if (index.has(exact)) versions.push(exact);
    else if (index.has(family + '/')) versions.push(family + '/');
    else versions.push(family + '-');
  }

  return (id, term, { title, latestRelease }) => {
    if (id.startsWith(discontinued)) return archive ? 1 : 0.25;
    if (id.startsWith(upgrades)) {
      if (versions.some((prefix) => id.startsWith(prefix))) return 4;
      return archive || releases || latestRelease ? 1 : 0.25;
    }
    return matchesOverview(id, title, phrase) ? 4 : 1;
  };
}

export function searchPages(index, query) {
  const phrase = normalize(query);
  const results = index.search(query, { boostDocument: ranking(index, query, phrase) });
  const missing = new Map();
  for (const word of tokenize(query)) {
    const term = options.processTerm(word);
    if (term) missing.set(term, word);
  }

  // MiniSearch reports matched inputs in queryTerms and indexed words in terms.
  // Check the latter across all results before declaring a word missing.
  const words = [...missing.keys()];
  const hits = results.slice(0, 10).map((result) => {
    const hit = resultLink(result, phrase);
    if (words.some((word) => !result.queryTerms.includes(word))) hit.match = 'Partial match';
    else if (words.some((word) => !result.terms.includes(word))) hit.match = 'Approximate match';
    return hit;
  });
  for (const result of results) {
    if (!missing.size) break;
    for (const term of result.terms) missing.delete(term);
  }
  return { hits, missing: [...missing.values()] };
}

function excerptOffset(text, queryTerms, terms) {
  let cursor = 0;
  let fallback;
  for (const word of tokenize(text)) {
    if (!word) continue;
    const start = text.indexOf(word, cursor);
    if (queryTerms.includes(word)) return start;
    if (fallback === undefined && terms.includes(word)) fallback = start;
    cursor = start + word.length;
  }
  return fallback ?? 0;
}

// Use whole query words to choose a section. Prefix and fuzzy matches can
// suggest a page, but don't by themselves identify a reliable anchor.
function resultLink({ id, title, description, sections, queryTerms, terms }, phrase) {
  function count(text) {
    const words = new Set(tokenize(text.toLowerCase()));
    return queryTerms.filter((term) => words.has(term)).length;
  }

  const [intro, ...rest] = sections;
  const summary = description || intro.text;
  let target = { text: summary || rest.find((s) => s.text)?.text || '' };
  let best = count(title);
  if (count(intro.text) > best) {
    target = intro;
    best = count(intro.text);
  }
  // A direct overview or version lookup should open the page at the top.
  const version = id.match(releasePath)?.[1];
  const direct = matchesOverview(id, title, phrase) ||
    (version && [normalize(title), normalize(version), normalize(version.slice(1))].includes(phrase));
  for (const section of direct ? [] : rest) {
    const score = count(section.heading + ' ' + section.text);
    if (score > best || (score && score === best && count(section.heading) > count(target.heading || title))) {
      best = score;
      target = section;
    }
  }

  const { fragment, heading } = target;
  const text = target.text || summary;
  const offset = excerptOffset(text.toLowerCase(), queryTerms, terms);
  const start = Math.max(0, offset - 60);
  let excerpt = text.slice(start, start + 180);
  if (start) excerpt = '…' + excerpt.replace(/^\S*\s/, '');
  if (text.length > start + 180) excerpt = excerpt.replace(/\s\S*$/, '') + '…';
  const kind = id.startsWith(discontinued) ? 'Discontinued' : id.startsWith(upgrades) ? 'Release guide' : '';
  return {
    kind,
    href: fragment ? id + '#' + encodeURIComponent(fragment) : id,
    label: fragment ? title + ' › ' + heading : title,
    excerpt,
  };
}
