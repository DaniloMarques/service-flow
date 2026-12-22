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
  document_invalid: m.customers.documentInvalid,
  document_type_mismatch:
    "O tipo do documento não corresponde ao tipo do cliente.",
  contact_required: m.customers.contactRequired,
  primary_required: m.customers.primaryRequired,
  primary_replacement_required: "Escolha outro contato como principal.",
  invalid_reference: "A referência escolhida não existe ou não pode ser usada.",
  duplicate: "Este valor está repetido.",
  reference_inactive:
    "Este item está inativo ou arquivado e não pode ser usado.",
  date_in_past: "A data não pode estar mais de 5 minutos no passado.",
  date_before_created: "O prazo não pode ser anterior à criação da ordem.",
};

export function fieldMessage(code: string, fallback: string): string {
  return FIELD_MESSAGES[code] ?? fallback;
}
