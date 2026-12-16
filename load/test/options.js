// The options that must be a positive whole number (lib/env.js positiveInteger, DISCOVER_CHUNK_COUNT and DISCOVER_PRODUCTS; make
// load-logic): 0, a fraction, a negative number and text are refused with the name of the option, never rounded to another value.
// No network; any failed check fails the run (exit 99).
import { check } from 'k6';
import { positiveInteger } from '../lib/env.js';

export const options = {
  scenarios: { logic: { executor: 'per-vu-iterations', vus: 1, iterations: 1, maxDuration: '10s' } },
  thresholds: { checks: ['rate==1'] },
};

function outcome(raw) {
  if (raw === undefined) {
    delete __ENV.OPTION_UNDER_TEST;
  } else {
    __ENV.OPTION_UNDER_TEST = raw;
  }
  try {
    return positiveInteger('OPTION_UNDER_TEST', 3);
  } catch (error) {
    return error.message;
  }
}

export default function () {
  check(null, {
    'an unset option is the default': () => outcome(undefined) === 3,
    'a whole number is taken': () => outcome('7') === 7,
    '0 is refused': () => outcome('0') === 'OPTION_UNDER_TEST must be a positive whole number, got \'0\'',
    'a fraction is refused': () => outcome('1.5') === 'OPTION_UNDER_TEST must be a positive whole number, got \'1.5\'',
    'a negative number is refused': () => typeof outcome('-1') === 'string',
    'text is refused': () => typeof outcome('many') === 'string',
  });
}
