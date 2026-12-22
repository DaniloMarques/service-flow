import { describe, expect, it } from "vitest";

import { createSchema, specialtyProblem } from "./schemas";

const valid = { user_id: "u1", phone: "", specialties: [] as string[] };

describe("validação do técnico (BR-TEC-01, BR-TEC-02), a mesma regra do servidor", () => {
  it("exige o usuário, e o telefone é opcional", () => {
    expect(createSchema.safeParse(valid).success).toBe(true);
    expect(createSchema.safeParse({ ...valid, user_id: "" }).success).toBe(
      false,
    );
  });

  it.each([
    ["(11) 97777-6666", true],
    ["11977776666", true],
    ["+1 415 555 0123", true],
    ["123", false],
    ["ligue para mim", false],
    ["1".repeat(26), false],
  ])("telefone %j", (phone, ok) => {
    expect(createSchema.safeParse({ ...valid, phone }).success).toBe(ok);
  });

  it("limita as especialidades a 20 de até 60 caracteres, sem repetir, com qualquer caixa", () => {
    const twenty = Array.from({ length: 20 }, (_, n) => `Item ${n}`);
    expect(
      createSchema.safeParse({ ...valid, specialties: twenty }).success,
    ).toBe(true);
    expect(
      createSchema.safeParse({ ...valid, specialties: [...twenty, "Item 21"] })
        .success,
    ).toBe(false);
    expect(
      createSchema.safeParse({ ...valid, specialties: ["a".repeat(61)] })
        .success,
    ).toBe(false);
    expect(
      createSchema.safeParse({ ...valid, specialties: ["Split", "split"] })
        .success,
    ).toBe(false);
  });

  it("diz por que uma especialidade digitada não entra", () => {
    expect(specialtyProblem("Split", ["Chiller"])).toBeNull();
    expect(specialtyProblem("split", ["Split"])).toMatch(/já está na lista/);
    expect(specialtyProblem("a".repeat(61), [])).toMatch(/no máximo 60/);
    expect(
      specialtyProblem(
        "X",
        Array.from({ length: 20 }, (_, n) => `I${n}`),
      ),
    ).toMatch(/20 especialidades/);
  });
});
