import axe from "axe-core";
import { expect } from "vitest";

/**
 * Automatic accessibility check of a rendered screen (WCAG 2.2 A and AA rules of axe-core). `color-contrast` is left
 * out because jsdom has no layout or computed colors: the contrast of the tokens is checked by
 * docs/design/contrast-check.py and in the real browser flows.
 */
export async function expectNoA11yViolations(
  container: Element,
): Promise<void> {
  const results = await axe.run(container, {
    runOnly: {
      type: "tag",
      values: [
        "wcag2a",
        "wcag2aa",
        "wcag21a",
        "wcag21aa",
        "wcag22aa",
        "best-practice",
      ],
    },
    rules: { "color-contrast": { enabled: false }, region: { enabled: false } },
  });
  const summary = results.violations.map(
    (v) =>
      `${v.id}: ${v.help} (${v.nodes.map((n) => n.target.join(" ")).join(", ")})`,
  );
  expect(summary).toEqual([]);
}
