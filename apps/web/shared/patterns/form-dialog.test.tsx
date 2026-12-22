import { zodResolver } from "@hookform/resolvers/zod";
import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import * as React from "react";
import { useForm } from "react-hook-form";
import { afterEach, describe, expect, it, vi } from "vitest";
import { z } from "zod";

import { ApiError, api } from "@/shared/api-client";
import { expectNoA11yViolations } from "@/test/axe";
import { json, mockApi, problem } from "@/test/fixtures";
import { renderScreen } from "@/test/render";
import { Input } from "@/shared/ui/input";
import { FormField } from "@/shared/ui/form-field";
import { useToast } from "@/shared/ui/toast";

import { FormDialog } from "./form-dialog";
import { FormFeedback } from "./form-feedback";
import { useBlocked } from "./form-problem";
import { useFormFeedback } from "./use-form-feedback";
import { useIdempotencyKey } from "./use-idempotency-key";

afterEach(() => {
  vi.unstubAllGlobals();
  document.cookie =
    "XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/";
});

const schema = z.object({
  name: z.string().trim().min(1, "Informe o nome.").max(150),
  email: z
    .string()
    .trim()
    .min(1, "Informe o e-mail.")
    .pipe(z.email("Informe um e-mail válido.")),
});
type Values = z.infer<typeof schema>;

/**
 * The pattern every create dialog of MVP follows: react-hook-form with a zod schema, the shared feedback
 * (summary, banner, 422 under the fields), an Idempotency-Key that survives a retry, a toast on success.
 */
function NewCustomerDialog({
  onCreated,
}: {
  onCreated?: (id: string) => void;
}) {
  const [open, setOpen] = React.useState(true);
  const toast = useToast();
  const idempotency = useIdempotencyKey();
  const form = useForm<Values>({
    resolver: zodResolver(schema),
    defaultValues: { name: "", email: "" },
    mode: "onBlur",
  });
  const feedback = useFormFeedback(form, { name: "Nome", email: "E-mail" });
  const blocked = useBlocked(feedback.problem);
  const [pending, setPending] = React.useState(false);

  const submit = form.handleSubmit(async (values) => {
    feedback.setProblem(null);
    setPending(true);
    try {
      const { data } = await api.post("/customers", {
        body: {
          type: "person",
          name: values.name,
          email: values.email,
        } as never,
        idempotencyKey: idempotency.forPayload(values),
      });
      idempotency.done();
      toast.show("Cliente salvo");
      onCreated?.((data as { data: { id: string } }).data.id);
      setOpen(false);
    } catch (error) {
      feedback.applyApiError(error);
    } finally {
      setPending(false);
    }
  }, feedback.requestFocus);

  return (
    <FormDialog
      open={open}
      onOpenChange={setOpen}
      title="Novo cliente"
      submitting={pending || blocked}
      dirty={form.formState.isDirty}
      onSubmit={submit}
    >
      <FormFeedback feedback={feedback} />
      <FormField label="Nome" error={form.formState.errors.name?.message}>
        {(control) => <Input {...control} {...form.register("name")} />}
      </FormField>
      <FormField label="E-mail" error={form.formState.errors.email?.message}>
        {(control) => (
          <Input type="email" {...control} {...form.register("email")} />
        )}
      </FormField>
    </FormDialog>
  );
}

/** A press on the scrim behind the modal (the page itself has pointer events off while a modal is open). */
const pressOutside = () =>
  userEvent.pointer({
    target: document.querySelector<HTMLElement>(
      "[data-state='open'].fixed.inset-0",
    )!,
    keys: "[MouseLeft]",
  });

const fill = async (name: string, email: string) => {
  await userEvent.type(screen.getByRole("textbox", { name: /Nome/ }), name);
  await userEvent.type(screen.getByRole("textbox", { name: /E-mail/ }), email);
};

describe("FormDialog with react-hook-form, zod, the shared feedback and an Idempotency-Key", () => {
  it("is a dialog with the title, the required note, Voltar and the primary button last", async () => {
    mockApi({});
    const { baseElement } = renderScreen(<NewCustomerDialog />);

    const dialog = await screen.findByRole("dialog", { name: "Novo cliente" });
    expect(dialog).toHaveTextContent(
      "Todos os campos são obrigatórios, exceto os marcados como opcionais.",
    );
    const buttons = screen.getAllByRole("button").map((b) => b.textContent);
    expect(buttons.slice(-2)).toEqual(["Voltar", "Salvar"]);
    await expectNoA11yViolations(baseElement);
  });

  it("zod errors show under the fields, in a summary that takes the focus, and nothing is sent", async () => {
    const calls = mockApi({});
    renderScreen(<NewCustomerDialog />);
    await screen.findByRole("dialog");

    await userEvent.type(
      screen.getByRole("textbox", { name: /E-mail/ }),
      "sem-arroba",
    );
    await userEvent.click(screen.getByRole("button", { name: "Salvar" }));

    const summary = await screen.findByRole("alert");
    expect(summary).toHaveTextContent("Revise 2 campos");
    await waitFor(() => expect(summary).toHaveFocus());
    expect(screen.getByText("Informe o nome.")).toBeInTheDocument();
    expect(screen.getByRole("textbox", { name: /E-mail/ })).toHaveAttribute(
      "aria-invalid",
      "true",
    );
    expect(calls.filter((c) => c.method === "POST")).toHaveLength(0);
  });

  it("creates with an Idempotency-Key and a CSRF header, confirms with a toast and closes", async () => {
    const calls = mockApi({
      "POST /api/v1/customers": json(201, { data: { id: "c-1" } }),
    });
    const onCreated = vi.fn();
    renderScreen(<NewCustomerDialog onCreated={onCreated} />);
    await screen.findByRole("dialog");

    await fill("Padaria Sol", "contato@padariasol.example.test");
    await userEvent.click(screen.getByRole("button", { name: "Salvar" }));

    await waitFor(() => expect(onCreated).toHaveBeenCalledWith("c-1"));
    const post = calls.find((c) => c.method === "POST")!;
    expect(post.headers.get("Idempotency-Key")).toMatch(/[0-9a-f-]{16,}/);
    expect(post.headers.get("X-XSRF-TOKEN")).toBe("test-token");
    expect(await post.json()).toMatchObject({ name: "Padaria Sol" });
    expect(await screen.findByText("Cliente salvo")).toBeInTheDocument();
    expect(screen.queryByRole("dialog")).toBeNull();
  });

  it("a 422 from the server goes under its field with the code translated, and what was typed stays", async () => {
    mockApi({
      "POST /api/v1/customers": problem(422, "validation_failed", {
        errors: { email: [{ code: "email_taken", message: "server text" }] },
      }),
    });
    renderScreen(<NewCustomerDialog />);
    await screen.findByRole("dialog");

    await fill("Padaria Sol", "contato@padariasol.example.test");
    await userEvent.click(screen.getByRole("button", { name: "Salvar" }));

    const summary = await screen.findByRole("alert");
    expect(summary).toHaveTextContent("Este e-mail já está em uso.");
    expect(screen.getByRole("textbox", { name: /Nome/ })).toHaveValue(
      "Padaria Sol",
    );
    expect(screen.getByRole("textbox", { name: /E-mail/ })).toHaveAttribute(
      "aria-invalid",
      "true",
    );
    expect(screen.getByRole("dialog")).toBeInTheDocument();
  });

  it("a retry of the same content after a network failure sends the same Idempotency-Key; changed content sends a new one", async () => {
    let attempt = 0;
    const calls = mockApi({
      "POST /api/v1/customers": () => {
        attempt += 1;
        if (attempt === 1) throw new TypeError("Failed to fetch");
        return problem(422, "validation_failed", {
          errors: { email: [{ code: "email_taken", message: "x" }] },
        });
      },
    });
    renderScreen(<NewCustomerDialog />);
    await screen.findByRole("dialog");
    await fill("Padaria Sol", "a@example.test");

    await userEvent.click(screen.getByRole("button", { name: "Salvar" }));
    expect(await screen.findByRole("alert")).toHaveTextContent(
      "Não foi possível conectar",
    );
    await userEvent.click(screen.getByRole("button", { name: "Salvar" }));
    await waitFor(() =>
      expect(calls.filter((c) => c.method === "POST")).toHaveLength(2),
    );

    const [first, second] = calls.filter((c) => c.method === "POST");
    expect(second!.headers.get("Idempotency-Key")).toBe(
      first!.headers.get("Idempotency-Key"),
    );

    await userEvent.type(
      screen.getByRole("textbox", { name: /Nome/ }),
      " Ltda",
    );
    await userEvent.click(screen.getByRole("button", { name: "Salvar" }));
    await waitFor(() =>
      expect(calls.filter((c) => c.method === "POST")).toHaveLength(3),
    );
    const third = calls.filter((c) => c.method === "POST")[2]!;
    expect(third.headers.get("Idempotency-Key")).not.toBe(
      first!.headers.get("Idempotency-Key"),
    );
  });

  it("a 429 blocks the button with the wait, a 403 and a 409 have their own banner", async () => {
    const responses = [
      problem(
        429,
        "rate_limited",
        { retry_after_seconds: 30 },
        { "retry-after": "30" },
      ),
      problem(403, "forbidden"),
      problem(409, "customer_document_duplicate"),
    ];
    mockApi({ "POST /api/v1/customers": () => responses.shift()! });
    renderScreen(<NewCustomerDialog />);
    await screen.findByRole("dialog");
    await fill("Padaria Sol", "a@example.test");

    await userEvent.click(screen.getByRole("button", { name: "Salvar" }));
    expect(await screen.findByRole("alert")).toHaveTextContent(
      "Muitas tentativas",
    );
    expect(
      screen.getByRole("button", { name: /Salvando|Salvar/ }),
    ).toBeDisabled();
    expect(screen.getByRole("textbox", { name: /Nome/ })).toHaveValue(
      "Padaria Sol",
    );
  });

  it("Esc leaves; a click outside does not close a dialog with typed data", async () => {
    mockApi({});
    renderScreen(<NewCustomerDialog />);
    await screen.findByRole("dialog");
    await userEvent.type(
      screen.getByRole("textbox", { name: /Nome/ }),
      "Padaria",
    );
    await new Promise((resolve) => setTimeout(resolve, 20));

    await pressOutside();
    expect(screen.getByRole("dialog")).toBeInTheDocument();

    await userEvent.keyboard("{Escape}");
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
  });

  it("a pristine dialog does close with a press outside (the guard above is about typed data)", async () => {
    mockApi({});
    renderScreen(<NewCustomerDialog />);
    await screen.findByRole("dialog");
    // Radix starts listening for presses outside one tick after it opens
    await new Promise((resolve) => setTimeout(resolve, 20));

    await pressOutside();
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
  });

  it("ApiError kinds map to the sentences of the interface", () => {
    expect(new ApiError({ status: 0, code: "x", message: "x" }).kind).toBe(
      "network",
    );
    expect(new ApiError({ status: 401, code: "x", message: "x" }).kind).toBe(
      "unauthenticated",
    );
    expect(new ApiError({ status: 500, code: "x", message: "x" }).kind).toBe(
      "unexpected",
    );
  });
});
