import { m } from "./pt-br";

// Field error codes of the catalog (conventions.md 3.5) that the interface translates itself. The interface decides
// by `code`; the server message is only the fallback for a code that is not listed here.
const FIELD_MESSAGES: Record<string, string> = {
  required: "Este campo é obrigatório.",
  invalid_format: "O formato deste campo é inválido.",
  email_invalid: m.validation.emailInvalid,
  email_taken: "Este e-mail já está em uso.",
  too_short: "O valor é curto demais.",
  too_long: "O valor é longo demais.",
  password_too_short: m.validation.passwordTooShort,
  password_too_common: "Esta senha é comum demais. Escolha outra.",
  password_compromised:
    "Esta senha apareceu em vazamentos conhecidos. Escolha outra.",
  current_password_invalid: "A senha atual está incorreta.",
  field_not_allowed: "Este campo não pode ser enviado.",
};

export function fieldMessage(code: string, fallback: string): string {
  return FIELD_MESSAGES[code] ?? fallback;
}
