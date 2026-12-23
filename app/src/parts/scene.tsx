import { motion, useReducedMotion } from "motion/react";
import { type ReactNode } from "react";
import { fa } from "../lib/format";
import { Bird, Logo } from "./icons";

/** Places of the flock behind its leader, in percent of the scene: a loose V. */
const FLOCK = [
  [0, 0], [2.6, -5], [2.9, 5.5], [5.4, -9], [5.9, 10], [8.3, -12.5], [9, 15],
];

/** Height of the flight path over the ground at a share of the way. */
const height = (way: number) => 60 - 10 * Math.sin(Math.PI * way);

function Tent({ side, up }: { side: "from" | "to"; up: boolean }) {
  return (
    <motion.svg className={`kc-tent kc-tent-${side}`} viewBox="0 0 64 34" aria-hidden="true" initial={false} animate={{ scaleY: up ? 1 : 0, opacity: up ? 1 : 0 }} transition={{ type: "spring", stiffness: 260, damping: 18 }}>
      <path d="M2 32 14 9q9 5 18-6 9 11 18 6l12 23Z" fill="#14204a" />
      <path d="M8.5 20.500h47l1.6 3.200H6.900Z" fill="#f0603a" />
      <path d="M27 32l5-14 5 14Z" fill="#ffc54a" />
    </motion.svg>
  );
}

/**
 * The scene on top of both screens: a flock flies from the old home to the new one, over the mountains.
 * The way it has flown is the progress of the job.
 */
export function Scene({ from, to, progress, children }: { from: string; to: string; progress: number; children: ReactNode }) {
  const still = useReducedMotion();
  const arrived = progress >= 1;
  return (
    <header className="kc-scene">
      <svg className="kc-land" viewBox="0 0 1200 400" preserveAspectRatio="xMidYMax slice" aria-hidden="true">
        <defs>
          <linearGradient id="kc-sky" x1="0" y1="0" x2="0" y2="1">
            <stop offset="0" stopColor="#a9c3f8" />
            <stop offset=".55" stopColor="#dfe8fe" />
            <stop offset=".85" stopColor="#ffe6d2" />
          </linearGradient>
        </defs>
        <rect width="1200" height="400" fill="url(#kc-sky)" />
        <circle cx="188" cy="206" r="44" fill="#ff9d73" />
        <path d="M0 310 96 236l70 44 118-86 92 74 104-58 116 72 124-94 88 66 110-78 122 88 88-52 72 46v142H0Z" fill="#b7c7f3" />
        <path d="M0 342 124 262l92 58 132-92 108 86 96-48 128 70 116-88 112 74 98-60 120 72 74-44v110H0Z" fill="#7f97e2" />
        {/* Sides that face the sun */}
        <path d="m124 262-64 41 27-8 12 17 17-26Zm224-34-79 55 32-10 12 19 21-31Zm448 20-70 53 28-10 14 19 18-32Zm210 14-56 34 24-6 12 16 12-22Z" fill="#b3c3f4" />
        <path d="M0 304c140-18 260-2 430 38s330 26 480-4 200-36 290-32v94H0Z" fill="#3a55c4" />
        <path d="M0 378c190-22 372-14 560-2s400 8 640-12v36H0Z" fill="#22349c" />
      </svg>

      <div className="kc-brand"><Logo />کوچ</div>
      <div className="kc-scene-text">{children}</div>

      <div className="kc-flight" aria-hidden="true">
        {FLOCK.map(([behind, off], i) => {
          const way = Math.min(1, Math.max(0, progress)) * 0.74 + 0.13;
          return (
            <motion.span
              key={i}
              className={`kc-flyer ${i ? "" : "is-first"}`}
              style={{ animationDelay: `${-i * 0.37}s` }}
              initial={false}
              animate={{ left: `${100 - way * 100 + behind}%`, top: `${height(way) + off * (arrived ? 0.5 : 1)}%` }}
              transition={still ? { duration: 0 } : { duration: progress ? 1.6 : 0.8, ease: "easeInOut", delay: i * 0.05 }}
            >
              <Bird />
            </motion.span>
          );
        })}
      </div>

      <div className="kc-homes">
        <div>
          <Tent side="from" up={!arrived} />
          <small>مبدا</small>
          <b dir="ltr">{from}</b>
        </div>
        <div>
          <Tent side="to" up={arrived} />
          <small>مقصد</small>
          <b dir={to.includes(".") || to.includes(":") ? "ltr" : undefined}>{to}</b>
        </div>
      </div>
    </header>
  );
}

/** Big percentage shown in the scene while a job runs. */
export function Percent({ value, label }: { value: number; label: string }) {
  const whole = Math.min(100, Math.floor(value * 100));
  return (
    <div className="kc-percent" role="progressbar" aria-valuemin={0} aria-valuemax={100} aria-valuenow={whole} aria-label={label}>
      <strong>{fa(whole)}<i>٪</i></strong>
      <p>{label}</p>
    </div>
  );
}
