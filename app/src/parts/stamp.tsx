// Adapted from Tarhak's «stamp-approve» (tarhak.ir): the stamp comes down once by itself when the site has arrived.
import { motion, useReducedMotion } from "motion/react";
import { useEffect, useState } from "react";

function Seal({ ink }: { ink: boolean }) {
  const line = ink ? "#d8431f" : "rgba(255,255,255,.65)";
  return (
    <svg viewBox="0 0 100 100" aria-hidden="true">
      {ink && (
        <filter id="kc-ink" x="-15%" y="-15%" width="130%" height="130%">
          <feTurbulence type="fractalNoise" baseFrequency="1.1" numOctaves="2" result="n" />
          <feDisplacementMap in="SourceGraphic" in2="n" scale="1.6" />
        </filter>
      )}
      <g fill="none" stroke={line} filter={ink ? "url(#kc-ink)" : undefined}>
        <circle cx="50" cy="50" r="44" strokeWidth="3" />
        <circle cx="50" cy="50" r="37" strokeWidth="1.2" strokeDasharray="2.5 3" />
      </g>
      <text x="50" y="58" textAnchor="middle" fill={ink ? line : "#fff"} fontSize="25" fontWeight="900">رسید</text>
    </svg>
  );
}

export function Stamp() {
  const still = useReducedMotion();
  const [phase, setPhase] = useState<"up" | "down" | "done">(still ? "done" : "up");
  useEffect(() => {
    if (still) return;
    const timers = [window.setTimeout(() => setPhase("down"), 700), window.setTimeout(() => setPhase("done"), 1250)];
    return () => timers.forEach(window.clearTimeout);
  }, [still]);
  return (
    <div className="kc-stamp" role="img" aria-label="رسید">
      {phase !== "up" && <motion.div className="kc-imprint" initial={{ opacity: 0 }} animate={{ opacity: 0.92 }} transition={{ delay: 0.2, duration: 0.05 }}><Seal ink /></motion.div>}
      {!still && (
        <motion.div
          className="kc-stamp-tool"
          initial={{ y: -120, opacity: 0, rotate: -10 }}
          animate={phase === "up" ? { y: -90, opacity: 1, rotate: -10 } : phase === "down" ? { y: 0, opacity: 1, rotate: -12 } : { y: -130, opacity: 0, rotate: 4 }}
          transition={phase === "down" ? { duration: 0.2, ease: [0.75, 0.05, 0.95, 0.4] } : { type: "spring", stiffness: 240, damping: 22 }}
        >
          <i /><b /><div><Seal ink={false} /></div>
        </motion.div>
      )}
    </div>
  );
}
