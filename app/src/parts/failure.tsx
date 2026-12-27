import type { ReactNode } from "react";
import { report, type About, type Problem } from "../lib/report";
import { CopyButton, Notice } from "./controls";

/** Who is speaking in the error report, and what must not be in it. */
export interface Source {
  side: string;
  about: About;
  secrets: () => string[];
}

const ISSUES = "https://github.com/hoomanjamshidi/Kooch/issues/new";

/** Copies the error report. It goes to a public page, so the owner is asked to read it once more. */
export function ReportCopy({ problem, from }: { problem: Problem; from: Source }) {
  return (
    <div className="kc-report">
      <CopyButton text={report(from.side, problem, from.about, from.secrets())} label="کپی گزارش خطا" whole />
      <small>
        نسخه‌ها، مرحله و متن خطا؛ نشانی سایت، نام بسته و مشخصات پایگاه داده از آن حذف می‌شود. پیش از گذاشتن در <a href={ISSUES} target="_blank" rel="noopener noreferrer">Issues گیت‌هاب</a> یک بار بخوانیدش، چون آنجا عمومی است.
      </small>
    </div>
  );
}

/** Refusals that are no error: a login that has run out, a wrong password, something typed wrong, a pause after five passwords. */
const USUAL = [401, 403, 422, 429];

/** An error that has stopped something, with a report to copy. */
export function Failure({ title, problem, from, children }: { title?: string; problem: Problem; from: Source; children?: ReactNode }) {
  return (
    <Notice kind="bad" title={title}>
      <p>{problem.text}</p>
      {children}
      {!USUAL.includes(problem.code) && <ReportCopy problem={problem} from={from} />}
    </Notice>
  );
}
