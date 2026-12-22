import { act, renderHook } from "@testing-library/react";
import { describe, expect, it } from "vitest";

import { useRetained } from "./use-retained";

describe("useRetained", () => {
  it("follows the value, and keeps the last one while it is null", () => {
    const { result, rerender } = renderHook(
      ({ value }: { value: string | null }) => useRetained(value),
      { initialProps: { value: null as string | null } },
    );
    expect(result.current).toBeNull();

    rerender({ value: "Jonas" });
    expect(result.current).toBe("Jonas");

    act(() => rerender({ value: null }));
    expect(result.current).toBe("Jonas");

    rerender({ value: "Bia" });
    expect(result.current).toBe("Bia");
  });
});
