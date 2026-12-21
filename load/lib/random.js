import exec from 'k6/execution';
import { number } from './env.js';

// The deterministic draws of the scripts: every draw comes from a generator seeded with the place it serves (the setup step, or
// the scenario and the number of the iteration in the test), never from Math.random. There are two seeds:
//   LOAD_SEED (1)  the seed of the state of the store the run sees: the pool, its order (the ranking of the popularity of the Zipf
//                  distribution) and every other draw of the setup. The same seed and the same catalog give the same pool.
//   RUN_SEED (0)   the seed of the draws of the iterations only. Another RUN_SEED is another sample of the same distributions on
//                  the same ranking of the popularity; RUN_SEED 0 is the draws of the iterations as they were before it existed.
// Two runs with both seeds the same send the same requests in every iteration of the same number, whatever virtual user runs it
// and however the iterations interleave.

export const LOAD_SEED = number('LOAD_SEED', 1);
export const RUN_SEED = number('RUN_SEED', 0);

// FNV-1a of the text: the 32-bit state of the generator.
function hash(text) {
  let h = 0x811c9dc5;
  for (let i = 0; i < text.length; i += 1) {
    h ^= text.charCodeAt(i);
    h = Math.imul(h, 0x01000193);
  }
  return h >>> 0;
}

// A generator of numbers in [0, 1) (mulberry32) for the seed and the parts that name the place of the draws.
export function seeded(...parts) {
  return generator(hash([LOAD_SEED, ...parts].join('\u0000')));
}

// The generator of a draw that belongs to the iteration: the seed of the run joins it when it is not 0.
export function iterationSeeded(...parts) {
  return generator(hash((RUN_SEED === 0 ? [LOAD_SEED, ...parts] : [LOAD_SEED, 'run', RUN_SEED, ...parts]).join('\u0000')));
}

function generator(initial) {
  let state = initial;
  return () => {
    state = (state + 0x6d2b79f5) >>> 0;
    let t = state;
    t = Math.imul(t ^ (t >>> 15), t | 1);
    t ^= t + Math.imul(t ^ (t >>> 7), t | 61);
    return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
  };
}

// The generator of the current iteration: the same scenario and the same number of the iteration give the same draws.
export function iterationRandom() {
  return iterationSeeded('iteration', exec.scenario.name, exec.scenario.iterationInTest);
}

// A whole number in [0, n).
export function below(random, n) {
  return Math.floor(random() * n);
}

// The list in a random order (Fisher-Yates), a new array.
export function shuffled(list, random) {
  const out = [...list];
  for (let i = out.length - 1; i > 0; i -= 1) {
    const j = below(random, i + 1);
    [out[i], out[j]] = [out[j], out[i]];
  }
  return out;
}

// The rank (1..n) of a Zipf distribution with the exponent s > 0: P(k) ~ 1 / k^s. Rejection-inversion (W. Hörmann, G. Derflinger,
// "Rejection-inversion to generate variates from monotone discrete distributions", 1996), as in Apache Commons RNG: constant time
// and memory for any n, so the rank of a product of a catalog of 10 million costs what a rank of ten does.
export class Zipf {
  constructor(n, s) {
    if (!(Number.isInteger(n) && n >= 1) || !(s > 0)) {
      throw new Error(`Zipf needs n >= 1 and s > 0, got n=${n}, s=${s}`);
    }
    this.n = n;
    this.s = s;
    this.hIntegralX1 = this.hIntegral(1.5) - 1;
    this.hIntegralN = this.hIntegral(n + 0.5);
    this.shift = 2 - this.hIntegralInverse(this.hIntegral(2.5) - this.h(2));
  }

  sample(random) {
    for (;;) {
      const u = this.hIntegralN + random() * (this.hIntegralX1 - this.hIntegralN);
      const x = this.hIntegralInverse(u);
      const k = Math.min(this.n, Math.max(1, Math.floor(x + 0.5)));
      if (k - x <= this.shift || u >= this.hIntegral(k + 0.5) - this.h(k)) {
        return k;
      }
    }
  }

  h(x) {
    return Math.exp(-this.s * Math.log(x));
  }

  hIntegral(x) {
    const logX = Math.log(x);
    return expm1OverX((1 - this.s) * logX) * logX;
  }

  hIntegralInverse(x) {
    const t = Math.max(-1, x * (1 - this.s));
    return Math.exp(log1pOverX(t) * x);
  }
}

function expm1OverX(x) {
  return Math.abs(x) > 1e-8 ? Math.expm1(x) / x : 1 + (x / 2) * (1 + (x / 3) * (1 + x / 4));
}

function log1pOverX(x) {
  return Math.abs(x) > 1e-8 ? Math.log1p(x) / x : 1 - x * (0.5 - x * (1 / 3 - x / 4));
}
