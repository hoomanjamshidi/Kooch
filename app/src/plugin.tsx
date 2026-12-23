import { AnimatePresence, motion, MotionConfig } from "motion/react";
import { useEffect, useRef, useState, type FormEvent } from "react";
import { createRoot } from "react-dom/client";
import { domain, fa, size, when } from "./lib/format";
import { post, Refused, work, type Ask, type Pace } from "./lib/request";
import { Button, CopyButton, Field, More, Notice, Steps, Switch, Ticker } from "./parts/controls";
import { Donut } from "./parts/donut";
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
  created: number;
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
  days: number;
  can_lock: boolean;
  moved: Closed;
  preview: string;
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

function App() {
  const [job, setJob] = useState<Job | null>(null);
  const [packages, setPackages] = useState(boot.packages);
  const [fresh, setFresh] = useState<string | null>(null); // Package made in this visit.
  const [error, setError] = useState("");
  const [running, setRunning] = useState(false);
  const [skip, setSkip] = useState<string[]>([]);
  const [lock, setLock] = useState(false);
  const [moved, setMoved] = useState(boot.moved);
  const [paused, setPaused] = useState(boot.unfinished);
  const [pace, setPace] = useState<Pace>({ level: 1, answer: null, waiting: 0 });
  const top = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (!running) return;
    const stay = (event: BeforeUnloadEvent) => event.preventDefault();
    window.addEventListener("beforeunload", stay);
    return () => window.removeEventListener("beforeunload", stay);
  }, [running]);

  const run = async (id: string) => {
    setError("");
    setPaused(null);
    setRunning(true);
    try {
      await work<Job>(ask, { id }, (step) => {
        if (step.phase === "done") {
          setPackages((old) => [step as Package, ...old]);
          setFresh(step.id);
          setJob(null);
          return true;
        }
        setJob(step);
        if (step.phase === "ready") {
          setSkip(step.optional.filter((item) => !item.on).map((item) => item.path));
          return true;
        }
        return false;
      }, { asset: boot.asset, show: setPace });
      top.current?.scrollIntoView({ behavior: "smooth", block: "start" });
    } catch (problem) {
      setError((problem as Error).message);
      if (problem instanceof Refused && problem.code === 507) setJob(null); // The half-made package is gone; start over.
    }
    setRunning(false);
  };

  const begin = async () => {
    setError("");
    setFresh(null);
    setRunning(true);
    try {
      const { id } = await ask<{ id: string }>("create");
      setJob({ id, phase: "scan", files: 0, bytes: 0 } as Job);
      await run(id);
    } catch (problem) {
      setError((problem as Error).message);
      setRunning(false);
    }
  };

  const pack = async () => {
    if (!job) return;
    setRunning(true);
    try {
      await ask("confirm", { id: job.id, skip: JSON.stringify(skip), lock: lock ? 1 : "" });
      setJob({ ...job, phase: "database", tables: [0, 0], did: 0, progress: 0 });
      top.current?.scrollIntoView({ behavior: "smooth", block: "start" });
      await run(job.id);
    } catch (problem) {
      setError((problem as Error).message);
      setRunning(false);
    }
  };

  const phase = job?.phase;
  const packing = phase === "database" || phase === "files" || phase === "finish";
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
              <h1>{made ? "بار سایت بسته شد" : phase === "ready" ? "سایت آمادهٔ کوچ است" : "سایت را با خودتان ببرید"}</h1>
              <p>
                {made
                  ? "دو فایل زیر را بگیرید و در هاست تازه کنار هم آپلود کنید."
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
                {paused ? (
                  <>
                    <Button onClick={() => { setJob(paused); run(paused.id); }}>ادامهٔ ساخت قبلی</Button>
                    <Button kind="plain" onClick={begin}>از نو شروع کن</Button>
                  </>
                ) : phase === "ready" ? (
                  <Button onClick={pack} busy={running}>ساخت بسته</Button>
                ) : packing || phase === "scan" ? (
                  <p>{phase === "scan" ? `${fa(job!.files)} فایل پیدا شد…` : "تا پایان کار این صفحه را باز نگه دارید."}</p>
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
          <Notice kind="bad" title="کار متوقف شد">
            <p>{error}</p>
            {job && !running && <Button kind="soft" onClick={() => run(job.id)}>ادامه</Button>}
          </Notice>
        )}

        <AnimatePresence mode="wait">
          {phase === "ready" && (
            <motion.div key="ready" initial={{ opacity: 0, y: 14 }} animate={{ opacity: 1, y: 0 }} exit={{ opacity: 0 }}>
              <Found job={job!} skip={skip} setSkip={setSkip} lock={lock} setLock={setLock} pack={pack} busy={running} />
            </motion.div>
          )}
          {packing && (
            <motion.section key="pack" className="kc-card" initial={{ opacity: 0, y: 14 }} animate={{ opacity: 1, y: 0 }} exit={{ opacity: 0 }}>
              <Tasks
                items={[
                  { status: phase === "database" ? "run" : "ok", title: "پایگاه داده", text: phase === "database" ? `جدول ${fa(Math.min(job!.tables[0] + 1, job!.tables[1]))} از ${fa(job!.tables[1])}` : `${fa(job!.tables[1])} جدول` },
                  { status: phase === "files" ? "run" : phase === "finish" ? "ok" : "wait", title: "فایل‌ها", progress: phase === "files" ? job!.did / Math.max(1, job!.bytes) : undefined, text: phase === "database" ? `${fa(job!.files)} فایل` : `${size(job!.did)} از ${size(job!.bytes)}` },
                  { status: phase === "finish" ? "run" : "wait", title: "بستن بسته و ساخت اینستالر" },
                ]}
              />
              {running && <PaceLine pace={{ ...pace, level: Math.max(pace.level, job!.level ?? 0) }} watched />}
            </motion.section>
          )}
        </AnimatePresence>

        {packages.length > (made ? 1 : 0) && !running && (
          <section className="kc-old">
            <h2>بسته‌های قبلی</h2>
            {packages.filter((item) => item.id !== fresh).map((item) => (
              <OldPackage key={item.id} item={item} remove={async () => setPackages(await ask<Package[]>("delete", { id: item.id }))} />
            ))}
          </section>
        )}
        {!job && !running && <Closing moved={moved} setMoved={setMoved} />}
      </div>
    </MotionConfig>
  );
}

/** Result of the scan: sizes, and what may stay behind. */
function Found({ job, skip, setSkip, lock, setLock, pack, busy }: { job: Job; skip: string[]; setSkip: (paths: string[]) => void; lock: boolean; setLock: (on: boolean) => void; pack: () => void; busy: boolean }) {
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
        <Switch
          on={lock}
          change={setLock}
          disabled={!boot.can_lock}
          label="بسته رمز داشته باشد"
          hint={boot.can_lock ? "زیپ رمزگذاری می‌شود و اینستالر بدون رمز کار نمی‌کند. وقتی لازم است که بسته را برای کسی می‌فرستید یا جایی نگه می‌دارید. ساخت و نصب کمی بیشتر طول می‌کشد." : "افزونهٔ openssl در PHP این هاست خاموش است و رمزگذاری ممکن نیست."}
        />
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

/** After the move: send visitors to the new address or show them one page; or open this site again. */
function Closing({ moved, setMoved }: { moved: Closed; setMoved: (state: Closed) => void }) {
  const [form, setForm] = useState<Closed>({ ...moved, mode: moved.mode || "move" });
  const [doubt, setDoubt] = useState("");
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const set = (part: Partial<Closed>) => {
    setForm({ ...form, ...part });
    setDoubt("");
  };

  const run = async (act: () => Promise<void>) => {
    setError("");
    setBusy(true);
    try {
      await act();
    } catch (problem) {
      setError(problem instanceof Refused ? problem.message : "پاسخی از سایت نیامد. دوباره امتحان کنید.");
    }
    setBusy(false);
  };
  const close = (force: boolean) =>
    run(async () => {
      const answer = await ask<{ doubt: string; state: Closed }>("close", { ...form, jobs: form.jobs ? 1 : "", force: force ? 1 : "" });
      setDoubt(answer.doubt);
      if (!answer.doubt) setMoved(answer.state);
    });

  if (moved.mode) {
    return (
      <section className="kc-card kc-closing">
        <h2>{moved.mode === "move" ? "این سایت بسته است" : "صفحهٔ تعمیر روشن است"}</h2>
        <p className="kc-quiet">
          {moved.mode === "move" ? <>بازدیدکننده‌ها به <bdi dir="ltr">{domain(moved.url)}</bdi> می‌روند. </> : <>بازدیدکننده‌ها «{moved.title}» را می‌بینند. </>}
          ورود به پیشخوان و برگشت از درگاه پرداخت باز مانده‌اند. اگر افزونهٔ کوچ را خاموش کنید، سایت دوباره باز می‌شود.
        </p>
        <div className="kc-acts">
          <Button kind="soft" busy={busy} onClick={() => run(async () => { await ask("open"); setMoved({ ...moved, mode: "" }); })}>باز کردن دوبارهٔ سایت</Button>
          {moved.mode === "repair" && <a className="kc-btn is-plain" href={boot.preview} target="_blank" rel="noreferrer">دیدن صفحه</a>}
        </div>
        {error && <Notice kind="bad">{error}</Notice>}
      </section>
    );
  }
  return (
    <form className="kc-card kc-closing" onSubmit={(event: FormEvent) => { event.preventDefault(); close(false); }}>
      <h2>بعد از انتقال، با این سایت چه کنیم؟</h2>
      <div className="kc-choice" role="radiogroup" aria-label="با این سایت چه کنیم؟">
        {([
          ["move", "برود به نشانی تازه", "بازدیدکننده‌ها و گوگل به همان صفحه در سایت تازه می‌روند. برای وقتی که این سایت دیگر لازم نیست."],
          ["repair", "بماند، در حالت تعمیر", "سایت سر جایش می‌ماند و بازدیدکننده‌ها فقط یک صفحه می‌بینند. خودتان عادی واردش می‌شوید."],
        ] as const).map(([mode, title, text]) => (
          <label key={mode}>
            <input type="radio" name="kooch-mode" checked={form.mode === mode} onChange={() => set({ mode })} />
            <span><b>{title}</b><small>{text}</small></span>
          </label>
        ))}
      </div>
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
      {doubt && (
        <Notice kind="warn" title="هنوز بسته نشد">
          <p>{doubt}</p>
          <Button kind="soft" busy={busy} onClick={() => close(true)}>نشانی درست است، ببند</Button>
        </Notice>
      )}
      {error && <Notice kind="bad">{error}</Notice>}
      <div className="kc-acts">
        <Button type="submit" busy={busy}>{form.mode === "move" ? "بستن این سایت" : "روشن کردن صفحهٔ تعمیر"}</Button>
      </div>
    </form>
  );
}

createRoot(document.getElementById("kooch")!).render(<App />);
