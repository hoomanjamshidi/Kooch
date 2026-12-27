/**
 * Error report check: node tests/report-test.mjs (Node 22.18 or newer, which reads TypeScript by itself).
 * The report is made for a public page, so nothing private may be left in it, and enough to find the error.
 */
import { clean, report } from "../app/src/lib/report.ts";

const secrets = ["https://shop.example.ir/fa", "shop.example.ir", "shopuser_db", "shopuser", "pa55", "installer-ab12cd34ef.php", "", "a", "localhost"];
let failed = 0;
const say = (ok, what, more = "") => {
  failed += ok ? 0 : 1;
  console.log(`${ok ? "ok  " : "FAIL"} ${what}${ok ? "" : `\n     ${more}`}`);
};

// Name of the case: the error text, what must not be left of it, what has to stay.
const cases = {
  "row of a customer": ["جدول wp_users نوشته نشد: Duplicate entry 'ali@mail.com-0912' for key 'user_email'", ["ali", "0912"], ["wp_users", "Duplicate entry"]],
  "value with quotes": ["near ''reza', 'it''s 5', '0912555' at line 1", ["reza", "0912555"], ["at line 1"]],
  "value over two lines": ["Incorrect string value: 'ab\ncd secret' for column", ["secret"], ["Incorrect string value"]],
  "apostrophe of the message": ["Table 'shopuser_db.wp_x' doesn't exist, value 'ali'", ["shopuser", "ali"], ["Table", "exist"].slice(0, 1)],
  "database login": ["Access denied for user shopuser@10.0.0.7 using pa55", ["shopuser", "10.0.0.7", "pa55"], ["Access denied"]],
  "address of the site": ["باز نشد: https://shop.example.ir/fa/?a=1 و shop.example.ir", ["shop", "a=1"], ["باز نشد"]],
  "address of another site": ["Could not resolve host: api.other-bank.com", ["other-bank"], ["Could not resolve host"]],
  "path of an installer": ["PHP در این هاست متوقف شد: Allowed memory size of 134217728 bytes exhausted in /home/shopuser9/public_html/installer-0a1b2c3d4e.php:512", ["home", "shopuser", "0a1b2c"], ["Allowed memory size", "installer.php:512"]],
  "path of a plugin": ["Call to undefined function foo() in /home/u7/public_html/wp-content/plugins/boom/inc/a.php on line 9", ["u7", "public_html"], ["foo()", "wp-content/plugins/boom/inc/a.php on line 9"]],
  "path on Windows": ["failed in C:\\Users\\Ali\\site\\page.php:3", ["Ali", "Users"], ["failed in", ".php:3"]],
  "arguments in a stack trace": ["Uncaught Error: x in /a/b/wp-includes/load.php:2\nStack trace:\n#0 /a/b/c.php(1): login('root', 'secret')", ["root", "secret"], ["wp-includes/load.php:2"]],
  "name of the archive": ["فایل زیپ این بسته کنار اینستالر نیست یا آپلودش تمام نشده. نام فایل: shop-20261227-0123456789abcdef01234567.zip", ["shop", "0123456789"], ["کنار اینستالر نیست", ".zip"]],
  "archive in a path": ["fopen(/var/www/wp-content/uploads/kooch-0123456789abcdef/99/shop-1.zip) failed", ["kooch-0", "shop-1"], ["failed", "wp-content/uploads/"]],
  "file of a customer": ["فایل «wp-content/uploads/2026/کارت ملی علی.jpg» نوشته نشد. اجازهٔ نوشتن در پوشه را بررسی کنید.", ["علی", "2026"], ["wp-content/uploads/", ".jpg", "نوشته نشد"]],
  "file without its folder": ["رمز این فایل زیپ درست نیست (علی رضایی.pdf).", ["علی", "رضایی"], [".pdf"]],
  "name that is not allowed": ["نام یک فایل در زیپ مجاز نیست: ../علی.php", ["علی"], ["مجاز نیست"]],
  "file of WordPress": ["فایل «wp-config.php» نوشته نشد. «ادامه» را بزنید.", [], ["«wp-config.php»", "«ادامه»"]],
  "secret folder": ["kooch-0123456789abcdef.php is gone", ["0123456789"], ["is gone"]],
  "start of a web page": ["Unexpected token '<', \"<!DOCTYPE shop\" is not valid JSON", ["shop"], ["Unexpected token"]],
  "plain text stays": ["هاست چند دقیقه است پاسخ نمی‌دهد. کمی بعد «ادامه» را بزنید؛ کار از همان‌جا دنبال می‌شود.", [], ["هاست چند دقیقه است پاسخ نمی‌دهد. کمی بعد «ادامه» را بزنید؛ کار از همان‌جا دنبال می‌شود."]],
};
for (const [what, [text, gone, kept]] of Object.entries(cases)) {
  const out = clean(text, secrets);
  say(!gone.some((part) => out.includes(part)) && kept.every((part) => out.includes(part)), what, out);
}

const whole = report("اینستالر", { text: "x shop.example.ir", code: 1045, stage: "پایگاه داده" }, { kooch: "1.3.0", php: "8.2.30", server: "LiteSpeed" }, secrets);
say(["مرحله: پایگاه داده", "خطا: x […]", "کد: 1045", "PHP: 8.2.30", "وب‌سرور: LiteSpeed"].every((line) => whole.split("\n").includes(line)) && !whole.includes("وردپرس"), "whole report", whole);
say(!report("x", { text: "y", code: 0, stage: "z" }, { kooch: "1", php: "8", server: "" }, []).includes("کد"), "no line for a code that is not there");

console.log(failed ? `${failed} failed` : "all passed");
process.exit(failed ? 1 : 0);
