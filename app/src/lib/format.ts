/** Number, size and date texts in Persian. */

export const fa = (value: number | string) =>
  typeof value === "number" ? value.toLocaleString("fa-IR") : value.replace(/\d/g, (d) => "۰۱۲۳۴۵۶۷۸۹"[Number(d)]);

export function size(bytes: number): string {
  const units = ["بایت", "کیلوبایت", "مگابایت", "گیگابایت"];
  let unit = 0;
  while (bytes >= 1024 && unit < 3) {
    bytes /= 1024;
    unit++;
  }
  return `${bytes.toLocaleString("fa-IR", { maximumFractionDigits: unit > 1 && bytes < 100 ? 1 : 0 })} ${units[unit]}`;
}

/** «۲ دی، ۲۳:۴۵» from a Unix time. */
export const when = (time: number) =>
  new Date(time * 1000).toLocaleString("fa-IR", { day: "numeric", month: "long", hour: "2-digit", minute: "2-digit" });

/** «example.com/shop» from an address. */
export const domain = (url: string) => decodeURI(url.replace(/^https?:\/\//, "").replace(/\/$/, ""));

/** What stands after the @ of a mailbox on this address: no «www», no port, no folder. */
export const mailbox = (url: string) => url.trim().replace(/^https?:\/\/(?:www\.)?/i, "").replace(/[/:?#].*$/, "");

export async function copy(text: string): Promise<void> {
  if (navigator.clipboard && window.isSecureContext) {
    await navigator.clipboard.writeText(text);
    return;
  }
  const field = document.createElement("textarea"); // http pages have no clipboard API.
  field.value = text;
  document.body.append(field);
  field.select();
  document.execCommand("copy");
  field.remove();
}
