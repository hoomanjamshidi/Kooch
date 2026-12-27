import { motion, MotionConfig } from "motion/react";
import { useEffect, useRef, useState, type FormEvent } from "react";
import { createRoot } from "react-dom/client";
import { domain, fa, mailbox, size } from "./lib/format";
import type { About, Problem } from "./lib/report";
import { post, problemOf, Refused, work, type Ask, type Pace } from "./lib/request";
import { Button, Field, More, Notice, Steps, Sure, Switch, Ticker } from "./parts/controls";
import { Failure, ReportCopy, type Source } from "./parts/failure";
import { Icon } from "./parts/icons";
import { Percent, Scene } from "./parts/scene";
import { Stamp } from "./parts/stamp";
import { PaceLine, Tasks, type Status } from "./parts/status";
import { Barcode, Facts, Route, Ticket } from "./parts/ticket";
import "./kooch.css";
import "./installer.css";

interface Site {
  name: string;
  url: string;
  counts: Array<[string, number]>;
  files: number;
  bytes: number;
  hidden: boolean;
}

interface Report {
  url: string;
  from: string;
  name: string;
  tables: number;
  rows: number;
  files: number;
  changed: number;
  seconds: number;
  left: Record<string, number>;
  short: Record<string, [number, number]>;
  dropped: Record<string, number>;
  notes: string[];
  aside: string[];
  pages: Array<[string, string]>;
  reminders: string[];
  off: Array<{ file: string; name: string; why: string }>;
  htaccess: string;
  hosts: string[];
  unify: boolean;
  loosened: boolean;
}

type Check = [Status, string, string];

interface Look {
  key?: string;
  phase: Phase;
  url: string;
  file: string;
  site: Site | null;
  checks: Check[];
  report?: Report;
  form: { make: boolean; name: string; user: string; host: string; url: string } | null;
}

/** What is in the database that was tried. «seal» stands for exactly these tables: «start» deletes nothing else. */
interface Found {
  checks: Check[];
  tables: string[];
  sites: string[];
  own: boolean; // One of the sites is the one that was packed.
  seal: string;
}

type Phase = "new" | "database" | "files" | "settings" | "done" | "reset";

interface Step {
  phase: Phase;
  progress: number;
  table: string;
  rows: [number, number];
  files: [number, number];
  level?: number;
  report?: Report;
}

const { host, locked, about } = (window as unknown as { KOOCH: { host: string; locked: boolean; about: About } }).KOOCH;
const memory = "kooch-key";
const secret = "kooch-secret"; // Password of the package: kept in this tab only, never on the host.

const ask: Ask = async <T,>(what: string, fields = {}, seconds = 60) => {
  const answer = await post(location.pathname, { do: what, key: sessionStorage.getItem(memory) ?? "", secret: sessionStorage.getItem(secret) ?? "", ...fields }, seconds);
  if (!answer.ok) {
    throw new Refused((answer.error as string) || "اینستالر این درخواست را نپذیرفت.", (answer.code as number) || 0);
  }
  return (answer.data ?? null) as T;
};

const STAGES: Record<Phase, string> = {
  new: "بررسی هاست",
  database: "جابه‌جایی، پایگاه داده",
  files: "جابه‌جایی، فایل‌ها",
  settings: "جابه‌جایی، تنظیمات",
  done: "پایان نصب",
  reset: "شروع از نو",
};

/** What the error report must not hold: names of the package, both addresses, and what was typed into the forms. */
const hidden = new Set([host, location.host, location.hostname]);
const hide = (...values: Array<string | undefined>) => values.forEach((value) => value && hidden.add(value));
const source: Source = { side: "اینستالر در هاست تازه", about, secrets: () => [...hidden, sessionStorage.getItem(secret) ?? ""] };

function App() {
  const [look, setLook] = useState<Look | null>(null);
  const [step, setStep] = useState<Step | null>(null);
  const [report, setReport] = useState<Report | null>(null);
  const [error, setError] = useState<Problem | null>(null);
  const [pace, setPace] = useState<Pace>({ level: 1, answer: null, waiting: 0 });
  const [busy, setBusy] = useState(() => !locked || !!sessionStorage.getItem(memory));
  const [undoing, setUndoing] = useState(false);
  const [checked, setChecked] = useState(false); // The owner has seen the checks and gone on.
  const top = useRef<HTMLDivElement>(null);
  const halt = useRef(false);

  const run = async (from: Phase) => {
    let at = from;
    setError(null);
    setBusy(true);
    halt.current = false;
    try {
      await work<Step>(ask, {}, (next) => {
        setStep(next);
        at = next.phase;
        if (next.phase === "done") setReport(next.report!);
        return next.phase === "done";
      }, { show: setPace, stopped: () => halt.current });
    } catch (problem) {
      setError(problemOf(problem, STAGES[at]));
    }
    setBusy(false);
  };

  /** Take away what was installed and come back to the form. */
  const startOver = async () => {
    halt.current = true; // The running step ends first: the server does one thing at a time.
    setUndoing(true);
    setError(null);
    try {
      for (;;) {
        const next = await ask<Look & { done: boolean }>("reset", { seconds: 5 }, 90);
        if (next.done) {
          setStep(null);
          setReport(null);
          setLook(next);
          break;
        }
      }
    } catch (problem) {
      setError(problemOf(problem, STAGES.reset, "پاسخی از هاست نیامد. «شروع از نو» را دوباره بزنید."));
    }
    setUndoing(false);
    top.current?.scrollIntoView({ behavior: "smooth" });
  };

  const enter = (next: Look) => {
    hide(next.file, next.site?.url, next.site ? domain(next.site.url) : undefined, next.form?.name, next.form?.user, next.form?.host, next.form?.url);
    setLook(next);
    if (next.phase === "reset") startOver();
    else if (next.phase === "done") setReport(next.report!);
    else if (next.phase !== "new") run(next.phase); // The tab was closed on the way: go on by itself.
  };

  useEffect(() => {
    const first = sessionStorage.getItem(memory) ? ask<Look>("look") : Promise.reject();
    first
      .then(enter, () => {
        sessionStorage.removeItem(memory);
        return locked ? undefined : open(""); // No password: straight in.
      })
      .finally(() => setBusy(false));
  }, []);

  useEffect(() => {
    if ((!step || report) && !undoing) return;
    const stay = (event: BeforeUnloadEvent) => event.preventDefault();
    window.addEventListener("beforeunload", stay);
    return () => window.removeEventListener("beforeunload", stay);
  }, [step, report, undoing]);

  const open = async (code: string) => {
    setError(null);
    setBusy(true);
    try {
      const next = await ask<Look>("open", { code, secret: code });
      sessionStorage.setItem(memory, next.key!);
      sessionStorage.setItem(secret, code);
      enter(next);
    } catch (problem) {
      setError(problemOf(problem, "باز کردن بسته", "پاسخی از هاست نیامد. اینترنت را بررسی کنید و دوباره امتحان کنید."));
    }
    setBusy(false);
  };

  const started = (first: Step) => {
    setStep(first);
    top.current?.scrollIntoView({ behavior: "smooth" });
    run(first.phase);
  };

  const site = look?.site;
  const now = report ? 4 : step ? 3 : checked ? 2 : look ? 1 : 0;
  return (
    <MotionConfig reducedMotion="user">
      <div ref={top}>
        <Scene from={report ? domain(report.from) : site ? domain(site.url) : "سایت مبدا"} to={report ? domain(report.url) : host} progress={undoing ? 0 : report ? 1 : step?.progress ?? 0}>
          {undoing ? (
            <>
              <h1>در حال برگشت به نقطهٔ شروع</h1>
              <p>فایل‌ها و جدول‌هایی که کوچ ساخته پاک می‌شوند. فایل زیپ و اینستالر می‌مانند.</p>
            </>
          ) : step && !report ? (
            <Percent value={step.progress} label={step.phase === "database" ? "پایگاه داده جابه‌جا می‌شود" : step.phase === "files" ? "فایل‌ها سر جایشان می‌روند" : "آخرین تنظیم‌ها"} />
          ) : (
            <>
              <Steps names={[...(locked ? ["رمز"] : []), "پیش‌نیازها", "پایگاه داده", "جابه‌جایی", "پایان"]} now={locked ? now : Math.max(0, now - 1)} />
              <h1>{report ? "به خانهٔ تازه رسید" : checked ? "سایت کجا بنشیند؟" : look ? "اول پیش‌نیازها را ببینیم" : "به خانهٔ تازه خوش آمدید"}</h1>
              <p>{report ? `${report.name} با همهٔ اطلاعاتش روی دامنهٔ تازه است.` : checked ? "پایگاه داده و نشانی تازهٔ سایت را مشخص کنید. اتصال پیش از شروع بررسی می‌شود." : look ? "هاست مورد به مورد بررسی شد. چیزی که ایراد داشته باشد، همین‌جا راه درست کردنش را می‌بینید." : "این اینستالر سایت شما را از فایل زیپ کنارش بیرون می‌آورد و روی همین دامنه بالا می‌برد."}</p>
            </>
          )}
        </Scene>
        <main className="kc-page">
          {undoing ? (
            <section className="kc-card"><Tasks items={[{ status: "run", title: "پاک کردن نصب نیمه‌کاره", text: "این صفحه را باز نگه دارید." }]} /></section>
          ) : report ? (
            <Done report={report} setReport={setReport} startOver={startOver} />
          ) : !look ? (
            <>
              <Ticket stub={<div className="kc-stub-act"><Barcode seed={host} /><p>{locked ? "رمز روی بلیت همین بسته، در صفحهٔ «کوچ» سایت مبدا نوشته شده است." : "فایل زیپ و هاست بررسی می‌شوند."}</p></div>}>
                {locked ? <Password busy={busy} open={open} /> : <div className="kc-code"><Tasks items={[{ status: busy ? "run" : "bad", title: busy ? "در حال باز کردن بسته" : "بسته باز نشد" }]} />{!busy && <Button kind="soft" onClick={() => open("")}>دوباره</Button>}</div>}
              </Ticket>
              {error && <Failure problem={error} from={source} />}
            </>
          ) : (
            <>
              {site && (
                <Ticket stub={<div className="kc-stub-act"><Barcode seed={site.url} /><p>{fa(site.files)} فایل، {size(site.bytes)}</p></div>}>
                  <Route name={site.name} from={site.url} to={`https://${host}`} />
                  <Facts items={site.counts.map(([label, count]) => [label, <Ticker key={label} value={count} />])} />
                </Ticket>
              )}
              {error && (
                <Failure title="کار متوقف شد" problem={error} from={source}>
                  {step && <Button kind="soft" onClick={() => run(step.phase)}>ادامه</Button>}
                </Failure>
              )}
              {step ? <Moving step={step} stopped={error !== null} pace={pace} startOver={startOver} /> : checked && !look.checks.some(([level]) => level === "bad") ? <Prepare look={look} back={() => setChecked(false)} started={started} /> : <Checks look={look} again={() => ask<Look>("look").then(setLook)} next={() => { setChecked(true); top.current?.scrollIntoView({ behavior: "smooth" }); }} />}
            </>
          )}
        </main>
      </div>
    </MotionConfig>
  );
}

/** Password of a locked package. */
function Password({ busy, open }: { busy: boolean; open: (code: string) => void }) {
  const [text, setText] = useState("");
  return (
    <form className="kc-code" onSubmit={(event) => { event.preventDefault(); open(text); }}>
      <h2>رمز بسته را وارد کنید</h2>
      <div className="kc-inline">
        <Field label="رمز" placeholder="xxxx-xxxx-xxxx-xxxx" autoFocus required value={text} onChange={(event) => setText(event.target.value)} />
        <Button type="submit" busy={busy}>باز کردن</Button>
      </div>
    </form>
  );
}

const rows = (checks: Check[]) => checks.map(([status, title, text]) => ({ status, title, text }));

/** First stage: everything the host needs, item by item. */
function Checks({ look, again, next }: { look: Look; again: () => Promise<unknown>; next: () => void }) {
  const [busy, setBusy] = useState(false);
  const count = (level: Status) => look.checks.filter(([status]) => status === level).length;
  const [bad, warn] = [count("bad"), count("warn")];
  return (
    <motion.section className="kc-card" initial={{ opacity: 0, y: 14 }} animate={{ opacity: 1, y: 0 }}>
      <h2>{bad ? `${fa(bad)} مورد باید درست شود` : warn ? "می‌شود نصب کرد؛ هشدارها را هم ببینید" : "هاست آماده است"}</h2>
      <p className="kc-quiet">{bad ? "این موارد را در پنل هاست درست کنید و «دوباره بررسی کن» را بزنید." : `${fa(count("ok"))} مورد از ${fa(look.checks.length)} مورد درست است.`}</p>
      <div className="kc-checks"><Tasks items={rows(look.checks)} /></div>
      <div className="kc-acts">
        <Button onClick={next} disabled={bad > 0}>ادامه: پایگاه داده</Button>
        <Button kind="soft" busy={busy} onClick={() => { setBusy(true); again().finally(() => setBusy(false)); }}>دوباره بررسی کن</Button>
      </div>
    </motion.section>
  );
}

/** Second stage: the database is tried first; the address and the start come after it answers. */
function Prepare({ look, back, started }: { look: Look; back: () => void; started: (first: Step) => void }) {
  const [form, setForm] = useState({ name: look.form?.name ?? "", user: look.form?.user ?? "", pass: "", host: look.form?.host ?? "localhost", url: look.form?.url ?? look.url });
  const [make, setMake] = useState(look.form?.make ?? false);
  const [emails, setEmails] = useState(false);
  const [visible, setVisible] = useState(true);
  const [unify, setUnify] = useState(true);
  const [found, setFound] = useState<Found | null>(null);
  const [drop, setDrop] = useState(false);
  const [error, setError] = useState<Problem | null>(null);
  const [busy, setBusy] = useState(false);
  const named = /^https?:\/\/[^/:]*[a-z][^/:]*\.[^/:]+(?:\/|$)/i.test(form.url); // A real domain, not an IP address or «localhost».
  const ready = found !== null && found.checks.every(([status]) => status !== "bad");

  const forget = () => { // Another login: what was found no longer holds.
    setFound(null);
    setDrop(false);
  };
  const set = (name: keyof typeof form) => ({
    value: form[name],
    onChange: (event: { target: HTMLInputElement }) => {
      setForm({ ...form, [name]: event.target.value });
      if (name !== "url") forget();
    },
  });
  const run = async (stage: string, act: () => Promise<void>) => {
    hide(form.name, form.user, form.pass, form.host, form.url, domain(form.url), mailbox(form.url));
    setError(null);
    setBusy(true);
    try {
      await act();
    } catch (problem) {
      setError(problemOf(problem, stage, "پاسخی از هاست نیامد. دوباره امتحان کنید."));
    }
    setBusy(false);
  };
  const check = (event: FormEvent) => {
    event.preventDefault();
    forget();
    run(make ? "ساخت پایگاه داده" : "اتصال به پایگاه داده", async () => setFound(await ask<Found>("database", { ...form, make: make ? 1 : "" })));
  };
  const start = (event: FormEvent) => {
    event.preventDefault();
    run("شروع جابه‌جایی", async () => started(await ask<Step>("start", { ...form, emails: emails ? 1 : "", visible: visible ? 1 : "", unify: unify && named ? 1 : "", make: make ? 1 : "", drop: drop ? found!.seal : "" })));
  };

  return (
    <motion.div initial={{ opacity: 0, y: 14 }} animate={{ opacity: 1, y: 0 }}>
      <form className="kc-card" onSubmit={check}>
        <h2>پایگاه داده</h2>
        <div className="kc-choice" role="radiogroup" aria-label="پایگاه داده از کجا بیاید؟">
          {([
            [false, "استفاده از پایگاه دادهٔ موجود", "پایگاه داده را قبلاً در پنل هاست ساخته‌اید. اگر چیزی در آن باشد، اول نشانتان می‌دهیم و فقط با تأیید شما پاک می‌شود."],
            [true, "ساخت پایگاه دادهٔ تازه", "شما یک نام می‌نویسید و اینستالر پایگاه داده را می‌سازد. مناسب سرور مجازی و اختصاصی است؛ در هاست اشتراکی معمولاً باید آن را در پنل هاست بسازید و گزینهٔ دیگر را انتخاب کنید."],
          ] as const).map(([value, title, text]) => (
            <label key={title}>
              <input type="radio" name="kooch-database" checked={make === value} disabled={busy} onChange={() => { setMake(value); setError(null); forget(); }} />
              <span><b>{title}</b><small>{text}</small></span>
            </label>
          ))}
        </div>
        <More title="چطور در پنل هاست بسازم؟">
          <ol className="kc-how">
            <li><b>سی‌پنل:</b> «MySQL Database Wizard» را باز کنید، نام پایگاه داده، بعد نام کاربر و رمز را بدهید و در مرحلهٔ آخر «All Privileges» را تیک بزنید.</li>
            <li><b>دایرکت‌ادمین:</b> «MySQL Management» و بعد «Create New Database». نام، کاربر و رمز را همان‌جا می‌دهید.</li>
          </ol>
        </More>
        <div className="kc-fields">
          <Field label={make ? "نام پایگاه دادهٔ تازه" : "نام پایگاه داده"} hint={make ? "حروف انگلیسی، عدد و خط زیر؛ نامی که از قبل نباشد." : undefined} placeholder="user_site" required {...set("name")} />
          <Field label="نام کاربری" hint={make ? "کاربری که اجازهٔ ساخت پایگاه داده دارد، مثل root." : undefined} placeholder={make ? "root" : "user_site"} required {...set("user")} />
          <Field label="رمز" secret {...set("pass")} />
          <Field label="نشانی سرور" hint="اگر هاست چیز دیگری نگفته، localhost بماند." {...set("host")} />
        </div>
        {found && <div className="kc-checks"><Tasks items={rows(found.checks)} /></div>}
        {!found && error && <Failure title={make ? "پایگاه داده آماده نشد" : "اتصال برقرار نشد"} problem={error} from={source} />}
        <div className="kc-acts">
          <Button type="submit" kind={ready ? "soft" : "main"} busy={busy && !ready}>{found ? "دوباره بررسی کن" : make ? "ساخت پایگاه داده" : "بررسی اتصال"}</Button>
          <Button kind="plain" onClick={back}>برگشت به پیش‌نیازها</Button>
        </div>
      </form>
      {ready && (
        <motion.form className="kc-card" onSubmit={start} initial={{ opacity: 0, y: 14 }} animate={{ opacity: 1, y: 0 }}>
          <h2>نشانی سایت</h2>
          <Field label="سایت با این نشانی بالا می‌آید" hint="همهٔ لینک‌ها، عکس‌ها و فایل‌ها با همین نشانی ساخته می‌شوند." required {...set("url")} />
          <div className="kc-options">
            {named && <Switch on={unify} change={setUnify} label="همه به همین نشانی بروند" hint={<>هر کس با <bdi dir="ltr">http</bdi> یا با شکل دیگر دامنه ({/\/\/www\./i.test(form.url) ? "بدون" : "با"} <bdi dir="ltr">www</bdi>) بیاید، به <bdi dir="ltr">{form.url.replace(/\/$/, "")}</bdi> هدایت می‌شود. گوگل هم فقط یک نشانی می‌بیند.</>} />}
            {look.site?.hidden && <Switch on={visible} change={setVisible} label="گوگل این سایت را ببیند" hint="سایت مبدا از موتورهای جستجو پنهان بود. برای دامنهٔ اصلی روشن بماند." />}
            <Switch on={emails} change={setEmails} label="نشانی‌های ایمیل هم به دامنهٔ تازه عوض شوند" hint={<>مثلاً <bdi dir="ltr">info@{mailbox(look.site?.url ?? "")}</bdi> در همه‌جای سایت می‌شود <bdi dir="ltr">info@{mailbox(form.url) || "example.com"}</bdi>. فقط وقتی روشن کنید که صندوق ایمیل را روی دامنهٔ تازه ساخته‌اید، وگرنه نامه‌ها گم می‌شوند. اگر مطمئن نیستید، خاموش بماند.</>} />
          </div>
          {found.tables.length > 0 && (
            <Notice kind="warn" title="این پایگاه داده اول خالی می‌شود">
              <p>هر {fa(found.tables.length)} جدول آن پاک می‌شود، حتی اگر مال سایت یا برنامهٔ دیگری باشد. این کار برگشتی ندارد؛ اگر لازمشان دارید، اول از پنل هاست پشتیبان بگیرید.</p>
              {found.sites.length > 0 && <p>سایت داخل آن: {found.sites.map((url, i) => <span key={url}>{i > 0 && "، "}<bdi dir="ltr">{url}</bdi></span>)}</p>}
              {found.own && <p><b>این همان سایتی است که بسته‌اش را ساخته‌اید.</b> اگر هنوز با همین پایگاه داده کار می‌کند، از کار می‌افتد و سفارش‌های بعد از ساخت بسته از دست می‌رود.</p>}
              <More title="نام جدول‌ها"><ul className="kc-paths" dir="ltr">{found.tables.map((name) => <li key={name}>{name}</li>)}</ul></More>
              <Switch on={drop} change={setDrop} label="همهٔ این جدول‌ها پاک شوند" />
            </Notice>
          )}
          {error && <Failure problem={error} from={source} />}
          <Button type="submit" busy={busy} disabled={found.tables.length > 0 && !drop}>{found.tables.length > 0 ? "خالی کن و جابه‌جایی را شروع کن" : "شروع جابه‌جایی"}</Button>
        </motion.form>
      )}
    </motion.div>
  );
}

function Moving({ step, stopped, pace, startOver }: { step: Step; stopped: boolean; pace: Pace; startOver: () => void }) {
  const at = ["database", "files", "settings"].indexOf(step.phase);
  const status = (i: number): Status => (i < at ? "ok" : i > at ? "wait" : stopped ? "bad" : "run");
  return (
    <section className="kc-card">
      <Tasks
        items={[
          { status: status(0), title: "پایگاه داده", text: `${fa(step.rows[0])} از ${fa(step.rows[1])} ردیف، همراه با تغییر نشانی‌ها`, progress: step.rows[0] / Math.max(1, step.rows[1]) },
          { status: status(1), title: "فایل‌ها", text: `${fa(step.files[0])} از ${fa(step.files[1])} فایل`, progress: step.files[0] / Math.max(1, step.files[1]) },
          { status: status(2), title: "تنظیمات و شمارش نهایی" },
        ]}
      />
      {!stopped && <PaceLine pace={{ ...pace, level: Math.max(pace.level, step.level ?? 0) }} watched={false} />}
      <p className="kc-quiet">این صفحه را باز نگه دارید. اگر اینترنت قطع شد، کار از همان‌جا ادامه پیدا می‌کند.</p>
      <Sure label="نشانی یا پایگاه داده اشتباه است؟ شروع از نو" question="نصب نیمه‌کاره پاک می‌شود و به فرم برمی‌گردید. فایل زیپ و اینستالر می‌مانند و آپلود دوباره لازم نیست." yes="پاک کن و از نو" act={startOver} />
    </section>
  );
}

/** Open a page of the new site as a visitor would. */
async function visit(url: string, hosts: string[]): Promise<[Status, string]> {
  if (new URL(url).origin !== location.origin) {
    return ["warn", "روی نشانی دیگری است؛ خودتان بازش کنید."];
  }
  try {
    const answer = await fetch(url, { credentials: "omit", cache: "no-store" });
    if (!answer.ok) {
      return ["bad", answer.status === 404 ? "پیدا نشد (۴۰۴). در پیشخوان، «پیوندهای یکتا» را یک بار ذخیره کنید." : answer.status === 503 ? "پاسخ ۵۰۳ داد. اگر حالت تعمیر سایت قبلی روشن بوده، از پیشخوان خاموشش کنید." : `پاسخ ${fa(answer.status)} داد.`];
    }
    const html = answer.headers.get("content-type")?.includes("html") ? await answer.text() : "";
    const old = hosts.filter((name) => name !== location.hostname && html.includes(name));
    return old.length ? ["warn", `باز می‌شود، ولی هنوز نام ${old[0]} در آن هست.`] : ["ok", "باز می‌شود و نشانی‌هایش تازه است."];
  } catch {
    return ["bad", "باز نشد."];
  }
}

function Done({ report, setReport, startOver }: { report: Report; setReport: (report: Report) => void; startOver: () => void }) {
  const [pages, setPages] = useState<Array<{ status: Status; title: string; text?: string }>>(report.pages.map(([title]) => ({ status: "run", title })));
  const loose = useRef<Report | null>(null);
  const [cleaned, setCleaned] = useState<string[] | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<Problem | null>(null);

  useEffect(() => {
    hide(report.url, report.from, domain(report.url), domain(report.from), ...report.hosts);
    report.pages.reduce(async (before, [title, url], i) => {
      await before; // One at a time: the first visit of a new site is heavy.
      let [status, text] = await visit(url, report.hosts);
      // The rules brought along, or the single address, may be what keeps the site shut: try without them.
      for (let tries = 0; status === "bad" && i === 0 && tries < 2; tries++) {
        const { report: next } = await ask<{ report: Report }>("loosen").catch(() => ({ report: null }));
        [status, text] = await visit(url, report.hosts);
        if (next) loose.current = next;
      }
      setPages((old) => old.map((page, at) => (at === i ? { status, title, text } : page)));
    }, Promise.resolve()).then(() => loose.current && setReport(loose.current));
    // eslint-disable-next-line react-hooks/exhaustive-deps -- one round of visits per installation.
  }, []);

  const clean = async () => {
    setBusy(true);
    try {
      const { left } = await ask<{ left: string[] }>("clean");
      setCleaned(left);
      sessionStorage.removeItem(memory);
      sessionStorage.removeItem(secret);
      if (!left.length) window.setTimeout(() => location.assign(report.url), 1200);
    } catch (problem) {
      setError(problemOf(problem, "پاک کردن فایل‌های نصب"));
    }
    setBusy(false);
  };

  const left = Object.entries(report.left);
  const lost = Object.entries(report.short);
  const wrong = [
    ...lost.map(([table, [want, have]]) => `${table}: ${have} از ${want} ردیف`),
    ...pages.filter((page) => page.status === "bad").map((page) => `${page.title}: ${page.text}`),
  ];
  return (
    <>
      <Ticket over={<Stamp />}>
        <Route name={report.name} from={report.from} to={report.url} />
        <Facts items={[["جدول", <Ticker value={report.tables} />], ["ردیف", <Ticker value={report.rows} />], ["فایل", <Ticker value={report.files} />], ["نشانی تازه‌شده", <Ticker value={report.changed} />]]} />
      </Ticket>
      <section className="kc-card kc-clean">
        <div>
          <h2>فایل‌های نصب را پاک کنید</h2>
          <p className="kc-quiet">فایل زیپ یک نسخهٔ کامل از سایت و اطلاعات مشتری‌هاست و نباید روی هاست بماند.</p>
        </div>
        {cleaned === null ? <Button busy={busy} onClick={clean}><Icon name="trash" />پاک کن و سایت را باز کن</Button> : cleaned.length === 0 && <b className="kc-good"><Icon name="check" />پاک شد</b>}
      </section>
      {error && <Failure problem={error} from={source} />}
      {cleaned && cleaned.length > 0 && <Notice kind="bad" title="این فایل‌ها پاک نشدند؛ از پنل هاست پاکشان کنید"><ul className="kc-paths" dir="ltr">{cleaned.map((name) => <li key={name}>{name}</li>)}</ul></Notice>}
      {lost.length > 0 && (
        <Notice kind="bad" title="چند ردیف کامل نرسید">
          <ul>{lost.map(([table, [want, have]]) => <li key={table}><bdi dir="ltr">{table}</bdi>: {fa(have)} از {fa(want)} ردیف{report.dropped[table] ? `، ${fa(report.dropped[table])} ردیف بزرگ‌تر از سقف این سرور (max_allowed_packet) بود` : ""}</li>)}</ul>
        </Notice>
      )}
      {report.loosened && <Notice kind="warn" title="قانون‌های اضافه کنار گذاشته شد">سایت با قانون‌هایی که از ‎.htaccess سایت قبلی آمده بود باز نمی‌شد، پس بدون آن‌ها بالا آمد.{!report.unify && " هدایت http و www را هم از پنل هاست انجام دهید."}</Notice>}
      {report.notes.length > 0 && <Notice kind="warn" title="این فایل‌ها در سایت مبدا خوانده نشدند و در بسته نبودند"><ul className="kc-paths" dir="ltr">{report.notes.map((path) => <li key={path}>{path}</li>)}</ul></Notice>}
      <div className="kc-two">
        <section className="kc-card">
          <h2>بازدید از سایت تازه</h2>
          <Tasks items={pages} />
          {wrong.length > 0 && pages.every((page) => page.status !== "run") && <ReportCopy problem={{ text: wrong.join("\n"), code: 0, stage: STAGES.done }} from={source} />}
        </section>
        <section className="kc-card">
          <h2>کارهایی که با شماست</h2>
          <ul className="kc-todo">
            <li>با همان نام کاربری و رمز سایت قبلی وارد پیشخوان شوید.</li>
            <li>در سایت قبلی، صفحهٔ «کوچ» را باز کنید و آن سایت را ببندید تا سفارش و پیامک دو جا ثبت نشود.</li>
            {report.unify && <li>شکل دیگر دامنه (با یا بدون www) را در هاست به همین دامنه وصل کنید و برایش SSL بگیرید تا هدایت کار کند.</li>}
            {report.reminders.map((text) => <li key={text}>{text}</li>)}
          </ul>
          {report.off.length > 0 && (
            <div className="kc-off">
              <p><b>این افزونه‌ها عمداً خاموش‌اند.</b> تنظیماتشان مانده است. وقتی دیدید سایت درست است، از صفحهٔ «افزونه‌ها» یکی‌یکی روشنشان کنید.</p>
              <ul>{report.off.map((item) => <li key={item.file}><bdi>{item.name}</bdi><small>{item.why}</small></li>)}</ul>
            </div>
          )}
          {left.length > 0 && <More title="نام دامنهٔ قبلی هنوز در چند جا هست"><p>بیشتر ایمیل‌هایی‌اند که عمداً عوض نشده‌اند.</p><ul className="kc-paths" dir="ltr">{left.map(([table, count]) => <li key={table}>{table}: {fa(count)}</li>)}</ul></More>}
          {report.htaccess && <More title="قانون‌های ‎.htaccess سایت قبلی"><p>خودکار منتقل نشدند، چون قانون یک هاست می‌تواند هاست دیگر را از کار بیندازد. اگر قانونی را خودتان نوشته‌اید، دستی اضافه‌اش کنید.</p><pre dir="ltr">{report.htaccess}</pre></More>}
          {report.aside.length > 0 && <p className="kc-quiet">فایل پیش‌فرض هاست (<bdi dir="ltr">{report.aside.join(", ")}</bdi>) کنار گذاشته شد تا جلوی سایت را نگیرد.</p>}
        </section>
      </div>
      {cleaned === null && (
        <div className="kc-again">
          <Sure label="با نشانی یا پایگاه دادهٔ اشتباه نصب شد؟ شروع از نو" question="سایت تازه و هر تغییری که بعد از نصب در آن داده‌اید پاک می‌شود و برگشتی ندارد. فایل زیپ و اینستالر می‌مانند." yes="همه را پاک کن و از نو" act={startOver} />
        </div>
      )}
    </>
  );
}

createRoot(document.getElementById("kooch")!).render(<App />);
