import { describe, expect, it } from "vitest";

import {
  categorySchema,
  priceToApi,
  priceToField,
  serviceSchema,
} from "./schemas";

const valid = {
  category_id: "c1",
  name: "Limpeza",
  description: "",
  estimated_duration_minutes: "60",
  reference_price: "",
  instructions: "",
};

describe("validação do serviço (BR-SVC-02), a mesma faixa do servidor", () => {
  it.each([
    ["5", true],
    ["1440", true],
    ["4", false],
    ["1441", false],
    ["0", false],
    ["", false],
    ["60,5", false],
    ["uma hora", false],
  ])("duração %j", (value, ok) => {
    expect(
      serviceSchema.safeParse({ ...valid, estimated_duration_minutes: value })
        .success,
    ).toBe(ok);
  });

  it.each([
    ["", true],
    ["0", true],
    ["180", true],
    ["180,5", true],
    ["180.50", true],
    ["9999999999,99", true],
    ["-1,00", false],
    ["10,999", false],
    ["10000000000", false],
    ["R$ 10", false],
  ])("preço %j", (value, ok) => {
    expect(
      serviceSchema.safeParse({ ...valid, reference_price: value }).success,
    ).toBe(ok);
  });

  it("exige categoria e nome, e limita os textos", () => {
    expect(serviceSchema.safeParse({ ...valid, category_id: "" }).success).toBe(
      false,
    );
    expect(serviceSchema.safeParse({ ...valid, name: "   " }).success).toBe(
      false,
    );
    expect(
      serviceSchema.safeParse({ ...valid, name: "a".repeat(151) }).success,
    ).toBe(false);
    expect(
      serviceSchema.safeParse({ ...valid, description: "a".repeat(2001) })
        .success,
    ).toBe(false);
    expect(
      serviceSchema.safeParse({ ...valid, instructions: "a".repeat(5001) })
        .success,
    ).toBe(false);
  });

  it("o preço vai à API com ponto e volta ao campo com vírgula", () => {
    expect(priceToApi("180,5")).toBe("180.5");
    expect(priceToApi("  ")).toBeNull();
    expect(priceToField("180.00")).toBe("180,00");
    expect(priceToField(null)).toBe("");
  });
});

describe("validação da categoria (BR-SVC-01)", () => {
  it("exige o nome e aceita a ordem vazia ou de 0 a 100.000", () => {
    const base = { name: "Elétrica", sort_order: "", is_active: true };
    expect(categorySchema.safeParse(base).success).toBe(true);
    expect(
      categorySchema.safeParse({ ...base, sort_order: "100000" }).success,
    ).toBe(true);
    expect(
      categorySchema.safeParse({ ...base, sort_order: "100001" }).success,
    ).toBe(false);
    expect(
      categorySchema.safeParse({ ...base, sort_order: "-1" }).success,
    ).toBe(false);
    expect(categorySchema.safeParse({ ...base, name: " " }).success).toBe(
      false,
    );
    expect(
      categorySchema.safeParse({ ...base, name: "a".repeat(101) }).success,
    ).toBe(false);
  });
});
