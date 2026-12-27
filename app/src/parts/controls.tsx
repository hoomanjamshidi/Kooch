import { animate, motion, useMotionValue, useReducedMotion, useTransform } from "motion/react";
import { useEffect, useState, type ButtonHTMLAttributes, type InputHTMLAttributes, type ReactNode } from "react";
import { copy, fa } from "../lib/format";
import { Icon } from "./icons";

/** Switch with a springy thumb, after Tarhak's «animated-switches» (tarhak.ir). */
export function Switch({ on, change, label, hint, disabled = false }: { on: boolean; change: (on: boolean) => void; label: ReactNode; hint?: ReactNode; disabled?: boolean }) {
  const still = useReducedMotion();
  return (
    <label className="kc-switch">
      <input type="checkbox" role="switch" checked={on} disabled={disabled} onChange={(event) => change(event.target.checked)} />
      <span className="kc-track" aria-hidden="true">
        <motion.i initial={false} animate={{ x: on ? -20 : 0, scaleX: still ? 1 : [1.18, 1] }} transition={still ? { duration: 0 } : { type: "spring", stiffness: 500, damping: 32, mass: 0.75 }} />
      </span>
      <span className="kc-switch-text">
        <b>{label}</b>
        {hint && <small>{hint}</small>}
      </span>
    </label>
  );
}

/** Number that counts up to its value, after Tarhak's «number-ticker» (tarhak.ir). */
export function Ticker({ value }: { value: number }) {
  const still = useReducedMotion();
  const now = useMotionValue(still ? value : 0);
  const text = useTransform(now, (part) => fa(Math.round(part)));
  useEffect(() => {
    // A timed run, not a spring: it must stop on the exact number.
    const run = animate(now, value, { duration: still ? 0 : 1.1, ease: [0.22, 1, 0.36, 1] });
    return () => run.stop();
  }, [now, value, still]);
  return <motion.span className="kc-num">{text}</motion.span>;
}

export function Button({ kind = "main", busy = false, children, ...rest }: { kind?: "main" | "soft" | "plain" | "bad"; busy?: boolean } & ButtonHTMLAttributes<HTMLButtonElement>) {
  return (
    <button type="button" {...rest} className={`kc-btn is-${kind} ${busy ? "is-busy" : ""}`} disabled={busy || rest.disabled}>
      {children}
    </button>
  );
}

/** Copies a text. «whole» writes the label on the button, for one that does not stand beside its text. */
export function CopyButton({ text, label, whole = false }: { text: string; label: string; whole?: boolean }) {
  const [done, setDone] = useState(false);
  return (
    <button type="button" className="kc-copy" aria-label={label} onClick={() => copy(text).then(() => { setDone(true); window.setTimeout(() => setDone(false), 1600); })}>
      <Icon name={done ? "check" : "copy"} size={18} />
      <span aria-live="polite">{done ? "کپی شد" : whole ? label : "کپی"}</span>
    </button>
  );
}

export function Field({ label, hint, secret = false, ...rest }: { label: string; hint?: string; secret?: boolean } & InputHTMLAttributes<HTMLInputElement>) {
  const [shown, setShown] = useState(false);
  return (
    <label className="kc-field">
      <span>{label}</span>
      <span className="kc-input">
        <input dir="ltr" autoComplete="off" autoCapitalize="none" spellCheck={false} {...rest} type={secret && !shown ? "password" : "text"} />
        {secret && <button type="button" aria-label={shown ? "پنهان کردن رمز" : "نمایش رمز"} aria-pressed={shown} onClick={() => setShown(!shown)}><Icon name="eye" /></button>}
      </span>
      {hint && <small>{hint}</small>}
    </label>
  );
}

export function Notice({ kind, title, children }: { kind: "bad" | "warn"; title?: string; children: ReactNode }) {
  return (
    <div className={`kc-notice is-${kind}`} role={kind === "bad" ? "alert" : undefined}>
      <Icon name="alert" />
      <div>
        {title && <b>{title}</b>}
        {children}
      </div>
    </div>
  );
}

export function More({ title, children }: { title: string; children: ReactNode }) {
  return (
    <details className="kc-more">
      <summary><Icon name="chevron" size={18} />{title}</summary>
      <div>{children}</div>
    </details>
  );
}

/** A button that asks once more before it does something that cannot be undone. */
export function Sure({ label, question, yes, act, busy = false }: { label: ReactNode; question: ReactNode; yes: string; act: () => void; busy?: boolean }) {
  const [asked, setAsked] = useState(false);
  if (!asked) {
    return <Button kind="plain" busy={busy} onClick={() => setAsked(true)}>{label}</Button>;
  }
  return (
    <div className="kc-sure" role="group">
      <p>{question}</p>
      <Button kind="bad" busy={busy} onClick={act}>{yes}</Button>
      <Button kind="plain" disabled={busy} onClick={() => setAsked(false)}>نه</Button>
    </div>
  );
}

/** The few steps of a screen, with the present one marked. */
export function Steps({ names, now }: { names: string[]; now: number }) {
  return (
    <ol className="kc-steps">
      {names.map((name, i) => (
        <li key={name} className={i < now ? "is-done" : ""} aria-current={i === now ? "step" : undefined}>
          <i>{i < now ? <Icon name="check" size={14} /> : fa(i + 1)}</i>
          {name}
        </li>
      ))}
    </ol>
  );
}
