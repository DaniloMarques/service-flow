import { renderHook } from "@testing-library/react";
import { describe, expect, it } from "vitest";

import { useIdempotencyKey } from "./use-idempotency-key";

describe("useIdempotencyKey (conventions.md 10, FLW-07)", () => {
  it("gives the same key to the same content, whatever the order of its properties", () => {
    const { result } = renderHook(() => useIdempotencyKey());

    const first = result.current.forPayload({
      name: "Ana",
      tags: ["a", "b"],
      address: { city: "SP", zip: "01000000" },
    });
    const again = result.current.forPayload({
      address: { zip: "01000000", city: "SP" },
      tags: ["a", "b"],
      name: "Ana",
    });

    expect(again).toBe(first);
    expect(first).toMatch(/[0-9a-f]{8}/);
  });

  it("a key survives re-renders (a double click or a retry after 429 reuses it)", () => {
    const { result, rerender } = renderHook(() => useIdempotencyKey());
    const first = result.current.forPayload({ n: 1 });

    rerender();
    rerender();

    expect(result.current.forPayload({ n: 1 })).toBe(first);
  });

  it("changed content gets a new key (the same key with another body is 422 idempotency_key_reuse)", () => {
    const { result } = renderHook(() => useIdempotencyKey());

    const first = result.current.forPayload({ name: "Ana" });
    const edited = result.current.forPayload({ name: "Ana Souza" });
    const backAgain = result.current.forPayload({ name: "Ana Souza" });

    expect(edited).not.toBe(first);
    expect(backAgain).toBe(edited);
  });

  it("after a success the next creation starts with a new key", () => {
    const { result } = renderHook(() => useIdempotencyKey());

    const created = result.current.forPayload({ name: "Ana" });
    result.current.done();

    expect(result.current.forPayload({ name: "Ana" })).not.toBe(created);
  });

  it("two forms never share a key", () => {
    const one = renderHook(() => useIdempotencyKey()).result.current.forPayload(
      { a: 1 },
    );
    const two = renderHook(() => useIdempotencyKey()).result.current.forPayload(
      { a: 1 },
    );

    expect(one).not.toBe(two);
  });
});
