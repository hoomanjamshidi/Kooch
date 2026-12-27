/**
 * The error report that an owner may put on a public page: versions, stage and error text, and nothing that names the
 * site or its customers. Error texts can do that: MySQL repeats the value it stumbled over, PHP the path of a file.
 * Checked by tests/report-test.mjs, which runs this file as it is: no imports here.
 */

/** Something that went wrong, and where. */
export interface Problem {
  text: string;
  code: number; // 0 when there is none.
  stage: string;
}

export interface About {
  kooch: string;
  php: string;
  server: string;
  wp?: string;
}

const HIDDEN = "[…]";

/** Paths that say something about the software; any other may carry the name of a customer or of a package. */
const SOFTWARE = /^(?:wp-(?:admin|includes)|wp-content\/(?:plugins|themes|mu-plugins))(?:\/|$)|^(?:wp-[\w-]+\.php|index\.php|\.htaccess|xmlrpc\.php|class-[\w-]+\.php)$/;

/** A path as it may be shown: whole for software, else only the kind of file. */
function path(name: string): string {
  const inside = name.replace(/\\/g, "/").replace(/^.*?\/(?=wp-(?:content|admin|includes)\/)/, "");
  const short = /^(?:[a-z]:)?\//i.test(inside) ? inside.replace(/^.*\//, "") : inside;
  if (SOFTWARE.test(short)) return short;
  if (/^installer[^/]*\.php$/.test(short)) return "installer.php";
  return (short.startsWith("wp-content/uploads") ? "wp-content/uploads/" : "") + HIDDEN + (/\.[a-z0-9]{1,5}$/i.exec(short)?.[0] ?? "");
}

/**
 * An error text without anything private.
 *
 * @param secrets What this screen knows of the site: addresses, file names, database login.
 */
export function clean(text: string, secrets: string[]): string {
  const known = [...new Set(secrets.map((value) => value.trim()))]
    .filter((value) => value.length > 1 && value !== "localhost")
    .sort((a, b) => b.length - a.length);
  const shapes = text
    .split(/\r?\n(?:Stack trace:|#0 )/)[0] // Its lines show the arguments of functions.
    .replace(/(\w)n't\b/g, "$1n’t") // Not the beginning of a quoted value.
    .replace(/'.*'/gs, `'${HIDDEN}'`) // From the first quote to the last: a value may contain quotes itself.
    .replace(/".*"/gs, `"${HIDDEN}"`)
    .replace(/\bhttps?:\/\/[^\s«»]+/gi, HIDDEN)
    .replace(/[^\s«»()<>]+@[^\s«»()<>]+/g, HIDDEN)
    .replace(/(فایل|پوشهٔ) «([^»]*)»/g, (_, word: string, name: string) => `${word} «${path(name)}»`)
    .replace(/(مجاز نیست: |نام فایل: )(.+)$/gm, (_, word: string, name: string) => word + path(name))
    .replace(/\(([^()]*\.[a-z0-9]{1,5})\)/gi, (_, name: string) => `(${path(name)})`)
    .replace(/(?:\b[a-z]:)?(?:[\\/][^\s\\/:«»()[\]]+){2,}/gi, (name) => path(name))
    .replace(/[^\s«»()/]+\.(?:zip|sql)\b/gi, (name) => path(name))
    .replace(/\binstaller-[\w-]+\.php/g, "installer.php")
    .replace(/\b(?=[a-f]*\d)[0-9a-f]{10,}\b/gi, HIDDEN)
    .replace(/\b\d{1,3}(?:\.\d{1,3}){3}\b/g, HIDDEN)
    .replace(/\b(?:[a-z0-9-]+\.)+[a-z]{2,}\b/gi, (name) => (/\.(?:php|js|css|html?|json|txt|ini|xml|lock|tmp|log)$/i.test(name) ? name : HIDDEN));
  // Last: a hole in the middle of a path or an address would hide its shape.
  return known.reduce((out, value) => out.split(value).join(HIDDEN), shapes).slice(0, 800).trim();
}

/** The whole report, one fact per line. */
export function report(side: string, problem: Problem, about: About, secrets: string[]): string {
  return [
    "گزارش خطای کوچ",
    `کجا: ${side}`,
    `مرحله: ${problem.stage}`,
    `خطا: ${clean(problem.text, secrets)}`,
    problem.code ? `کد: ${problem.code}` : "",
    `کوچ: ${about.kooch}`,
    `PHP: ${about.php}`,
    about.wp ? `وردپرس: ${about.wp}` : "",
    about.server ? `وب‌سرور: ${about.server}` : "",
  ].filter(Boolean).join("\n");
}
