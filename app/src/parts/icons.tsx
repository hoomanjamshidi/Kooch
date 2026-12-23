/** Line icons of the two screens (24px grid). */
const PATHS = {
  check: "m5 12.5 4.5 4.5L19 7.5",
  copy: "M9 9h10v11H9zM5 15V4h10",
  down: "M12 4v11m0 0 4.5-4.5M12 15l-4.5-4.5M5 20h14",
  trash: "M5 7h14M10 7V4.5h4V7m-7.5 0 .8 13h9.4l.8-13M10.5 11v5.5m3-5.5v5.5",
  alert: "M12 8v5m0 3.2v.1M10.4 4.3 2.9 17.4A1.8 1.8 0 0 0 4.5 20h15a1.8 1.8 0 0 0 1.6-2.6L13.6 4.3a1.8 1.8 0 0 0-3.2 0Z",
  chevron: "m7 10 5 5 5-5",
  eye: "M2.5 12S6 5.5 12 5.5 21.5 12 21.5 12 18 18.5 12 18.5 2.5 12 2.5 12Zm9.5 2.8a2.8 2.8 0 1 0 0-5.6 2.8 2.8 0 0 0 0 5.6Z",
  back: "M19 12H5m0 0 5.5-5.5M5 12l5.5 5.5",
} as const;

export function Icon({ name, size = 20 }: { name: keyof typeof PATHS; size?: number }) {
  return (
    <svg className="kc-ico" width={size} height={size} viewBox="0 0 24 24" aria-hidden="true">
      <path d={PATHS[name]} />
    </svg>
  );
}

/** The logo: a browser window that has left its old place, still marked by a dashed frame. */
export function Logo() {
  return (
    <svg className="kc-logo" viewBox="0 0 64 64" aria-hidden="true">
      <path fill="none" stroke="#14204a" strokeWidth="3.6" strokeLinecap="round" strokeDasharray="6.5 6.2" strokeOpacity=".45" d="M23 17.5V13a6.5 6.5 0 0 1 6.5-6.5h24a6.5 6.5 0 0 1 6.5 6.5v21a6.5 6.5 0 0 1-6.5 6.5H52" />
      <path fill="#f0603a" d="M10.5 20.5h30A7.5 7.5 0 0 1 48 28v3.5H3V28a7.5 7.5 0 0 1 7.5-7.5Z" />
      <path fill="#14204a" d="M3 34.5h45V51a7.5 7.5 0 0 1-7.5 7.5h-30A7.5 7.5 0 0 1 3 51Z" />
      <g fill="#fff">
        <circle cx="41" cy="26" r="1.9" />
        <circle cx="35" cy="26" r="1.9" />
        <circle cx="29" cy="26" r="1.9" />
      </g>
      <path fill="none" stroke="#ffc54a" strokeWidth="4.4" strokeLinecap="round" strokeLinejoin="round" d="M34.5 46.5h-18m6.5-6.5-6.5 6.5 6.5 6.5" />
    </svg>
  );
}

/** A bird of the flock. */
export function Bird({ className = "" }: { className?: string }) {
  return (
    <svg className={`kc-bird ${className}`} viewBox="0 0 40 24" aria-hidden="true">
      <path className="kc-wing" d="M20 20C16.5 11.5 10.5 6.5 1 5c8-3.5 16-.5 19 9 3-9.5 11-12.5 19-9-9.5 1.5-15.5 6.5-19 15Z" />
    </svg>
  );
}
