import { screen } from "@testing-library/react";
import { describe, expect, it } from "vitest";

import { makeMe } from "@/test/fixtures";
import { renderSession } from "@/test/render";

import { DateTime } from "./date-time";

describe("DateTime", () => {
  it("shows the instant in the timezone of the company of the session, keeping the exact instant in <time>", () => {
    renderSession(<DateTime value="2099-12-11T12:00:00Z" />, makeMe());

    // São Paulo is UTC-3 in December; a future year always shows the year
    const time = screen.getByText("11/12/2099 09:00");
    expect(time.tagName).toBe("TIME");
    expect(time).toHaveAttribute("dateTime", "2099-12-11T12:00:00Z");
  });

  it("the sentence style and another timezone", () => {
    renderSession(
      <>
        <DateTime value="2099-12-11T12:00:00Z" style="sentence" />
        <DateTime value="2099-12-11T12:00:00Z" timeZone="UTC" />
      </>,
    );

    expect(screen.getByText("11/12/2099 às 09:00")).toBeInTheDocument();
    expect(screen.getByText("11/12/2099 12:00")).toBeInTheDocument();
  });

  it("a missing instant is a dash, not an error", () => {
    const { container } = renderSession(<DateTime value={null} />);
    expect(container).toHaveTextContent("-");
    expect(container.querySelector("time")).toBeNull();
  });
});
