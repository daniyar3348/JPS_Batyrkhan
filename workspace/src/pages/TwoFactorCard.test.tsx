import { screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { describe, expect, it } from "vitest";
import { json, mockApi, renderPage } from "../test/render";
import { TwoFactorCard } from "./TwoFactorCard";

const OFF = { enabled: false, enabled_at: null, recovery_codes_left: 0, required: true };
const ON = { enabled: true, enabled_at: "2026-11-28T10:00:00Z", recovery_codes_left: 2, required: true };
const CODES = Array.from({ length: 10 }, (_, i) => `abcd${i}-efgh${i}`);

describe("TwoFactorCard", () => {
  it("sets up the app with a QR code and shows the recovery codes once", async () => {
    let enabled = false;
    const calls = mockApi({
      "GET /api/v1/me/two-factor": () => json(200, enabled ? ON : OFF),
      "GET /api/v1/me": () => json(200, {}),
      "POST /api/v1/me/two-factor/setup": () =>
        json(200, {
          secret: "JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP",
          otpauth_uri: "otpauth://totp/Journal:ed%40example.org?secret=JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP",
        }),
      "POST /api/v1/me/two-factor/enable": () => {
        enabled = true;
        return json(200, { codes: CODES });
      },
    });
    renderPage(<TwoFactorCard />);

    expect(
      await screen.findByText("Some of your roles work only once two-factor sign-in is on."),
    ).toBeInTheDocument();
    await userEvent.click(screen.getByRole("button", { name: "Set up two-factor sign-in" }));
    expect(await screen.findByTitle("QR code for the authenticator app")).toBeInTheDocument();
    expect(screen.getByText("JBSW Y3DP EHPK 3PXP JBSW Y3DP EHPK 3PXP")).toBeInTheDocument();

    await userEvent.click(screen.getByRole("button", { name: "Turn on" }));
    expect(await screen.findByText("Enter the six digits")).toBeInTheDocument();
    await userEvent.type(screen.getByLabelText("Code from the app"), "123 456");
    await userEvent.click(screen.getByRole("button", { name: "Turn on" }));

    const dialog = await screen.findByRole("dialog", { name: "Save your recovery codes" });
    expect(within(dialog).getAllByText(/^abcd\d-efgh\d$/)).toHaveLength(10);
    expect(calls.find((call) => call.path === "/api/v1/me/two-factor/enable")?.body).toEqual({
      code: "123456",
    });
    await userEvent.click(within(dialog).getByRole("button", { name: "I have saved them" }));
    expect(await screen.findByText(/Recovery codes left/)).toBeInTheDocument();
    expect(screen.getByText("Few recovery codes are left. Make new ones.")).toBeInTheDocument();
  });

  it("asks for the password before turning it off", async () => {
    const calls = mockApi({
      "GET /api/v1/me/two-factor": () => json(200, ON),
      "GET /api/v1/me": () => json(200, {}),
      "POST /api/v1/me/two-factor/disable": () => new Response(null, { status: 204 }),
    });
    renderPage(<TwoFactorCard />);
    await userEvent.click(await screen.findByRole("button", { name: "Turn off" }));
    const dialog = await screen.findByRole("dialog");
    await userEvent.type(within(dialog).getByLabelText(/Your password/), "my-password-1");
    await userEvent.click(within(dialog).getByRole("button", { name: "Turn off" }));
    await screen.findByText("On");
    expect(calls.find((call) => call.path === "/api/v1/me/two-factor/disable")?.body).toEqual({
      password: "my-password-1",
    });
  });
});
