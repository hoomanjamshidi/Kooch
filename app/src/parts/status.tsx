// Adapted from Tarhak's «status-mark» (tarhak.ir): idle ring → progress arc → tick, sign or cross.
import { useReducedMotion } from "motion/react";
import { type ReactNode } from "react";
import { fa } from "../lib/format";
import { type Pace } from "../lib/request";

export type Status = "wait" | "run" | "ok" | "warn" | "bad";

const SPOKEN: Record<Status, string> = { wait: "در انتظار", run: "در حال انجام", ok: "انجام شد", warn: "توجه", bad: "ایراد دارد" };
const ROUND = 2 * Math.PI * 9;

export function Mark({ status, progress }: { status: Status; progress?: number }) {
  const still = useReducedMotion();
  const share = status === "run" ? progress ?? 0.68 : 1;
  return (
    <svg className={`kc-mark is-${status} ${status === "run" && progress === undefined && !still ? "is-spinning" : ""}`} viewBox="0 0 24 24" role="img" aria-label={SPOKEN[status]}>
      <circle className="kc-mark-disc" cx="12" cy="12" r="9" />
      <circle className="kc-mark-ring" cx="12" cy="12" r="9" strokeDasharray={status === "wait" ? "2 3.650" : `${share * ROUND} ${ROUND}`} transform="rotate(-90 12 12)" />
      {status === "ok" && <path d="M7.8 12.3 10.7 15.2 16.3 9.2" />}
      {status === "warn" && <path d="M12 7.500v5.200m0 3.100v.1" />}
      {status === "bad" && <path d="m9 9 6 6m0-6-6 6" />}
    </svg>
  );
}

/** A list of things being done or checked. */
export function Tasks({ items }: { items: Array<{ status: Status; title: string; text?: ReactNode; progress?: number }> }) {
  return (
    <ul className="kc-tasks">
      {items.map((item) => (
        <li key={item.title} className={`is-${item.status}`}>
          <Mark status={item.status} progress={item.progress} />
          <div>
            <b>{item.title}</b>
            {item.text && <span>{item.text}</span>}
          </div>
        </li>
      ))}
    </ul>
  );
}

const PACES = ["با سرعت کامل؛ هاست جا دارد", "با سرعت متعادل", "آهسته، تا فشار روی هاست کم بماند", "خیلی آهسته؛ هاست شلوغ یا کم‌توان است"];

/** The present pace, and why. */
export function PaceLine({ pace, watched }: { pace: Pace; watched: boolean }) {
  return (
    <div className="kc-pace">
      <span className="kc-pace-bars" aria-hidden="true">
        {[3, 2, 1, 0].map((bar) => <i key={bar} className={bar >= pace.level ? "is-on" : ""} />)}
      </span>
      <div>
        <b>{pace.waiting ? `هاست این درخواست را رد کرد؛ ${fa(pace.waiting)} ثانیهٔ دیگر دوباره` : PACES[pace.level]}</b>
        {watched && (
          <span>
            {pace.answer === null
              ? "سرعت پاسخ سایت سنجیده می‌شود تا برای بازدیدکننده‌ها کند نشود."
              : `سایت الان در ${pace.answer.toLocaleString("fa-IR", { maximumFractionDigits: 1, minimumFractionDigits: 1 })} ثانیه به بازدیدکننده پاسخ می‌دهد.`}
          </span>
        )}
      </div>
    </div>
  );
}
