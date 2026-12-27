/** Talking to the server: single requests, and long jobs done in many short steps. */

import type { Problem } from "./report";

export class Refused extends Error {
  constructor(message: string, readonly code: number) {
    super(message);
  }
}

/** What went wrong, for the screen and for the error report. «lost» replaces the browser's own words when no answer came. */
export const problemOf = (error: unknown, stage: string, lost?: string): Problem =>
  error instanceof Refused ? { text: error.message, code: error.code, stage } : { text: lost ?? (error as Error).message, code: 0, stage };

export type Ask = <T>(what: string, fields?: Record<string, string | number>, seconds?: number) => Promise<T>;

/** POST a form and read the JSON answer; anything that is not JSON counts as a lost connection. */
export async function post(url: string, fields: Record<string, string | number>, seconds = 60): Promise<Record<string, unknown>> {
  const body = new URLSearchParams();
  Object.entries(fields).forEach(([name, value]) => body.set(name, String(value)));
  const stop = new AbortController();
  const timer = window.setTimeout(() => stop.abort(), seconds * 1000);
  try {
    const answer = await fetch(url, { method: "POST", body, signal: stop.signal, credentials: "same-origin" });
    return JSON.parse(await answer.text());
  } finally {
    window.clearTimeout(timer);
  }
}

const pause = (ms: number) => new Promise((done) => window.setTimeout(done, ms));

/** What the screen shows about the pace. */
export interface Pace {
  level: number; // 0 fast … 3 very gentle, as in Kooch_Pace.
  answer: number | null; // Seconds the site needs to answer a visitor.
  waiting: number; // Seconds until the next try, after the host refused a request.
}

/** Share of the time spent working, per level; the rest belongs to the visitors. */
const SHARE = [0.85, 0.55, 0.3, 0.15];

/** Slowest answer of the site (seconds) at which a level is still right. */
const ANSWERS = [0.35, 0.9, 2];

/**
 * Ask for one step after another until the job says it is over, as fast as the host can bear.
 *
 * Every step tells how the host is doing without one extra request: the time it took, minus the time the
 * server worked, is how long WordPress needs to start and get its turn, just as for a visitor. A slow answer
 * means longer rests. They are taken here, between two requests, so that no PHP process is held meanwhile.
 * A lost request (hosts cut long ones) is asked again after a pause, with shorter steps from then on.
 */
export async function work<T extends { level?: number; spent?: number }>(
  ask: Ask,
  fields: Record<string, string | number>,
  seen: (step: T) => boolean,
  { asset, show, stopped = () => false }: { asset?: string; show: (pace: Pace) => void; stopped?: () => boolean },
): Promise<void> {
  let longest = 8;
  let level = 1;
  let lost = 0;
  let answer: number | null = null;

  // Way of the network alone, from a file that needs no PHP: a far visitor must not look like a slow host.
  let way = 0;
  if (asset) {
    const start = performance.now();
    way = await fetch(asset, { method: "HEAD", cache: "no-store" }).then(() => (performance.now() - start) / 1000, () => 0);
  }

  const rest = async (seconds: number) => {
    for (const end = performance.now() + seconds * 1000; performance.now() < end && !stopped(); ) {
      await pause(Math.min(400, end - performance.now()));
    }
  };

  while (!stopped()) {
    show({ level, answer, waiting: 0 });
    const start = performance.now();
    let step: T | null;
    try {
      step = await ask<T | null>("step", { ...fields, seconds: Math.min(longest, level ? 3 : 8), level });
    } catch (error) {
      if (error instanceof Refused || ++lost > 10) {
        throw error instanceof Refused ? error : new Error("هاست چند دقیقه است پاسخ نمی‌دهد. کمی بعد «ادامه» را بزنید؛ کار از همان‌جا دنبال می‌شود.");
      }
      longest = Math.max(1, Math.floor(longest / 2));
      level = Math.min(3, level + 1);
      for (let left = Math.min(30, 2 ** lost); left > 0 && !stopped(); left--) {
        show({ level, answer, waiting: left });
        await pause(1000);
      }
      continue;
    }
    if (step === null) {
      await pause(1200); // The step before this one is still running on the server.
      continue;
    }
    lost = 0;
    if (seen(step)) {
      return;
    }
    const took = (performance.now() - start) / 1000;
    answer = Math.max(0, took - (step.spent ?? took) - way);
    const wanted = ANSWERS.filter((limit) => answer! > limit).length;
    level = Math.max(wanted, level - 1); // Slow down at once, speed up one level at a time.
    const share = SHARE[Math.max(level, step.level ?? 0)];
    show({ level, answer, waiting: 0 });
    await rest(Math.min(25, took * (1 / share - 1)));
  }
}
