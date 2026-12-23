// Adapted from Tarhak's «animated-donut-chart» (tarhak.ir).
import { motion, useReducedMotion } from "motion/react";
import { useState } from "react";
import { fa, size } from "../lib/format";

const RADIUS = 72;
const ROUND = 2 * Math.PI * RADIUS;
const GAP = 4;

export function Donut({ parts }: { parts: Array<{ label: string; value: number; color: string }> }) {
  const still = useReducedMotion();
  const [active, setActive] = useState<string | null>(null);
  const shown = parts.filter((part) => part.value > 0);
  const total = shown.reduce((sum, part) => sum + part.value, 0) || 1;
  let start = 0;
  const arcs = shown.map((part) => {
    const length = Math.max(2, (part.value / total) * (ROUND - GAP * shown.length));
    const arc = { ...part, length, start };
    start += length + GAP;
    return arc;
  });
  const picked = shown.find((part) => part.label === active);
  return (
    <div className="kc-donut">
      <div className="kc-donut-ring">
        <svg viewBox="0 0 200 200" role="img" aria-label={`حجم کل ${size(total)}`}>
          <g transform="rotate(-90 100 100)" fill="none">
            {arcs.map((arc, i) => (
              <motion.circle
                key={arc.label}
                cx="100"
                cy="100"
                r={RADIUS}
                stroke={arc.color}
                strokeWidth={active === arc.label ? 30 : 26}
                strokeDashoffset={-arc.start}
                initial={still ? false : { strokeDasharray: `0 ${ROUND}` }}
                animate={{ strokeDasharray: `${arc.length} ${ROUND}`, opacity: active && active !== arc.label ? 0.3 : 1 }}
                transition={{ strokeDasharray: { duration: 0.6, delay: i * 0.1, ease: [0.22, 1, 0.36, 1] }, opacity: { duration: 0.2 } }}
              />
            ))}
          </g>
        </svg>
        <p>
          <strong>{size(picked ? picked.value : total)}</strong>
          <span>{picked ? picked.label : "کل سایت"}</span>
        </p>
      </div>
      <ul>
        {shown.map((part) => (
          <li key={part.label} onPointerEnter={() => setActive(part.label)} onPointerLeave={() => setActive(null)}>
            <i style={{ background: part.color }} />
            <span>{part.label}</span>
            <b>{size(part.value)}</b>
            <small>{part.value / total < 0.01 ? "کمتر از ۱" : fa(Math.round((part.value / total) * 100))}٪</small>
          </li>
        ))}
      </ul>
    </div>
  );
}
