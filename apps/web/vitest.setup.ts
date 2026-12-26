import "@testing-library/jest-dom/vitest";
import { cleanup } from "@testing-library/react";
import { afterEach, beforeEach, vi } from "vitest";

// The fixtures describe visits and deadlines around this moment. Without a fixed
// clock the suite depends on the day it runs: future visits become past ones and
// dates gain a year in their label. A test that needs another moment sets it.
const TEST_NOW = new Date("2026-12-22T12:00:00Z");

beforeEach(() => {
  vi.setSystemTime(TEST_NOW);
});

// jsdom lacks a few browser APIs that Radix UI uses
class ResizeObserverStub {
  observe() {}
  unobserve() {}
  disconnect() {}
}
globalThis.ResizeObserver ??=
  ResizeObserverStub as unknown as typeof ResizeObserver;
if (typeof Element !== "undefined") {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.setPointerCapture ??= () => {};
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
}

afterEach(() => {
  cleanup();
});
