import { describe, expect, it } from "vitest";

import { ApiError } from "@/shared/api-client";

import { errorMessage } from "./error-message";
import { toProblem } from "./form-problem";

const error = (status: number, extra: Record<string, unknown> = {}) =>
  new ApiError({
    status,
    code: "x",
    message: "SQLSTATE secret detail",
    ...extra,
  });

describe("errorMessage: one sentence per status, never the text of the server", () => {
  it.each([
    [0, "Não foi possível conectar"],
    [401, "Sua sessão terminou"],
    [403, "Seu perfil não permite esta ação."],
    [404, "Não encontramos este item."],
    [409, "O item mudou enquanto você o via."],
    [422, "Revise os campos indicados."],
    [500, "Não foi possível concluir."],
    [503, "Não foi possível concluir."],
  ])("%i", (status, text) => {
    const message = errorMessage(error(status));
    expect(message).toContain(text);
    expect(message).not.toContain("SQLSTATE");
  });

  it("429 says how long to wait, in seconds and then in minutes", () => {
    expect(errorMessage(error(429, { retryAfterSeconds: 30 }))).toBe(
      "Muitas tentativas. Tente de novo em 30 segundos.",
    );
    expect(errorMessage(error(429, { retryAfterSeconds: 120 }))).toBe(
      "Muitas tentativas. Tente de novo em 2 minutos.",
    );
    expect(errorMessage(error(429))).toContain("1 minuto");
  });

  it("anything that is not an ApiError is the generic sentence", () => {
    expect(errorMessage(new Error("boom"))).toBe(
      "Não foi possível concluir. Tente de novo em instantes.",
    );
    expect(errorMessage(undefined)).toContain("Não foi possível concluir");
  });
});

describe("toProblem (what a form shows for a failure that is not a field error)", () => {
  it("maps each status to its banner kind", () => {
    expect(toProblem(error(0))).toEqual({ kind: "network" });
    expect(toProblem(error(403))).toEqual({ kind: "forbidden" });
    expect(toProblem(error(404))).toEqual({ kind: "not_found" });
    expect(toProblem(error(409))).toEqual({ kind: "conflict" });
    expect(toProblem(error(429, { retryAfterSeconds: 12 }))).toEqual({
      kind: "rate_limited",
      seconds: 12,
    });
    expect(toProblem(error(500, { requestId: "r-1" }))).toEqual({
      kind: "unexpected",
      requestId: "r-1",
    });
    expect(toProblem("not an error")).toEqual({
      kind: "unexpected",
      requestId: null,
    });
  });
});
