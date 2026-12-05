import { pick, pickWeighted } from './data.js';
import { RESULT_WINDOW } from './write-state.js';

// The mix of what the visitors look for: how often a phrase is popular, rare, misspelt or without results, which level of
// the category tree a listing opens (the root categories hold the most products, the leaves the fewest) and how deep it
// pages. Shared by the pages of the store (lib/flows.js) and the listings of the API (shop.js).

// The first phrases of the list (the setup gives every virtual user the same order) are the popular ones: asked again and
// again, so mostly answered by the caches. The rest is the long tail, mostly cold.
const POPULAR_PHRASES = 50;
export const PHRASE_KINDS = [['popular', 60], ['rare', 25], ['typo', 10], ['none', 5]];

// Two neighbouring letters swapped, as a hurried visitor types; a phrase too short to swap stays as it is.
export function misspell(phrase, random = Math.random) {
  if (phrase.length < 4) {
    return phrase;
  }
  const i = 1 + Math.floor(random() * (phrase.length - 2));
  return `${phrase.slice(0, i - 1)}${phrase[i]}${phrase[i - 1]}${phrase.slice(i + 1)}`;
}

// A phrase that matches no product: consonants only, so no word of the catalog is near it.
export function phraseWithoutResults(random = Math.random) {
  const letters = 'bcdfghjklmnpqrstvwxz';
  let word = '';
  for (let i = 0; i < 7; i += 1) {
    word += letters[Math.floor(random() * letters.length)];
  }
  return word;
}

export function searchPhrase(phrases, kind = pickWeighted(PHRASE_KINDS)) {
  const head = phrases.slice(0, POPULAR_PHRASES);
  const tail = phrases.length > POPULAR_PHRASES ? phrases.slice(POPULAR_PHRASES) : phrases;
  switch (kind) {
    case 'popular':
      return pick(head);
    case 'rare':
      return pick(tail);
    case 'typo':
      return misspell(pick(Math.random() < 0.5 ? head : tail));
    default:
      return phraseWithoutResults();
  }
}

// A category by the level of the tree: roots 20%, the middle levels 30%, the leaves 50% (an empty level gives its share to
// the others). `levels` is what the setup groups (lib/data.js): [roots, middle, leaves] of {id, path}.
export function pickCategory(levels) {
  const weighted = [[0, 20], [1, 30], [2, 50]].filter(([level]) => levels[level].length > 0);
  return pick(levels[pickWeighted(weighted)]);
}

// The page of a listing: mostly the first, sometimes the next few, one in ten deep in the results (up to the result window).
// Null for the first page, which the address leaves out.
export function listingPage(perPage) {
  const last = Math.floor(RESULT_WINDOW / perPage);
  const where = pickWeighted([['first', 70], ['next', 20], ['deep', 10]]);
  if (where === 'first') {
    return null;
  }
  if (where === 'next') {
    return 2 + Math.floor(Math.random() * 4);
  }
  return 20 + Math.floor(Math.random() * (last - 19));
}
