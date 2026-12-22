import { describe, expect, it } from "vitest";

import {
  documentKind,
  documentProblem,
  isValidCnpj,
  isValidCpf,
  maskDocument,
  normalizeDocument,
} from "./document";

// US-CUS-02: the client mirrors the check digits of the server (DocumentNumber.php), including the alphanumeric CNPJ.

describe("CPF", () => {
  it.each([
    ["529.982.247-25", true],
    ["52998224725", true],
    ["123.456.789-09", true],
    ["529.982.247-26", false],
    ["111.111.111-11", false],
    ["000.000.000-00", false],
    ["12345", false],
    ["529.982.24A-25", false],
  ])("%s is %s", (value, valid) => {
    expect(isValidCpf(normalizeDocument(value))).toBe(valid);
  });
});

describe("CNPJ", () => {
  it.each([
    ["11.222.333/0001-81", true],
    ["12.345.678/0001-95", true],
    // the example of the Receita Federal, with letters: ASCII minus 48 and modulus 11
    ["12.ABC.345/01DE-35", true],
    ["12.abc.345/01de-35", true],
    ["11.222.333/0001-82", false],
    ["12.ABC.345/01DE-36", false],
    ["12.ABC.345/01DE-AB", false],
    ["00.000.000/0000-00", false],
    ["AA.AAA.AAA/AAAA-00", false],
  ])("%s is %s", (value, valid) => {
    expect(isValidCnpj(normalizeDocument(value))).toBe(valid);
  });
});

describe("the kind and the problem for the type of customer", () => {
  it("tells a CPF from a CNPJ", () => {
    expect(documentKind("529.982.247-25")).toBe("cpf");
    expect(documentKind("11.222.333/0001-81")).toBe("cnpj");
    expect(documentKind("529.982.247-26")).toBeNull();
    expect(documentKind("(11) 98888-7777")).toBeNull();
  });

  it("uses the codes of the server", () => {
    expect(documentProblem("individual", "529.982.247-25")).toBeNull();
    expect(documentProblem("company", "11.222.333/0001-81")).toBeNull();
    expect(documentProblem("individual", "11.222.333/0001-81")).toBe(
      "document_type_mismatch",
    );
    expect(documentProblem("company", "529.982.247-25")).toBe(
      "document_type_mismatch",
    );
    expect(documentProblem("individual", "111.111.111-11")).toBe(
      "document_invalid",
    );
    expect(documentProblem("company", "11.222.333/0001-82")).toBe(
      "document_invalid",
    );
  });
});

describe("the mask while typing", () => {
  it("CPF: digits only, 000.000.000-00", () => {
    expect(maskDocument("individual", "5")).toBe("5");
    expect(maskDocument("individual", "52998")).toBe("529.98");
    expect(maskDocument("individual", "529982247")).toBe("529.982.247");
    expect(maskDocument("individual", "52998224725")).toBe("529.982.247-25");
    expect(maskDocument("individual", "5299822472599")).toBe("529.982.247-25");
    expect(maskDocument("individual", "529.982.247-25")).toBe("529.982.247-25");
    expect(maskDocument("individual", "abc529")).toBe("529");
  });

  it("CNPJ: letters are kept in every position and upper-cased (BR-CUS-03)", () => {
    expect(maskDocument("company", "12abc345")).toBe("12.ABC.345");
    expect(maskDocument("company", "12ABC34501DE35")).toBe(
      "12.ABC.345/01DE-35",
    );
    expect(maskDocument("company", "12.ABC.345/01DE-35")).toBe(
      "12.ABC.345/01DE-35",
    );
    expect(maskDocument("company", "12ABC34501DE35999")).toBe(
      "12.ABC.345/01DE-35",
    );
    expect(maskDocument("company", "12.345.678/0001-95")).toBe(
      "12.345.678/0001-95",
    );
  });
});
