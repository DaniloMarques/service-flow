// CPF and CNPJ on the client (US-CUS-02, BR-CUS-02, BR-CUS-03): the same check digits as the server, so a typo is told while typing.
// The server decides (conventions.md 6); this only saves a round trip. The CNPJ may have letters: each character counts as
// its ASCII code minus 48, modulus 11 with weights 2 to 9 from the right, exactly as DocumentNumber.php does.

export type DocumentKind = "cpf" | "cnpj";

/** Drops the mask and the blanks and upper-cases the letters of the alphanumeric CNPJ. */
export function normalizeDocument(raw: string): string {
  return raw.replace(/[\s./-]/g, "").toUpperCase();
}

export function isValidCpf(value: string): boolean {
  if (!/^\d{11}$/.test(value) || /^(\d)\1{10}$/.test(value)) return false;
  for (const length of [9, 10]) {
    let sum = 0;
    for (let i = 0; i < length; i += 1) {
      sum += Number(value[i]) * (length + 1 - i);
    }
    const digit = sum % 11 < 2 ? 0 : 11 - (sum % 11);
    if (Number(value[length]) !== digit) return false;
  }
  return true;
}

export function isValidCnpj(value: string): boolean {
  if (!/^[0-9A-Z]{12}\d{2}$/.test(value) || /^(.)\1{13}$/.test(value))
    return false;
  for (const length of [12, 13]) {
    let sum = 0;
    let weight = 2;
    for (let i = length - 1; i >= 0; i -= 1) {
      sum += (value.charCodeAt(i) - 48) * weight;
      weight = weight === 9 ? 2 : weight + 1;
    }
    const digit = sum % 11 < 2 ? 0 : 11 - (sum % 11);
    if (Number(value[length]) !== digit) return false;
  }
  return true;
}

/** Which document it is, when it is a valid CPF or CNPJ. */
export function documentKind(raw: string): DocumentKind | null {
  const value = normalizeDocument(raw);
  if (isValidCpf(value)) return "cpf";
  if (isValidCnpj(value)) return "cnpj";
  return null;
}

/** `null` when the document is fine for the type of customer, otherwise the reason (the codes of the server). */
export function documentProblem(
  type: "individual" | "company",
  raw: string,
): "document_invalid" | "document_type_mismatch" | null {
  const kind = documentKind(raw);
  if (kind === null) return "document_invalid";
  return kind === (type === "company" ? "cnpj" : "cpf")
    ? null
    : "document_type_mismatch";
}

/**
 * The mask while typing. CPF: 000.000.000-00, digits only. CNPJ: 00.000.000/0000-00, letters allowed in every position
 * (the mask must not stop the alphanumeric CNPJ, BR-CUS-03). Whatever the person types beyond the length is dropped.
 */
export function maskDocument(
  type: "individual" | "company",
  raw: string,
): string {
  if (type === "individual") {
    const d = raw.replace(/\D/g, "").slice(0, 11);
    return d
      .replace(/^(\d{3})(\d)/, "$1.$2")
      .replace(/^(\d{3})\.(\d{3})(\d)/, "$1.$2.$3")
      .replace(/^(\d{3})\.(\d{3})\.(\d{3})(\d)/, "$1.$2.$3-$4");
  }
  const c = raw
    .toUpperCase()
    .replace(/[^0-9A-Z]/g, "")
    .slice(0, 14);
  return c
    .replace(/^(.{2})(.)/, "$1.$2")
    .replace(/^(.{2})\.(.{3})(.)/, "$1.$2.$3")
    .replace(/^(.{2})\.(.{3})\.(.{3})(.)/, "$1.$2.$3/$4")
    .replace(/^(.{2})\.(.{3})\.(.{3})\/(.{4})(.)/, "$1.$2.$3/$4-$5");
}

/**
 * A term with seven digits or more, whatever else it holds (a phone, a document that is not complete or has a typo, "cpf 123.456.789-09",
 * a number with a letter). It is searched, but it is never put in the address of the page: the part of a CPF that was typed
 * is still a CPF, and a prefix or a letter does not change that.
 */
export function carriesLongNumber(raw: string): boolean {
  return raw.replace(/\D/g, "").length >= 7;
}
