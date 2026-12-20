// Documentation checks (plain Node, no dependencies): run with `make check-docs`.
//  1. Typography: the text files of the repository use no U+2014 (house style).
//  2. Every relative link of a Markdown file points to a file that exists.
import { existsSync, readFileSync, readdirSync, statSync } from "node:fs";
import { dirname, join, relative } from "node:path";

const root = process.argv[2] ?? ".";
const FORBIDDEN = "\u2014";
const skipDirs = new Set([".git", "node_modules", "vendor", ".next", "storage", "certs", "coverage"]);
const skipFiles = new Set(["package-lock.json", "composer.lock", "schema.d.ts", "AGENTS.md"]);
// infra/redoc is a vendored third party bundle (VENDORED.txt)
const exempt = ["infra/redoc/"];
const textExt = /\.(md|mdx|ya?ml|json|php|ts|tsx|mts|mjs|js|css|sh|py|conf|template|ini|env|example|sql|txt|xml|toml)$/;

function* walk(dir) {
  for (const name of readdirSync(dir)) {
    if (skipDirs.has(name)) continue;
    const full = join(dir, name);
    if (statSync(full).isDirectory()) yield* walk(full);
    else yield full;
  }
}

const characters = [];
const links = [];
let scanned = 0;
let checked = 0;
for (const file of walk(root)) {
  const rel = relative(root, file).split("\\").join("/");
  const base = rel.split("/").pop();
  const isText = textExt.test(base) || ["Makefile", "Dockerfile", ".gitignore", ".env.example", "CODEOWNERS"].includes(base);
  if (!isText || skipFiles.has(base) || exempt.some((p) => rel.startsWith(p))) continue;
  scanned++;
  const content = readFileSync(file, "utf8");
  content.split("\n").forEach((line, i) => {
    if (line.includes(FORBIDDEN)) characters.push(`${rel}:${i + 1}: U+2014`);
  });
  if (!base.endsWith(".md")) continue;
  let fenced = false;
  content.split("\n").forEach((line, i) => {
    if (/^\s*```/.test(line)) fenced = !fenced;
    if (fenced) return;
    const targets = [
      ...[...line.replace(/`[^`]*`/g, "").matchAll(/\]\(([^)\s]+)\)/g)].map((m) => m[1]),
      ...[...line.matchAll(/<img[^>]+src="([^"]+)"/g)].map((m) => m[1]),
    ];
    for (const target of targets) {
      if (/^([a-z]+:|#)/i.test(target)) continue;
      checked++;
      const path = decodeURIComponent(target.split("#")[0]);
      if (!existsSync(join(dirname(file), path))) links.push(`${rel}:${i + 1}: broken link ${target}`);
    }
  });
}
console.log(`typography: ${scanned} files scanned, ${characters.length} found`);
console.log(`links: ${checked} relative links checked, ${links.length} broken`);

for (const p of [...characters, ...links].slice(0, 50)) console.log("  " + p);
process.exit(characters.length + links.length ? 1 : 0);
