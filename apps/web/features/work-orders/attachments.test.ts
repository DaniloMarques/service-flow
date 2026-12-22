import { describe, expect, it } from "vitest";

import {
  checkFile,
  formatBytes,
  MAX_BYTES,
  safeName,
  typeOf,
} from "./attachments";

const file = (name: string, type: string, size = 100) => ({ name, type, size });

describe("o arquivo é conferido antes de pedir a URL, com as mesmas regras do servidor (US-WO-28)", () => {
  it("accepts the four types by the type the browser reports, and by the extension when it reports none", () => {
    expect(typeOf(file("a.jpg", "image/jpeg"))).toBe("image/jpeg");
    expect(typeOf(file("a.png", "image/png"))).toBe("image/png");
    expect(typeOf(file("a.webp", "image/webp"))).toBe("image/webp");
    expect(typeOf(file("a.pdf", "application/pdf"))).toBe("application/pdf");
    expect(typeOf(file("a.jpg", "image/jpg"))).toBe("image/jpeg");
    expect(typeOf(file("FOTO.JPEG", ""))).toBe("image/jpeg");
    expect(typeOf(file("laudo.PDF", ""))).toBe("application/pdf");
  });

  it("refuses SVG, HTML, executables, GIF and HEIC, whatever the name says", () => {
    for (const [name, type] of [
      ["a.svg", "image/svg+xml"],
      ["a.html", "text/html"],
      ["a.exe", "application/x-msdownload"],
      ["a.gif", "image/gif"],
      ["a.heic", "image/heic"],
      ["foto.jpg", "text/html"],
      ["a.exe", ""],
      ["semextensao", ""],
    ] as const) {
      expect(checkFile(file(name, type))).toEqual({
        ok: false,
        problem: "type",
      });
    }
  });

  it("refuses an empty file and one above 10 MB, and accepts exactly 10 MB", () => {
    expect(checkFile(file("a.jpg", "image/jpeg", 0))).toEqual({
      ok: false,
      problem: "empty",
    });
    expect(checkFile(file("a.jpg", "image/jpeg", MAX_BYTES + 1))).toEqual({
      ok: false,
      problem: "too_large",
    });
    expect(checkFile(file("a.jpg", "image/jpeg", MAX_BYTES))).toEqual({
      ok: true,
      type: "image/jpeg",
    });
  });

  it("makes a name that the server accepts: no path, no control or direction character, 255 characters at most, an extension that fits the type", () => {
    expect(safeName("../../etc/passwd.jpg", "image/jpeg")).toBe(
      ".._.._etc_passwd.jpg",
    );
    expect(safeName("a\r\nb\u202Efdp.jpg", "image/jpeg")).toBe("a__b_fdp.jpg");
    expect(safeName("..", "image/jpeg")).toBe("arquivo");
    expect(safeName("   ", "application/pdf")).toBe("arquivo");
    expect(safeName("IMG_0001.HEIC", "image/jpeg")).toBe("IMG_0001.jpg");
    expect(safeName("camera", "image/jpeg")).toBe("camera");
    expect(safeName("Relatório técnico.PDF", "application/pdf")).toBe(
      "Relatório técnico.PDF",
    );
    const long = safeName(`${"a".repeat(400)}.png`, "image/png");
    expect(long).toHaveLength(255);
    expect(long.endsWith(".png")).toBe(true);
  });

  it("writes the size in pt-BR", () => {
    expect(formatBytes(512)).toBe("512 B");
    expect(formatBytes(1536)).toBe("1,5 KB");
    expect(formatBytes(2 * 1024 * 1024)).toBe("2 MB");
  });
});
