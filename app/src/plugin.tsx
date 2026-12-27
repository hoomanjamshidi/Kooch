import { AnimatePresence, motion, MotionConfig } from "motion/react";
import { useEffect, useRef, useState, type FormEvent } from "react";
import { createRoot } from "react-dom/client";
import { domain, fa, size, when } from "./lib/format";
import type { About, Problem } from "./lib/report";
import { post, problemOf, Refused, work, type Ask, type Pace } from "./lib/request";
import { Button, CopyButton, Field, More, Notice, Steps, Sure, Switch, Ticker } from "./parts/controls";
import { Donut } from "./parts/donut";
import { Failure, type Source } from "./parts/failure";
import { Icon } from "./parts/icons";
import { Percent, Scene } from "./parts/scene";
import { PaceLine, Tasks } from "./parts/status";
import { Barcode, Facts, Route, Ticket } from "./parts/ticket";
import "./kooch.css";
import "./plugin.css";

type Group = "uploads" | "plugins" | "themes" | "core" | "other" | "database";

interface Job {
  id: string;
  phase: "scan" | "ready" | "database" | "files" | "finish" | "done";
  created: number;
  background: boolean; // The host goes on when this screen is closed.
  stalled?: string; // Why the background has given up.
  name?: string; // File name of the installer; known once packing has begun.
  files: number;
  bytes: number;
  notes: string[];
  groups: Record<Group, number>;
  optional: Array<{ path: string; label: string; note: string; bytes: number; on: boolean }>;
  left: string[];
  late: number;
  off: Array<{ file: string; name: string; why: string }>;
  free: number | null;
  tables: [number, number];
  did: number;
  progress: number;
  level: number;
}

interface Package extends Job {
  expires: number;
  code: string;
  file: string;
  name: string;
  size: number;
  archive: string;
  installer: string;
}

interface Boot {
  ajax: string;
  asset: string;
  nonce: string;
  site: { name: string; url: string; theme: string; counts: Array<[string, number]> };
  blockers: string[];
  packages: Package[];
  unfinished: Job | null;
  failed: string;
  days: number;
  can_lock: boolean;
  moved: Closed;
  preview: string;
  missed: Missed | null;
  about: About;
}

/** Orders the last package does not know, or knows only as unpaid: how many, and number and address of the first ones. */
interface Missed {
  since: number;
  made: { count: number; list: Array<[string, string]> };
  paid: { count: number; list: Array<[string, string]> };
}

/** How this site is closed after the move; an empty mode means it is open. */
interface Closed {
  mode: "" | "move" | "repair";
  url: string;
  title: string;
  text: string;
  jobs: boolean;
}

const boot = (window as unknown as { KOOCH: Boot }).KOOCH;

const GROUPS: Array<[Group, string, string]> = [
  ["uploads", "رسانه‌ها", "#2f4ad0"],
  ["plugins", "افزونه‌ها", "#f0603a"],
  ["themes", "پوسته‌ها", "#ffc54a"],
  ["database", "پایگاه داده", "#0e9f74"],
  ["core", "هستهٔ وردپرس", "#8ea2dc"],
  ["other", "بقیه", "#c4cee9"],
];

const ask: Ask = async <T,>(what: string, fields = {}) => {
  const answer = await post(boot.ajax, { action: "kooch", nonce: boot.nonce, do: what, ...fields });
  if (!answer || typeof answer !== "object") {
    throw new Refused("ورود شما به پیشخوان منقضی شده است. صفحه را تازه کنید و دوباره وارد شوید.", 403);
  }
  if (!answer.success) {
    const problem = answer.data as { text?: string; code?: number } | string | null;
    const text = typeof problem === "string" ? problem : problem?.text;
    throw new Refused(text || "سایت این درخواست را نپذیرفت.", typeof problem === "object" ? problem?.code ?? 500 : 500);
  }
  return (answer.data ?? null) as T;
};

const STAGES: Record<Job["phase"], string> = {
  scan: "بررسی سایت",
  ready: "انتخاب محتوای بسته",
  database: "ساخت بسته، پایگاه داده",
  files: "ساخت بسته، فایل‌ها",
  finish: "ساخت بسته، بستن فایل زیپ",
  done: "دریافت بسته",
};

/** For the error report. The names of the packages are secret: whoever knows one can download the whole site. */
const source: Source = {
  side: "سایت مبدا، صفحهٔ «کوچ»",
  about: boot.about,
  secrets: () => [boot.site.url, domain(boot.site.url), location.host, ...boot.packages.flatMap((item) => [item.file, item.name, item.code])],
};

const LOST = "پاسخی از سایت نیامد. دوباره امتحان کنید.";

/** The package this browser is waiting for, so that it is shown at once when it was finished behind a closed page. */
const awaited = {
  get: () => { try { return localStorage.getItem("kooch"); } catch { return null; } },
  set: (id: string) => { try { localStorage.setItem("kooch", id); } catch { /* It is in the list all the same. */ } },
  forget: () => { try { localStorage.removeItem("kooch"); } catch { /* Same. */ } },
};

/** Resolves as soon as somebody can see the page. */
const inSight = () =>
  new Promise<void>((done) => {
    const look = () => {
      if (document.hidden) return;
      document.removeEventListener("visibilitychange", look);
      done();
    };
    document.addEventListener("visibilitychange", look);
    look();
  });

/** What stays behind unless the owner changes it. */
const usualSkip = (job: Job) => job.optional.filter((item) => !item.on).map((item) => item.path);

function App() {
  const [job, setJob] = useState<Job | null>(boot.unfinished);
  const [packages, setPackages] = useState(boot.packages);
  // Package made in this visit, or while the page was closed.
  const [fresh, setFresh] = useState<string | null>(() => (boot.unfinished ? null : boot.packages.find((item) => item.id === awaited.get())?.id ?? null));
  const [error, setError] = useState<Problem | null>(() => {
    const text = boot.failed || boot.unfinished?.stalled;
    return text ? { text, code: 0, stage: boot.unfinished ? STAGES[boot.unfinished.phase] : "ساخت بسته در پس‌زمینه" } : null;
  });
  const [running, setRunning] = useState(false);
  const [dropping, setDropping] = useState(false);
  const [skip, setSkip] = useState<string[]>(() => (boot.unfinished?.phase === "ready" ? usualSkip(boot.unfinished) : []));
  const [lock, setLock] = useState(false);
  const [repair, setRepair] = useState(false); // Close the site before its database is read.
  const [moved, setMoved] = useState(boot.moved);
  const [missed, setMissed] = useState(boot.missed);
  const [pace, setPace] = useState<Pace>({ level: 1, answer: null, waiting: 0 });
  const top = useRef<HTMLDivElement>(null);
  // The package this page is driving. «visit» names one stay on the page and is empty while the host goes on by itself.
  const drive = useRef({ id: "", background: false, visit: "" });

  useEffect(() => {
    const leave = () => {
      const { id, visit } = drive.current;
      if (!visit) return;
      navigator.sendBeacon(boot.ajax, new URLSearchParams({ action: "kooch", nonce: boot.nonce, do: "leave", id, visit }));
      drive.current.visit = "";
    };
    // A phone closes a page it has put away without a word, and a computer slows its timers down.
    const hide = () => { if (document.hidden && drive.current.background) leave(); };
    document.addEventListener("visibilitychange", hide);
    window.addEventListener("pagehide", leave);
    if (boot.packages.some((item) => item.id === awaited.get())) awaited.forget();
    if (boot.unfinished && boot.unfinished.phase !== "ready" && !boot.unfinished.stalled) run(boot.unfinished);
    return () => {
      document.removeEventListener("visibilitychange", hide);
      window.removeEventListener("pagehide", leave);
    };
  }, []);

  const alone = running && !job?.background; // Nobody goes on when this page is closed.
  useEffect(() => {
    if (!alone) return;
    const stay = (event: BeforeUnloadEvent) => event.preventDefault();
    window.addEventListener("beforeunload", stay);
    return () => window.removeEventListener("beforeunload", stay);
  }, [alone]);

  const run = async ({ id, background, phase: from }: Job) => {
    let at = from;
    setError(null);
    setRunning(true);
    drive.current = { id, background, visit: "" };
    awaited.set(id);
    const mine = () => drive.current.id === id; // No longer after «start over».
    try {
      for (let over = false; !over && mine(); ) {
        if (background) await inSight();
        const visit = Math.random().toString(36).slice(2);
        drive.current.visit = visit;
        await work<Job>(ask, { id, visit }, (step) => {
          over = step.phase === "done" || step.phase === "ready";
          at = step.phase;
          if (!mine()) return true;
          if (step.phase === "done") {
            awaited.forget();
            setPackages((old) => [step as Package, ...old]);
            setFresh(step.id);
            setMissed(null); // They were counted against the package before this one.
            setJob(null);
          } else {
            setJob(step);
            if (step.phase === "ready") setSkip(usualSkip(step));
          }
          return over;
        }, { asset: boot.asset, show: setPace, stopped: () => drive.current.visit !== visit });
      }
      if (mine()) top.current?.scrollIntoView({ behavior: "smooth", block: "start" });
    } catch (problem) {
      if (!mine()) return;
      setError(problemOf(problem, STAGES[at]));
      if (problem instanceof Refused && problem.code === 507) setJob(null); // The half-made package is gone; start over.
    }
    if (!mine()) return;
    drive.current.visit = "";
    setRunning(false);
  };

  /** Give the unfinished package up. */
  const drop = async () => {
    if (!job) return;
    drive.current = { id: "", background: false, visit: "" };
    setDropping(true);
    try {
      setPackages(await ask<Package[]>("delete", { id: job.id }));
      awaited.forget();
      setJob(null);
      setError(null);
    } catch (problem) {
      setError(problemOf(problem, "شروع از نو", LOST));
    }
    setRunning(false);
    setDropping(false);
  };

  const begin = async () => {
    setError(null);
    setFresh(null);
    setRunning(true);
    try {
      const made = await ask<Job>("create");
      setJob(made);
      await run(made);
    } catch (problem) {
      setError(problemOf(problem, "شروع"));
      setRunning(false);
    }
  };

  const pack = async () => {
    if (!job) return;
    setRunning(true);
    try {
      const { moved: state } = await ask<{ moved: Closed }>("confirm", { id: job.id, skip: JSON.stringify(skip), lock: lock ? 1 : "", repair: repair ? 1 : "" });
      const next: Job = { ...job, phase: "database", tables: [0, 0], did: 0, progress: 0 };
      setMoved(state);
      setJob(next);
      top.current?.scrollIntoView({ behavior: "smooth", block: "start" });
      await run(next);
    } catch (problem) {
      setError(problemOf(problem, STAGES.ready));
      setRunning(false);
    }
  };

  const phase = job?.phase;
  const packing = phase === "database" || phase === "files" || phase === "finish";
  const scanning = phase === "scan";
  const made = packages.find((item) => item.id === fresh);
  const away = moved.mode !== "" && !job && !made; // The site is closed and nothing is being made.
  const progress = made || (away && moved.mode === "move") ? 1 : packing ? job!.progress : 0;
  const from = domain(boot.site.url);
  const facts: Array<[string, JSX.Element]> = boot.site.counts.map(([label, count]) => [label, <Ticker key={label} value={count} />]);

  return (
    <MotionConfig reducedMotion="user">
      <div className="kc-page" ref={top}>
        <Scene from={from} to={away && moved.url ? domain(moved.url) : made ? "هر دامنه‌ای" : "خانهٔ تازه"} progress={progress}>
          {packing ? (
            <Percent value={job!.progress} label={phase === "database" ? "در حال بستن پایگاه داده" : "در حال بستن فایل‌ها"} />
          ) : away ? (
            <>
              <h1>{moved.mode === "move" ? "این سایت کوچ کرده است" : "این سایت در حالت تعمیر است"}</h1>
              <p>{moved.mode === "move" ? "بازدیدکننده‌ها به همان صفحه در نشانی تازه می‌روند." : "بازدیدکننده‌ها فقط یک صفحه می‌بینند؛ شما و همکارانتان سایت را عادی می‌بینید."}{moved.jobs && " کارهای زمان‌بندی‌شده هم اینجا اجرا نمی‌شوند."}</p>
            </>
          ) : (
            <>
              <Steps names={["بررسی سایت", "ساخت بسته", "دریافت"]} now={made ? 2 : phase === "ready" ? 1 : 0} />
              <h1>{made ? "بار سایت بسته شد" : scanning ? "سایت بررسی می‌شود" : phase === "ready" ? "سایت آمادهٔ کوچ است" : "سایت را با خودتان ببرید"}</h1>
              <p>
                {made
                  ? "دو فایل زیر را بگیرید و در هاست تازه کنار هم آپلود کنید."
                  : scanning
                  ? "فهرست فایل‌ها آماده می‌شود. بعد خودتان می‌گویید چه چیزی همراه بیاید و ساخت بسته شروع می‌شود."
                  : "کوچ از کل این وردپرس یک بسته می‌سازد. در هاست تازه همین سایت، با همهٔ اطلاعات و با نشانی تازه بالا می‌آید."}
              </p>
            </>
          )}
        </Scene>

        {made ? (
          <Made item={made} again={begin} />
        ) : (
          <Ticket
            stub={
              <div className="kc-stub-act">
                <Barcode seed={from} />
                {phase === "ready" ? (
                  <>
                    <Button onClick={pack} busy={running}>ساخت بسته</Button>
                    <Button kind="plain" onClick={drop} busy={dropping} disabled={running}>شروع از نو</Button>
                  </>
                ) : packing || scanning ? (
                  <p>{!running ? "ساخت ایستاده است." : job!.background ? "می‌توانید این صفحه را ببندید؛ کار ادامه پیدا می‌کند." : "تا پایان کار این صفحه را باز نگه دارید."}</p>
                ) : (
                  <Button onClick={begin} busy={running} disabled={boot.blockers.length > 0}>شروع</Button>
                )}
              </div>
            }
          >
            <Route name={boot.site.name} from={boot.site.url} to={away && moved.url ? moved.url : undefined} />
            <Facts items={facts} />
          </Ticket>
        )}

        {boot.blockers.map((text) => <Notice key={text} kind="bad" title="اینجا نمی‌شود بسته ساخت">{text}</Notice>)}
        {error && (
          <Failure title="کار متوقف شد" problem={error} from={source}>
            {job && !running && phase !== "ready" && <Button kind="soft" onClick={() => run(job)}>ادامه</Button>}
          </Failure>
        )}

        <AnimatePresence mode="wait">
          {phase === "ready" && (
            <motion.div key="ready" initial={{ opacity: 0, y: 14 }} animate={{ opacity: 1, y: 0 }} exit={{ opacity: 0 }}>
              <Found job={job!} skip={skip} setSkip={setSkip} lock={lock} setLock={setLock} open={moved.mode === ""} page={moved.title} repair={repair} setRepair={setRepair} pack={pack} busy={running} />
            </motion.div>
          )}
          {(packing || scanning) && (
            <motion.section key="pack" className="kc-card kc-building" initial={{ opacity: 0, y: 14 }} animate={{ opacity: 1, y: 0 }} exit={{ opacity: 0 }}>
              <h2>{!running ? "ساخت نیمه‌کاره مانده است" : scanning ? "سایت در حال بررسی است" : <>اینستالر <bdi dir="ltr">{job!.name}</bdi> در حال ساخت است</>}</h2>
              <p className="kc-quiet">
                شروع: {when(job!.created)}.{" "}
                {job!.background
                  ? scanning
                    ? "با بستن این صفحه متوقف نمی‌شود؛ بعد از بررسی منتظر انتخاب شما می‌ماند."
                    : "با بستن این صفحه متوقف نمی‌شود؛ هر وقت برگردید، ادامه‌اش را همین‌جا می‌بینید."
                  : "این هاست اجازه نمی‌دهد سایت خودش کار را در پس‌زمینه دنبال کند. اگر صفحه بسته شد، دوباره بازش کنید تا از همان‌جا ادامه پیدا کند."}
                {moved.mode === "repair" && " سایت در حالت تعمیر است و تا خودتان بازش نکنید، همین‌طور می‌ماند."}
              </p>
              <Tasks
                items={scanning ? [
                  { status: "run", title: "بررسی سایت", text: `${fa(job!.files)} فایل پیدا شد، ${size(job!.bytes)}` },
                  { status: "wait", title: "انتخاب شما", text: "چه چیزی همراه بیاید" },
                  { status: "wait", title: "ساخت بسته و اینستالر" },
                ] : [
                  { status: phase === "database" ? "run" : "ok", title: "پایگاه داده", text: phase === "database" ? `جدول ${fa(Math.min(job!.tables[0] + 1, job!.tables[1]))} از ${fa(job!.tables[1])}` : `${fa(job!.tables[1])} جدول` },
                  { status: phase === "files" ? "run" : phase === "finish" ? "ok" : "wait", title: "فایل‌ها", progress: phase === "files" ? job!.did / Math.max(1, job!.bytes) : undefined, text: phase === "database" ? `${fa(job!.files)} فایل` : `${size(job!.did)} از ${size(job!.bytes)}` },
                  { status: phase === "finish" ? "run" : "wait", title: "بستن بسته و ساخت اینستالر" },
                ]}
              />
              {running && <PaceLine pace={{ ...pace, level: Math.max(pace.level, job!.level ?? 0) }} watched />}
              <Sure label="شروع از نو" question="بستهٔ نیمه‌کاره پاک می‌شود و ساخت باید از اول انجام شود." yes="پاک کن" act={drop} busy={dropping} />
            </motion.section>
          )}
        </AnimatePresence>

        {packages.length > (made ? 1 : 0) && (
          <section className="kc-old">
            <h2>بسته‌های قبلی</h2>
            {packages.filter((item) => item.id !== fresh).map((item) => (
              <OldPackage key={item.id} item={item} remove={async () => setPackages(await ask<Package[]>("delete", { id: item.id }))} />
            ))}
          </section>
        )}
        {!job && !running && <Closing moved={moved} setMoved={setMoved} missed={missed} setMissed={setMissed} />}
      </div>
    </MotionConfig>
  );
}

/** Result of the scan: sizes, and what may stay behind. */
function Found({ job, skip, setSkip, lock, setLock, open, page, repair, setRepair, pack, busy }: {
  job: Job;
  skip: string[];
  setSkip: (paths: string[]) => void;
  lock: boolean;
  setLock: (on: boolean) => void;
  open: boolean; // Visitors see the site.
  page: string; // Title of the page they see under repair.
  repair: boolean;
  setRepair: (on: boolean) => void;
  pack: () => void;
  busy: boolean;
}) {
  const saved = job.optional.filter((item) => skip.includes(item.path)).reduce((sum, item) => sum + item.bytes, 0);
  const total = job.bytes - saved + job.groups.database;
  return (
    <>
      {job.free !== null && job.free < total && (
        <Notice kind="warn" title="شاید جا کم بیاید">دیسک این هاست {size(job.free)} جای خالی دارد و بسته می‌تواند تا {size(total)} حجم بگیرد.</Notice>
      )}
      {job.late > 20 && (
        <Notice kind="warn" title={`${fa(job.late)} کار عقب‌افتاده در صف این سایت مانده است`}>
          این‌ها کارهای پس‌زمینه‌اند، مثل ایمیل و پیامک سفارش‌های قبلی. سایت تازه همه را در دقیقهٔ اول یک‌جا اجرا می‌کند. اگر نمی‌خواهید مشتری‌ها پیام قدیمی بگیرند، اول از ووکامرس، وضعیت، «کارهای زمان‌بندی‌شده» پاکشان کنید و بعد بسته بسازید.
        </Notice>
      )}
      <div className="kc-two">
        <section className="kc-card">
          <h2>حجم سایت</h2>
          <Donut parts={GROUPS.map(([key, label, color]) => ({ label, color, value: job.groups[key] }))} />
          <p className="kc-quiet">{fa(job.files)} فایل پیدا شد.</p>
        </section>
        <section className="kc-card">
          <h2>چه چیزی همراه بیاید؟</h2>
          <p className="kc-quiet">همه‌چیز می‌آید. اگر چیزی را لازم ندارید، اینجا خاموشش کنید.</p>
          <div className="kc-options">
            <p className="kc-always"><Icon name="check" size={18} />وردپرس، قالب و افزونه‌های فعال، رسانه‌ها و کل پایگاه داده همیشه می‌آیند</p>
            {job.optional.map((item) => (
              <Switch
                key={item.path}
                on={!skip.includes(item.path)}
                change={(on) => setSkip(on ? skip.filter((path) => path !== item.path) : [...skip, item.path])}
                label={<bdi dir="ltr">{item.label}</bdi>}
                hint={`${item.note}، ${size(item.bytes)}`}
              />
            ))}
          </div>
          {job.off.length > 0 && (
            <div className="kc-off">
              <p><b>این افزونه‌ها در سایت تازه خاموش می‌آیند</b> چون به هاست و نشانی قبلی وابسته‌اند. اینجا روشن می‌مانند.</p>
              <ul>{job.off.map((item) => <li key={item.file}><bdi>{item.name}</bdi><small>{item.why}</small></li>)}</ul>
            </div>
          )}
          {job.left.length > 0 && (
            <More title={`${fa(job.left.length)} مورد جا می‌ماند (کش، لاگ، پشتیبان و تنظیمات این هاست)`}>
              <ul className="kc-paths" dir="ltr">{job.left.map((path) => <li key={path}>{path}</li>)}</ul>
            </More>
          )}
          {job.notes.length > 0 && (
            <Notice kind="warn" title="این‌ها خوانده نشدند و در بسته نیستند">
              <ul className="kc-paths" dir="ltr">{job.notes.map((path) => <li key={path}>{path || "/"}</li>)}</ul>
            </Notice>
          )}
        </section>
      </div>
      <section className="kc-card">
        <h2>پیش از ساخت بسته</h2>
        <div className="kc-options">
          {open && (
            <Switch
              on={repair}
              change={setRepair}
              label="سایت از همین حالا به حالت تعمیر برود"
              hint={`سفارش، کاربر یا دیدگاهی که بعد از شروع ساخت بسته ثبت شود به سایت تازه نمی‌رسد. با این گزینه بازدیدکننده‌ها فقط صفحهٔ «${page}» را می‌بینند و سفارش تازه‌ای ثبت نمی‌شود. سایت تا وقتی خودتان بازش نکنید بسته می‌ماند. برای انتقال نهایی روشنش کنید؛ برای نصب آزمایشی لازم نیست.`}
            />
          )}
          <Switch
            on={lock}
            change={setLock}
            disabled={!boot.can_lock}
            label="بسته رمز داشته باشد"
            hint={boot.can_lock ? "زیپ رمزگذاری می‌شود و اینستالر بدون رمز کار نمی‌کند. وقتی لازم است که بسته را برای کسی می‌فرستید یا جایی نگه می‌دارید. ساخت و نصب کمی بیشتر طول می‌کشد." : "افزونهٔ openssl در PHP این هاست خاموش است و رمزگذاری ممکن نیست."}
          />
        </div>
      </section>
      <div className="kc-bar">
        <p>بسته پیش از فشرده‌سازی <b>{size(total)}</b> است.</p>
        <Button onClick={pack} busy={busy}>ساخت بسته</Button>
      </div>
    </>
  );
}

/** The finished package: files, install code and what to do next. */
function Made({ item, again }: { item: Package; again: () => void }) {
  return (
    <>
      <Ticket
        torn
        stub={
          <div className="kc-stub-code">
            <small>{item.code ? "رمز بسته" : "نام اینستالر"}</small>
            <strong dir="ltr">{item.code || item.name}</strong>
            <CopyButton text={item.code || item.name} label={item.code ? "کپی رمز" : "کپی نام اینستالر"} />
            <Barcode seed={item.id} />
          </div>
        }
      >
        <Route name={boot.site.name} from={boot.site.url} />
        <div className="kc-files">
          <a className="kc-btn is-main" href={item.archive} download><Icon name="down" />فایل زیپ<small>{size(item.size)}</small></a>
          <a className="kc-btn is-main" href={item.installer}><Icon name="down" />اینستالر<small dir="ltr">{item.name}</small></a>
        </div>
      </Ticket>
      {item.notes.length > 0 && (
        <Notice kind="warn" title="این فایل‌ها خوانده نشدند و در بسته نیستند">
          <ul className="kc-paths" dir="ltr">{item.notes.map((path) => <li key={path}>{path}</li>)}</ul>
        </Notice>
      )}
      <section className="kc-card">
        <h2>در هاست تازه چه کنم؟</h2>
        <ol className="kc-how">
          <li><b>جا را آماده کنید.</b> پوشهٔ دامنه (معمولاً <bdi dir="ltr">public_html</bdi>) را خالی کنید و در پنل هاست یک پایگاه داده و یک کاربر با همهٔ دسترسی‌ها بسازید.</li>
          <li><b>هر دو فایل را آپلود کنید.</b> زیپ را باز نکنید؛ اینستالر خودش بازش می‌کند.</li>
          <li><b>اینستالر را باز کنید.</b> در مرورگر به نشانی <bdi dir="ltr">https://domain.com/{item.name}</bdi> بروید{item.code ? " و رمز بسته را وارد کنید" : ""}.</li>
          <li><b>سایت قبلی را ببندید.</b> وقتی سایت در جای تازه درست بود، از همین صفحه بازدیدکننده‌ها را به آن بفرستید.</li>
        </ol>
        <p className="kc-quiet">این بسته نسخهٔ کامل سایت و اطلاعات مشتری‌هاست؛ {item.code ? "بدون رمز باز نمی‌شود، ولی باز هم فقط به کسی بدهید که لازم دارد." : "رمز ندارد؛ آن را برای کسی نفرستید."} {fa(boot.days)} روز دیگر ({when(item.expires)}) خودش از این هاست پاک می‌شود.</p>
        <Button kind="plain" onClick={again}>ساخت یک بستهٔ دیگر</Button>
      </section>
    </>
  );
}

function OldPackage({ item, remove }: { item: Package; remove: () => Promise<void> }) {
  const [sure, setSure] = useState(false);
  const [busy, setBusy] = useState(false);
  return (
    <article className="kc-row">
      <div>
        <b>{when(item.created)}</b>
        <small>{size(item.size)}، تا {when(item.expires)} می‌ماند</small>
      </div>
      <div className="kc-row-code">
        <small>{item.code ? "رمز" : "اینستالر"}</small>
        <b dir="ltr">{item.code || item.name}</b>
        <CopyButton text={item.code || item.name} label={item.code ? "کپی رمز" : "کپی نام اینستالر"} />
      </div>
      <div className="kc-row-acts">
        {sure ? (
          <>
            <span>این بسته پاک شود؟</span>
            <Button kind="bad" busy={busy} onClick={() => { setBusy(true); remove().catch(() => setBusy(false)); }}>پاک کن</Button>
            <Button kind="plain" onClick={() => setSure(false)}>نه</Button>
          </>
        ) : (
          <>
            <a className="kc-btn is-soft" href={item.archive} download>فایل زیپ</a>
            <a className="kc-btn is-soft" href={item.installer}>اینستالر</a>
            <Button kind="plain" aria-label="پاک کردن بسته" onClick={() => setSure(true)}><Icon name="trash" /></Button>
          </>
        )}
      </div>
    </article>
  );
}

/** Orders that are not in the last package, by number: only the owner can bring them to the new site. */
function MissedOrders({ missed }: { missed: Missed | null }) {
  if (!missed || missed.made.count + missed.paid.count === 0) return null;
  const numbers = ({ count, list }: Missed["made"]) => (
    <>
      {list.map(([number, url], i) => <span key={number}>{i > 0 && "، "}<a href={url} target="_blank" rel="noreferrer"><bdi dir="ltr">#{number}</bdi></a></span>)}
      {count > list.length && ` و ${fa(count - list.length)} سفارش دیگر`}
    </>
  );
  return (
    <Notice kind="warn" title={`${fa(missed.made.count + missed.paid.count)} سفارش بعد از آخرین بسته آمده است`}>
      <p>ساخت آخرین بسته {when(missed.since)} شروع شد. سفارش‌های بعد از آن خودشان به سایت تازه نمی‌رسند.</p>
      {missed.made.count > 0 && <p>بعد از آن ثبت شده: {numbers(missed.made)}</p>}
      {missed.paid.count > 0 && <p>قبلاً ثبت و بعد از آن پرداخت شده: {numbers(missed.paid)}</p>}
      <p>اگر سایت تازه هنوز سفارشی نگرفته، می‌توانید بستهٔ تازه‌ای بسازید و دوباره نصب کنید. اگر گرفته، این سفارش‌ها را دستی در آن وارد کنید تا سفارش‌های خودش از دست نرود.</p>
    </Notice>
  );
}

/** After the move: send visitors to the new address or show them one page; or open this site again. */
function Closing({ moved, setMoved, missed, setMissed }: { moved: Closed; setMoved: (state: Closed) => void; missed: Missed | null; setMissed: (missed: Missed | null) => void }) {
  const [form, setForm] = useState<Closed>({ ...moved, mode: moved.mode || "move" });
  const [onward, setOnward] = useState(false); // From repair to the new address, without opening the site in between.
  const [doubt, setDoubt] = useState("");
  const [error, setError] = useState<Problem | null>(null);
  const [busy, setBusy] = useState(false);
  const set = (part: Partial<Closed>) => {
    setForm({ ...form, ...part });
    setDoubt("");
  };

  const run = async (act: () => Promise<void>) => {
    setError(null);
    setBusy(true);
    try {
      await act();
    } catch (problem) {
      setError(problemOf(problem, moved.mode && !onward ? "باز کردن سایت" : "بستن سایت", LOST));
    }
    setBusy(false);
  };
  const close = (force: boolean) =>
    run(async () => {
      const answer = await ask<{ doubt: string; state: Closed; missed: Missed | null }>("close", { ...form, jobs: form.jobs ? 1 : "", force: force ? 1 : "" });
      setDoubt(answer.doubt);
      setMissed(answer.missed);
      if (answer.doubt) return;
      setMoved(answer.state);
      setOnward(false);
    });

  if (moved.mode && !onward) {
    return (
      <section className="kc-card kc-closing">
        <h2>{moved.mode === "move" ? "این سایت بسته است" : "صفحهٔ تعمیر روشن است"}</h2>
        <p className="kc-quiet">
          {moved.mode === "move" ? <>بازدیدکننده‌ها به <bdi dir="ltr">{domain(moved.url)}</bdi> می‌روند. </> : <>بازدیدکننده‌ها «{moved.title}» را می‌بینند. </>}
          ورود به پیشخوان و برگشت از درگاه پرداخت باز مانده‌اند. اگر افزونهٔ کوچ را خاموش کنید، سایت دوباره باز می‌شود.
        </p>
        <MissedOrders missed={missed} />
        <div className="kc-acts">
          {moved.mode === "repair" && <Button disabled={busy} onClick={() => { set({ mode: "move" }); setOnward(true); }}>سایت تازه آماده است</Button>}
          <Button kind="soft" busy={busy} onClick={() => run(async () => { await ask("open"); setMoved({ ...moved, mode: "" }); })}>باز کردن دوبارهٔ سایت</Button>
          {moved.mode === "repair" && <a className="kc-btn is-plain" href={boot.preview} target="_blank" rel="noreferrer">دیدن صفحه</a>}
        </div>
        {error && <Failure problem={error} from={source} />}
      </section>
    );
  }
  return (
    <form className="kc-card kc-closing" onSubmit={(event: FormEvent) => { event.preventDefault(); close(false); }}>
      <h2>{onward ? "بازدیدکننده‌ها به کجا بروند؟" : "بعد از انتقال، با این سایت چه کنیم؟"}</h2>
      {onward ? <p className="kc-quiet">تا نشانی تازه تأیید نشود، سایت در حالت تعمیر می‌ماند. بعد از آن، بازدیدکننده‌ها و گوگل به همان صفحه در سایت تازه می‌روند.</p> : <div className="kc-choice" role="radiogroup" aria-label="با این سایت چه کنیم؟">
        {([
          ["move", "برود به نشانی تازه", "بازدیدکننده‌ها و گوگل به همان صفحه در سایت تازه می‌روند. برای وقتی که این سایت دیگر لازم نیست."],
          ["repair", "بماند، در حالت تعمیر", "سایت سر جایش می‌ماند و بازدیدکننده‌ها فقط یک صفحه می‌بینند. خودتان عادی واردش می‌شوید."],
        ] as const).map(([mode, title, text]) => (
          <label key={mode}>
            <input type="radio" name="kooch-mode" checked={form.mode === mode} onChange={() => set({ mode })} />
            <span><b>{title}</b><small>{text}</small></span>
          </label>
        ))}
      </div>}
      {form.mode === "move" ? (
        <Field label="نشانی تازهٔ سایت" placeholder="https://example.com" required value={form.url} onChange={(event) => set({ url: event.target.value })} />
      ) : (
        <div className="kc-words">
          <Field label="عنوان صفحه" dir="rtl" required value={form.title} onChange={(event) => set({ title: event.target.value })} />
          <Field label="متن صفحه" dir="rtl" value={form.text} onChange={(event) => set({ text: event.target.value })} />
        </div>
      )}
      <div className="kc-options">
        <Switch on={form.jobs} change={(jobs) => set({ jobs })} label="کارهای زمان‌بندی‌شدهٔ این سایت هم بایستند" hint="پیامک، ایمیل و کارهای پس‌زمینه. اگر سایت تازه بالاست روشن بماند تا چیزی دو بار فرستاده نشود." />
      </div>
      <MissedOrders missed={missed} />
      {doubt && (
        <Notice kind="warn" title={onward ? "هنوز به نشانی تازه نمی‌روند" : "هنوز بسته نشد"}>
          <p>{doubt}</p>
          <Button kind="soft" busy={busy} onClick={() => close(true)}>{onward ? "نشانی درست است، بفرست" : "نشانی درست است، ببند"}</Button>
        </Notice>
      )}
      {error && <Failure problem={error} from={source} />}
      <div className="kc-acts">
        <Button type="submit" busy={busy}>{onward ? "فرستادن به نشانی تازه" : form.mode === "move" ? "بستن این سایت" : "روشن کردن صفحهٔ تعمیر"}</Button>
        {onward && <Button kind="plain" disabled={busy} onClick={() => { setOnward(false); setDoubt(""); setError(null); }}>برگشت</Button>}
      </div>
    </form>
  );
}

createRoot(document.getElementById("kooch")!).render(<App />);
