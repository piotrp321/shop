/**
 * An answer of the cart that comes between the press and the release of a pointer must not change the page: a row that
 * goes or a line of the summary that disappears moves the control under the pointer, and the release lands beside it. The
 * cart page waits for `pointerReleased()` before it applies an answer.
 *
 * The wait ends after the release (`pointerup`, `pointercancel`, or the window losing the focus) in a timer, so that it
 * comes after the `click` the release ends, and after `SAFETY_MS` at the latest when the release is lost.
 */
export const SAFETY_MS = 1_000;

let watchers = 0;
let pressed = false;
let waiting: (() => void)[] = [];

/**
 * An answer that comes while the mouse rests over the page moves the rows under it: the next press lands on another
 * line than the one aimed at (#887). From `rowsMoved()` until the mouse moves `AIM_SLOP_PX` away, a mouse press is aimed
 * at the rows as they were, and `aimedAtShownRows` says no; the keyboard and touch (a new tap is a new aim) are not held.
 */
export const AIM_SLOP_PX = 4;
let pointerAt: { x: number; y: number } | null = null;
let movedFrom: { x: number; y: number } | null = null;
let rowsStill = false;
let pressAimedBefore = false;

function move(event: PointerEvent) {
  pointerAt = { x: event.clientX, y: event.clientY };
  if (rowsStill && (movedFrom === null || Math.hypot(event.clientX - movedFrom.x, event.clientY - movedFrom.y) >= AIM_SLOP_PX)) rowsStill = false;
}

function flush() {
  for (const resume of waiting.splice(0)) resume();
}

const press = (event: PointerEvent) => {
  pressed = true;
  pressAimedBefore = rowsStill && event.pointerType === "mouse";
};

function release() {
  pressed = false;
  setTimeout(() => {
    if (!pressed) flush();
  }, 0);
}

/** Starts to follow the pointer; the returned function stops it and ends every wait. */
export function watchPointer(): () => void {
  if (watchers++ === 0) {
    document.addEventListener("pointerdown", press, true);
    document.addEventListener("pointerup", release, true);
    document.addEventListener("pointercancel", release, true);
    document.addEventListener("pointermove", move, true);
    window.addEventListener("blur", release);
  }
  return () => {
    if (--watchers > 0) return;
    document.removeEventListener("pointerdown", press, true);
    document.removeEventListener("pointerup", release, true);
    document.removeEventListener("pointercancel", release, true);
    document.removeEventListener("pointermove", move, true);
    window.removeEventListener("blur", release);
    pressed = false;
    rowsStill = false;
    pressAimedBefore = false;
    flush();
  };
}

/** Settles at once when no pointer is pressed; otherwise after its release. The waits settle in the order they began. */
export function pointerReleased(): Promise<void> {
  if (!pressed) return Promise.resolve();
  return new Promise((resolve) => {
    const resume = () => {
      clearTimeout(safety);
      resolve();
    };
    // A release that never came is not waited for again: the next answer is not held for another second.
    const safety = setTimeout(() => {
      pressed = false;
      waiting = waiting.filter((other) => other !== resume);
      resume();
    }, SAFETY_MS);
    waiting.push(resume);
  });
}

/** The page moved its rows: the mouse, where it rests now, points at another row than before. */
export function rowsMoved(): void {
  rowsStill = true;
  movedFrom = pointerAt;
}

/**
 * Whether a click was aimed at the rows the page shows: not a press of the mouse that did not move since the rows moved.
 * A click of the keyboard (`detail` 0) always is.
 */
export function aimedAtShownRows(event: { detail: number }): boolean {
  return event.detail === 0 || !pressAimedBefore;
}
