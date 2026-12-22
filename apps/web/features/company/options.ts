// The choices of the regional fields (SCR-21). The currencies are the ones the API accepts (serviceflow.currencies); the
// time zones are the usual ones of the company's countries, and the current value is always offered even if it is not here.

export const CURRENCIES: readonly { code: string; label: string }[] = [
  { code: "BRL", label: "Real brasileiro (BRL)" },
  { code: "USD", label: "Dólar americano (USD)" },
  { code: "EUR", label: "Euro (EUR)" },
  { code: "GBP", label: "Libra esterlina (GBP)" },
  { code: "ARS", label: "Peso argentino (ARS)" },
  { code: "BOB", label: "Boliviano (BOB)" },
  { code: "CAD", label: "Dólar canadense (CAD)" },
  { code: "CLP", label: "Peso chileno (CLP)" },
  { code: "COP", label: "Peso colombiano (COP)" },
  { code: "MXN", label: "Peso mexicano (MXN)" },
  { code: "PEN", label: "Sol peruano (PEN)" },
  { code: "PYG", label: "Guarani (PYG)" },
  { code: "UYU", label: "Peso uruguaio (UYU)" },
];

export const TIMEZONES: readonly { id: string; label: string }[] = [
  { id: "America/Sao_Paulo", label: "Brasília (America/Sao_Paulo)" },
  { id: "America/Manaus", label: "Manaus (America/Manaus)" },
  { id: "America/Cuiaba", label: "Cuiabá (America/Cuiaba)" },
  { id: "America/Campo_Grande", label: "Campo Grande (America/Campo_Grande)" },
  { id: "America/Belem", label: "Belém (America/Belem)" },
  { id: "America/Fortaleza", label: "Fortaleza (America/Fortaleza)" },
  { id: "America/Recife", label: "Recife (America/Recife)" },
  { id: "America/Bahia", label: "Salvador (America/Bahia)" },
  { id: "America/Porto_Velho", label: "Porto Velho (America/Porto_Velho)" },
  { id: "America/Rio_Branco", label: "Rio Branco (America/Rio_Branco)" },
  { id: "America/Noronha", label: "Fernando de Noronha (America/Noronha)" },
  { id: "America/Argentina/Buenos_Aires", label: "Buenos Aires" },
  { id: "America/Santiago", label: "Santiago" },
  { id: "America/Bogota", label: "Bogotá" },
  { id: "America/Lima", label: "Lima" },
  { id: "America/Montevideo", label: "Montevidéu" },
  { id: "America/Asuncion", label: "Assunção" },
  { id: "America/Mexico_City", label: "Cidade do México" },
  { id: "America/New_York", label: "Nova York" },
  { id: "Europe/Lisbon", label: "Lisboa" },
  { id: "Europe/London", label: "Londres" },
  { id: "UTC", label: "UTC" },
];

export const LOGO_TYPES = ["image/jpeg", "image/png", "image/webp"] as const;
export const LOGO_MAX_BYTES = 10 * 1024 * 1024;
