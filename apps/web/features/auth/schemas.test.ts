import { describe, expect, it } from "vitest";

import {
  forgotPasswordSchema,
  loginSchema,
  resetPasswordSchema,
  signupSchema,
} from "./schemas";

function messages(result: {
  success: boolean;
  error?: { issues: { message: string; path: PropertyKey[] }[] };
}) {
  return result.success
    ? []
    : (result.error?.issues.map((i) => `${String(i.path[0])}: ${i.message}`) ??
        []);
}

describe("login validation (conveniences, the server decides)", () => {
  it("accepts a valid e-mail and any non empty password", () => {
    expect(
      loginSchema.safeParse({
        email: "marta@example.test",
        password: "x",
        remember: false,
      }).success,
    ).toBe(true);
  });

  it("asks for the e-mail and the password in Portuguese", () => {
    expect(
      messages(
        loginSchema.safeParse({ email: "", password: "", remember: false }),
      ),
    ).toEqual(["email: Informe o e-mail.", "password: Informe a senha."]);
  });

  it("rejects a malformed e-mail and trims the spaces around a good one", () => {
    expect(
      messages(
        loginSchema.safeParse({
          email: "marta@",
          password: "x",
          remember: false,
        }),
      ),
    ).toEqual(["email: Informe um e-mail válido."]);
    const trimmed = loginSchema.safeParse({
      email: "  marta@example.test ",
      password: "x",
      remember: false,
    });
    expect(trimmed.success && trimmed.data.email).toBe("marta@example.test");
  });
});

describe("password rules of BR-USR-07", () => {
  const base = {
    company_name: "Climatiza Sul",
    name: "Marta",
    email: "marta@example.test",
  };

  it("needs at least 12 characters and nothing else (no composition rule)", () => {
    expect(
      signupSchema.safeParse({ ...base, password: "aaaaaaaaaaaa" }).success,
    ).toBe(true);
    expect(
      messages(signupSchema.safeParse({ ...base, password: "short-pass1" })),
    ).toEqual(["password: A senha precisa ter pelo menos 12 caracteres."]);
  });

  it("allows at most 128 characters", () => {
    expect(
      messages(signupSchema.safeParse({ ...base, password: "a".repeat(129) })),
    ).toEqual(["password: A senha pode ter no máximo 128 caracteres."]);
  });

  it("the reset form asks the two passwords to match", () => {
    expect(
      resetPasswordSchema.safeParse({
        password: "a-long-password-1",
        confirm: "a-long-password-1",
      }).success,
    ).toBe(true);
    expect(
      messages(
        resetPasswordSchema.safeParse({
          password: "a-long-password-1",
          confirm: "another-password",
        }),
      ),
    ).toEqual(["confirm: As senhas não coincidem."]);
  });
});

describe("signup and recovery fields", () => {
  it("asks for company and name, with a minimum of 2 characters", () => {
    expect(
      messages(
        signupSchema.safeParse({
          company_name: "",
          name: "A",
          email: "marta@example.test",
          password: "a-long-password-1",
        }),
      ),
    ).toEqual([
      "company_name: Informe o nome da empresa.",
      "name: O nome precisa ter pelo menos 2 caracteres.",
    ]);
  });

  it("the recovery form only needs a valid e-mail", () => {
    expect(
      forgotPasswordSchema.safeParse({ email: "marta@example.test" }).success,
    ).toBe(true);
    expect(messages(forgotPasswordSchema.safeParse({ email: "nope" }))).toEqual(
      ["email: Informe um e-mail válido."],
    );
  });
});
