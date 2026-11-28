import type { MeOut, TwoFactorChallengeOut } from "@jps/api-client";
import { Alert, Anchor, Button, Group, Stack, Text, TextInput, Title } from "@mantine/core";
import { useForm } from "@mantine/form";
import { useMutation } from "@tanstack/react-query";
import { useState } from "react";
import { ApiError, api, unwrap } from "../../api";

export function needsCode(result: MeOut | TwoFactorChallengeOut): result is TwoFactorChallengeOut {
  return "two_factor_required" in result;
}

/** The second step of signing in: the code from the authenticator app, or a recovery code. */
export function TwoFactorStep({
  ticket,
  onSignedIn,
  onRestart,
}: {
  ticket: string;
  onSignedIn: (me: MeOut) => void;
  onRestart: () => void;
}) {
  const [recovery, setRecovery] = useState(false);
  const form = useForm({
    initialValues: { code: "" },
    validate: {
      code: (value) =>
        recovery
          ? value.trim().length >= 10
            ? null
            : "Enter one of your recovery codes"
          : /^\d{6}$/.test(value.replace(/\s/g, ""))
            ? null
            : "Enter the six digits from the app",
    },
  });
  const verify = useMutation({
    mutationFn: ({ code }: typeof form.values) =>
      unwrap(api.POST("/api/v1/auth/login/two-factor", { body: { ticket, code: code.trim() } })),
    onSuccess: onSignedIn,
    onError: () => form.setFieldValue("code", ""),
  });

  const error = verify.error instanceof ApiError ? verify.error : null;
  const expired = error?.code === "invalid_token";
  return (
    <form onSubmit={form.onSubmit((values) => verify.mutate(values))} noValidate>
      <Stack>
        <Stack gap={4}>
          <Title order={2}>Two-factor sign-in</Title>
          <Text c="dimmed" size="sm">
            {recovery
              ? "Enter one of the recovery codes you saved when you turned on two-factor sign-in. Each code works once."
              : "Open the authenticator app on your phone and enter the six-digit code for this journal."}
          </Text>
        </Stack>
        {error ? (
          <Alert color={error.code === "account_locked" ? "orange" : "red"}>
            {expired ? "This sign-in took too long. Enter your password again." : error.detail}
          </Alert>
        ) : null}
        {expired ? (
          <Button onClick={onRestart}>Back to sign-in</Button>
        ) : (
          <>
            <TextInput
              label={recovery ? "Recovery code" : "Code"}
              autoComplete="one-time-code"
              inputMode={recovery ? "text" : "numeric"}
              autoFocus
              required
              {...form.getInputProps("code")}
            />
            <Group justify="space-between">
              <Anchor
                component="button"
                type="button"
                size="sm"
                onClick={() => {
                  setRecovery(!recovery);
                  form.reset();
                }}
              >
                {recovery ? "Use the code from the app" : "Lost your phone? Use a recovery code"}
              </Anchor>
              <Button type="submit" loading={verify.isPending}>
                Continue
              </Button>
            </Group>
          </>
        )}
      </Stack>
    </form>
  );
}
