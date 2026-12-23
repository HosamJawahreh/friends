import test from 'node:test';
import assert from 'node:assert/strict';
import { extractTopCinemaMicrodata } from './topcinema-microdata.mjs';

test('TopCinema microdata ignores genre links without text instead of throwing', () => {
  const originalDocument = globalThis.document;
  globalThis.document = {
    querySelector: () => ({ querySelector: () => null, querySelectorAll: () => [] }),
    querySelectorAll: () => [
      { textContent: undefined },
      { textContent: null },
      { textContent: ' Crime ' },
      { textContent: 'Drama' },
    ],
  };

  try {
    const result = extractTopCinemaMicrodata();
    assert.deepEqual(result.genre, ['Crime', 'Drama']);
  } finally {
    if (originalDocument === undefined) {
      delete globalThis.document;
    } else {
      globalThis.document = originalDocument;
    }
  }
});
