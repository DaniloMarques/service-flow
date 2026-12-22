// What the browser checks of a file before it asks the API for a URL: the same four types and the same 10 MB as the server (data-model.md 5.3,
// US-WO-28). It only saves a trip; the server and the verification of the object are the barriers that hold.

export const MAX_BYTES = 10 * 1024 * 1024;

/** The types the API accepts and the extensions each may have (the server refuses a name whose extension says another type). */
export const TYPES = {
  "image/jpeg": {
    extensions: ["jpg", "jpeg", "jpe", "jfif"],
    canonical: "jpg",
  },
  "image/png": { extensions: ["png"], canonical: "png" },
  "image/webp": { extensions: ["webp"], canonical: "webp" },
  "application/pdf": { extensions: ["pdf"], canonical: "pdf" },
} as const;

export type AttachmentType = keyof typeof TYPES;

/** The value of the `accept` attribute of the file chooser. */
export const ACCEPT = Object.keys(TYPES).join(",");

export function isImage(type: string): boolean {
  return type.startsWith("image/");
}

function extensionOf(name: string): string | null {
  const dot = name.lastIndexOf(".");
  return dot > 0 && dot < name.length - 1
    ? name.slice(dot + 1).toLowerCase()
    : null;
}

/** The allowed type of a file: by the type the browser reports, or by the extension when it reports none (some phones do not). Null when it is not one of the four. */
export function typeOf(file: {
  name: string;
  type: string;
}): AttachmentType | null {
  const reported = file.type.toLowerCase();
  if (reported === "image/jpg") return "image/jpeg";
  if (reported in TYPES) return reported as AttachmentType;
  if (reported !== "") return null;
  const extension = extensionOf(file.name);
  for (const [type, rule] of Object.entries(TYPES)) {
    if (
      extension !== null &&
      (rule.extensions as readonly string[]).includes(extension)
    )
      return type as AttachmentType;
  }
  return null;
}

export type FileProblem = "empty" | "too_large" | "type";

export function checkFile(file: {
  name: string;
  type: string;
  size: number;
}): { ok: true; type: AttachmentType } | { ok: false; problem: FileProblem } {
  const type = typeOf(file);
  if (type === null) return { ok: false, problem: "type" };
  if (file.size === 0) return { ok: false, problem: "empty" };
  if (file.size > MAX_BYTES) return { ok: false, problem: "too_large" };
  return { ok: true, type };
}

// the control characters, separators and direction overrides that the API refuses in a name
const UNSAFE =
  /[\\/\u0000-\u001f\u007f\u202a-\u202e\u2066-\u2069\u200e\u200f]/g;

/**
 * The name sent to the API: no path, no control or direction-override character, at most 255 characters, and an extension that fits the type
 * (a camera that names a JPEG ".heic" gets ".jpg"). The API refuses what is left unsafe; this is the polite version of that refusal.
 */
export function safeName(name: string, type: AttachmentType): string {
  let clean = name.replace(UNSAFE, "_").trim();
  if (clean.replace(/[.\s]/g, "") === "") clean = "arquivo";

  const rule = TYPES[type];
  const extension = extensionOf(clean);
  if (
    extension !== null &&
    !(rule.extensions as readonly string[]).includes(extension)
  ) {
    clean = `${clean.slice(0, clean.lastIndexOf("."))}.${rule.canonical}`;
  }

  if (clean.length > 255) {
    const kept = extensionOf(clean);
    const suffix = kept === null ? "" : `.${kept}`;
    clean = clean.slice(0, 255 - suffix.length) + suffix;
  }
  return clean;
}

const SIZE = new Intl.NumberFormat("pt-BR", { maximumFractionDigits: 1 });

export function formatBytes(bytes: number): string {
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 * 1024) return `${SIZE.format(bytes / 1024)} KB`;
  return `${SIZE.format(bytes / (1024 * 1024))} MB`;
}

export function newKey(): string {
  return typeof crypto !== "undefined" &&
    typeof crypto.randomUUID === "function"
    ? crypto.randomUUID()
    : `${Date.now()}-${Math.random().toString(16).slice(2)}`;
}
