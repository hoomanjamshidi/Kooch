// The ticket: paper, perforation, notches and the tear follow Tarhak's «ticket-tear» (tarhak.ir), redrawn sideways.
import { motion, useReducedMotion } from "motion/react";
import { type ReactNode } from "react";
import { domain } from "../lib/format";
import { Bird } from "./icons";

export function Ticket({ children, stub, over, torn = false }: { children: ReactNode; stub?: ReactNode; over?: ReactNode; torn?: boolean }) {
  const still = useReducedMotion();
  return (
    <section className={`kc-ticket ${torn ? "is-torn" : ""}`}>
      <div className="kc-ticket-main">{children}</div>
      <motion.div
        className="kc-ticket-stub"
        initial={false}
        animate={torn ? { rotate: -1.6, x: -10, y: 5 } : { rotate: 0, x: 0, y: 0 }}
        transition={still ? { duration: 0 } : { type: "spring", stiffness: 210, damping: 13, delay: 0.35 }}
      >
        {stub}
      </motion.div>
      {over && <div className="kc-ticket-over">{over}</div>}
    </section>
  );
}

/** «From → to» line of a ticket. */
export function Route({ name, from, to }: { name: string; from: string; to?: string }) {
  return (
    <div className="kc-route">
      <div>
        <small>{name}</small>
        <b dir="ltr">{domain(from)}</b>
      </div>
      <span className="kc-route-line" aria-hidden="true"><Bird /></span>
      <div>
        <small>خانهٔ تازه</small>
        {to ? <b dir="ltr">{domain(to)}</b> : <b className="is-open">هر دامنه‌ای</b>}
      </div>
    </div>
  );
}

/** Small «label: value» facts of a ticket. */
export function Facts({ items }: { items: Array<[string, ReactNode]> }) {
  return (
    <dl className="kc-facts">
      {items.map(([label, value]) => (
        <div key={label}>
          <dt>{label}</dt>
          <dd>{value}</dd>
        </div>
      ))}
    </dl>
  );
}

/** Bars drawn from the ticket's id, so every ticket looks different. */
export function Barcode({ seed }: { seed: string }) {
  return (
    <span className="kc-barcode" aria-hidden="true">
      {Array.from({ length: 34 }, (_, i) => (
        <i key={i} style={{ width: 1 + ((seed.charCodeAt(i % seed.length) * (i + 3)) % 4) }} />
      ))}
    </span>
  );
}
