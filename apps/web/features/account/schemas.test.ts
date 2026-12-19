import { describe, expect, it } from "vitest";

import { changePasswordSchema, profileSchema } from "./schemas";

describe("account validation", () => {
  it("the password change asks for the current one and a new one of at least 12 characters", () => {
    const empty = changePasswordSchema.safeParse({
      current_password: "",
      password: "a-long-password-1",
    });
    expect(
      empty.success ? [] : empty.error.issues.map((i) => i.message),
    ).toEqual(["Informe a senha atual."]);

    const short = changePasswordSchema.safeParse({
      current_password: "x",
      password: "short",
    });
    expect(
      short.success ? [] : short.error.issues.map((i) => i.message),
    ).toEqual(["A senha precisa ter pelo menos 12 caracteres."]);
  });

  it("the name has 2 to 150 characters", () => {
    expect(profileSchema.safeParse({ name: "Ana" }).success).toBe(true);
    expect(profileSchema.safeParse({ name: "A" }).success).toBe(false);
    expect(profileSchema.safeParse({ name: "a".repeat(151) }).success).toBe(
      false,
    );
  });
});
