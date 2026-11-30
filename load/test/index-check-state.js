// The test of the index check after the orders of Z1 (load/lib/index-check-state.js; make load-logic, load/test/write-state.sh):
// the ordered products read from the log of the checkout, what the index must show for a variant and the verdict. No network;
// any failed check fails the run (exit 99).
import { check } from 'k6';
import { expectation, indexCheckVerdict, orderedProducts } from '../lib/index-check-state.js';

export const options = {
  scenarios: { logic: { executor: 'per-vu-iterations', vus: 1, iterations: 1, maxDuration: '30s' } },
  thresholds: { checks: ['rate==1'] },
};

function verify(cases) {
  const safe = {};
  for (const [name, predicate] of Object.entries(cases)) {
    safe[name] = () => {
      try {
        return predicate() === true;
      } catch (error) {
        console.error(`${name}: ${error.message}`);
        return false;
      }
    };
  }
  check(null, safe);
}

const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);

function throws(fn, fragment) {
  try {
    fn();
  } catch (error) {
    return String(error.message).includes(fragment);
  }
  return false;
}

const counts = (over) => ({ products: 2, variants: 5, agreeing: 5, skipped: 0, mismatches: 0, unchecked: 0, errors: 0, ...over });

export default function () {
  verify({
    'every product once, in the order of its first line': () =>
      same(orderedProducts('p1 buty-a\np2 kurtka-b\np1 buty-a\n'), [
        { productId: 'p1', slug: 'buty-a' },
        { productId: 'p2', slug: 'kurtka-b' },
      ]),
    'empty lines and spaces around are ignored': () => same(orderedProducts('\n  p1 buty-a  \n\n'), [{ productId: 'p1', slug: 'buty-a' }]),
    'a line without a slug is refused': () => throws(() => orderedProducts('p1\n'), 'line 1'),
    'a line with more than two fields is refused': () => throws(() => orderedProducts('p1 buty-a\np2 a b\n'), 'line 2'),
    'a file without a product is refused': () => throws(() => orderedProducts('\n\n'), 'no ordered product'),

    'a purchasable variant must be found at its price': () => same(expectation(['Kolor'], ['zielony'], { gross: 5000, purchasable: true }), { price: 5000, found: true }),
    'a variant without available units must not be found at its price': () =>
      same(expectation(['Kolor'], ['zielony'], { gross: 5000, purchasable: false }), { price: 5000, found: false }),
    'a variant in a promotion is checked at its offer price, as the index gets it': () =>
      same(expectation(['Kolor'], ['zielony'], { gross: 4000, regularGross: 5000, promotion: { name: 'x' }, purchasable: true }), { price: 4000, found: true }),
    'a product without axes is checked without options': () => same(expectation([], [], { gross: 100, purchasable: true }), { price: 100, found: true }),
    'a variant without an offer is skipped with the reason': () => same(expectation(['Kolor'], ['zielony'], undefined), { skip: 'no offer' }),
    'a variant without a price is skipped with the reason': () => same(expectation(['Kolor'], ['zielony'], { gross: null, purchasable: false }), { skip: 'no price' }),
    'an axis with a colon cannot be queried': () => same(expectation(['A:B'], ['x'], { gross: 1, purchasable: true }), { skip: 'an axis with a colon' }),
    'values not matching the axes cannot be queried': () => same(expectation(['Kolor', 'Rozmiar'], ['zielony'], { gross: 1, purchasable: true }), { skip: 'values do not match the axes' }),

    'every variant agreeing passes': () => indexCheckVerdict(counts()).passed,
    'agreeing and skipped variants together pass': () => indexCheckVerdict(counts({ agreeing: 3, skipped: 2 })).passed,
    'a mismatch fails with its count': () => {
      const verdict = indexCheckVerdict(counts({ agreeing: 4, mismatches: 1 }));
      return !verdict.passed && verdict.reasons.some((reason) => reason.includes('1 variants'));
    },
    'a variant that could not be checked fails: an unknown state is not a clean one': () => !indexCheckVerdict(counts({ agreeing: 4, unchecked: 1 })).passed,
    'an error of the run fails': () => !indexCheckVerdict(counts({ agreeing: 4, errors: 1 })).passed,
    'counts not adding up to the variants fail': () => !indexCheckVerdict(counts({ agreeing: 3 })).passed,
    'no variant checked fails': () => !indexCheckVerdict(counts({ variants: 0, agreeing: 0 })).passed,
    'a missing count fails': () => !indexCheckVerdict({ products: 1, variants: 1, agreeing: 1 }).passed,
  });
}
