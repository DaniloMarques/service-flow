import { describe, expect, it } from "vitest";

import {
  addressSchema,
  assetSchema,
  contactSchema,
  customerSchema,
  phoneLooksValid,
} from "./schemas";

const BASE = {
  type: "individual" as const,
  name: "Marta Silva",
  trade_name: "",
  document: "",
  email: "marta@exemplo.com",
  phone: "",
  internal_notes: "",
  address: {
    postal_code: "",
    street: "",
    number: "",
    complement: "",
    district: "",
    city: "",
    state: "",
    country: "BR",
    access_notes: "",
  },
};

function messages(result: {
  success: boolean;
  error?: { issues: { path: PropertyKey[]; message: string }[] };
}) {
  return Object.fromEntries(
    (result.error?.issues ?? []).map((issue) => [
      issue.path.join("."),
      issue.message,
    ]),
  );
}

describe("customerSchema (BR-CUS-01, 02, 06, 08)", () => {
  it("accepts a person with only an e-mail, and a business with a CNPJ with letters", () => {
    expect(customerSchema.safeParse(BASE).success).toBe(true);
    expect(
      customerSchema.safeParse({
        ...BASE,
        type: "company",
        trade_name: "Aurora",
        document: "12.ABC.345/01DE-35",
      }).success,
    ).toBe(true);
  });

  it("asks for the name with the word of the type, and for an e-mail or a phone", () => {
    expect(
      messages(customerSchema.safeParse({ ...BASE, name: "", email: "" })),
    ).toMatchObject({
      name: "Informe o nome completo.",
      email: "Informe e-mail ou telefone.",
    });
    expect(
      messages(customerSchema.safeParse({ ...BASE, type: "company", name: "" }))
        .name,
    ).toBe("Informe a razão social.");
  });

  it("tells a document of the other kind from one with a wrong digit", () => {
    expect(
      messages(
        customerSchema.safeParse({ ...BASE, document: "11.222.333/0001-81" }),
      ).document,
    ).toBe("Informe um CPF. CNPJ é para pessoa jurídica.");
    expect(
      messages(
        customerSchema.safeParse({
          ...BASE,
          type: "company",
          document: "529.982.247-25",
        }),
      ).document,
    ).toBe("Informe um CNPJ. CPF é para pessoa física.");
    expect(
      messages(
        customerSchema.safeParse({ ...BASE, document: "529.982.247-26" }),
      ).document,
    ).toBe("O documento informado é inválido. Confira os números.");
  });

  it("the address is optional, but once started it needs CEP, street, city and UF", () => {
    expect(
      customerSchema.safeParse({
        ...BASE,
        address: { ...BASE.address, number: "10" },
      }).success,
    ).toBe(false);
    const result = messages(
      customerSchema.safeParse({
        ...BASE,
        address: { ...BASE.address, postal_code: "1310", street: "Rua A" },
      }),
    );
    expect(result["address.postal_code"]).toBe("Informe o CEP com 8 números.");
    expect(result["address.city"]).toBe("Informe a cidade.");
    expect(result["address.state"]).toBe("Escolha a UF.");
    expect(
      customerSchema.safeParse({
        ...BASE,
        address: {
          ...BASE.address,
          postal_code: "01310-100",
          street: "Rua A",
          city: "Campinas",
          state: "SP",
        },
      }).success,
    ).toBe(true);
  });
});

describe("phones, contacts, addresses and equipment", () => {
  it("a phone has 8 to 15 digits and only the usual separators", () => {
    expect(phoneLooksValid("(11) 99999-0000")).toBe(true);
    expect(phoneLooksValid("+1 415 555 0123")).toBe(true);
    expect(phoneLooksValid("1234")).toBe(false);
    expect(phoneLooksValid("ligue para mim")).toBe(false);
  });

  it("a contact needs a name and an e-mail or a phone", () => {
    const base = {
      name: "Ana",
      role_title: "",
      email: "",
      phone: "",
      is_primary: false,
    };
    expect(messages(contactSchema.safeParse(base)).email).toBe(
      "Informe e-mail ou telefone.",
    );
    expect(
      contactSchema.safeParse({ ...base, phone: "11 95555-4444" }).success,
    ).toBe(true);
  });

  it("an address in the dialog needs the label and the four fields", () => {
    const result = messages(
      addressSchema.safeParse({
        label: "",
        postal_code: "",
        street: "",
        number: "",
        complement: "",
        district: "",
        city: "",
        state: "",
        country: "BR",
        access_notes: "",
        is_primary: false,
      }),
    );
    expect(Object.keys(result).sort()).toEqual([
      "city",
      "label",
      "postal_code",
      "state",
      "street",
    ]);
  });

  it("equipment needs a type and a date in the form 2025-03-14", () => {
    const base = {
      asset_type: "Split",
      brand: "",
      model: "",
      serial_number: "",
      notes: "",
      installed_on: "",
      installation_address_id: "",
    };
    expect(assetSchema.safeParse(base).success).toBe(true);
    expect(
      messages(assetSchema.safeParse({ ...base, asset_type: "" })).asset_type,
    ).toBe("Informe o tipo do equipamento.");
    expect(
      messages(assetSchema.safeParse({ ...base, installed_on: "14/03/2025" }))
        .installed_on,
    ).toBe("Informe uma data válida.");
  });
});
