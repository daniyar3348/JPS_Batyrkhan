import type { TwoFactorSetupOut } from "@jps/api-client";
import {
  Alert,
  Badge,
  Button,
  Card,
  Code,
  CopyButton,
  Group,
  List,
  Modal,
  PasswordInput,
  SimpleGrid,
  Stack,
  Text,
  TextInput,
  Title,
} from "@mantine/core";
import { useForm } from "@mantine/form";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { QRCodeSVG } from "qrcode.react";
import { useState } from "react";
import { api, unwrap } from "../api";
import { meQueryKey } from "../auth";
import { formatDateTime } from "../lib/format";
import { notifySaved, showRequestError } from "../lib/forms";

const statusKey = ["me", "two-factor"] as const;

function RecoveryCodes({ codes, onClose }: { codes: string[]; onClose: () => void }) {
  const text = codes.join("\n");
  return (
    <Modal opened onClose={onClose} title="Save your recovery codes" size="md" closeOnClickOutside={false}>
      <Stack>
        <Text size="sm">
          If you lose your phone, each of these codes lets you sign in once. Keep them somewhere safe, for
          example in a password manager or printed. They are shown only now.
        </Text>
        <SimpleGrid cols={2} spacing="xs" data-testid="recovery-codes">
          {codes.map((code) => (
            <Code key={code} fz="sm" ta="center">
              {code}
            </Code>
          ))}
        </SimpleGrid>
        <Group justify="space-between">
          <CopyButton value={text}>
            {({ copied, copy }) => (
              <Button variant="default" onClick={copy}>
                {copied ? "Copied" : "Copy the codes"}
              </Button>
            )}
          </CopyButton>
          <Button onClick={onClose}>I have saved them</Button>
        </Group>
      </Stack>
    </Modal>
  );
}

function SetUp({ setup, onDone }: { setup: TwoFactorSetupOut; onDone: (codes: string[]) => void }) {
  const form = useForm({
    initialValues: { code: "" },
    validate: { code: (value) => (/^\d{6}$/.test(value.replace(/\s/g, "")) ? null : "Enter the six digits") },
  });
  const enable = useMutation({
    mutationFn: ({ code }: typeof form.values) =>
      unwrap(api.POST("/api/v1/me/two-factor/enable", { body: { code: code.replace(/\s/g, "") } })),
    onSuccess: (result) => onDone(result.codes),
    onError: (error) => showRequestError(error, form),
  });
  return (
    <form onSubmit={form.onSubmit((values) => enable.mutate(values))} noValidate>
      <Stack>
        <List type="ordered" size="sm" spacing="xs">
          <List.Item>
            Install an authenticator app on your phone, for example Google Authenticator, Microsoft
            Authenticator or 2FAS.
          </List.Item>
          <List.Item>In the app, add an account and scan this code.</List.Item>
          <List.Item>Enter the six-digit code the app shows.</List.Item>
        </List>
        <Group align="flex-start" gap="xl">
          <QRCodeSVG
            value={setup.otpauth_uri}
            size={168}
            marginSize={2}
            title="QR code for the authenticator app"
          />
          <Stack gap={4} maw={320}>
            <Text size="sm" c="dimmed">
              Cannot scan? Enter this key in the app:
            </Text>
            <Code fz="sm" style={{ wordBreak: "break-all" }}>
              {setup.secret.match(/.{1,4}/g)?.join(" ")}
            </Code>
          </Stack>
        </Group>
        <Group align="flex-end">
          <TextInput
            label="Code from the app"
            autoComplete="one-time-code"
            inputMode="numeric"
            w={200}
            {...form.getInputProps("code")}
          />
          <Button type="submit" loading={enable.isPending}>
            Turn on
          </Button>
        </Group>
      </Stack>
    </form>
  );
}

function PasswordAction({
  label,
  color,
  onConfirm,
  pending,
}: {
  label: string;
  color?: string;
  onConfirm: (password: string) => void;
  pending: boolean;
}) {
  const [open, setOpen] = useState(false);
  const form = useForm({
    initialValues: { password: "" },
    validate: { password: (value) => (value ? null : "Enter your password") },
  });
  return (
    <>
      <Button variant="light" color={color} onClick={() => setOpen(true)}>
        {label}
      </Button>
      <Modal opened={open} onClose={() => setOpen(false)} title={label}>
        <form
          onSubmit={form.onSubmit((values) => {
            onConfirm(values.password);
            setOpen(false);
            form.reset();
          })}
          noValidate
        >
          <Stack>
            <PasswordInput
              label="Your password"
              autoComplete="current-password"
              data-autofocus
              {...form.getInputProps("password")}
            />
            <Group justify="flex-end">
              <Button variant="default" onClick={() => setOpen(false)}>
                Cancel
              </Button>
              <Button type="submit" color={color} loading={pending}>
                {label}
              </Button>
            </Group>
          </Stack>
        </form>
      </Modal>
    </>
  );
}

export function TwoFactorCard() {
  const queryClient = useQueryClient();
  const status = useQuery({
    queryKey: statusKey,
    queryFn: () => unwrap(api.GET("/api/v1/me/two-factor")),
  });
  const [setup, setSetup] = useState<TwoFactorSetupOut | null>(null);
  const [codes, setCodes] = useState<string[] | null>(null);
  const changed = () => {
    queryClient.invalidateQueries({ queryKey: statusKey });
    queryClient.invalidateQueries({ queryKey: meQueryKey, exact: true });
  };

  const begin = useMutation({
    mutationFn: () => unwrap(api.POST("/api/v1/me/two-factor/setup")),
    onSuccess: setSetup,
    onError: (error) => showRequestError(error),
  });
  const disable = useMutation({
    mutationFn: (password: string) =>
      unwrap(api.POST("/api/v1/me/two-factor/disable", { body: { password } })),
    onSuccess: () => {
      changed();
      notifySaved("Two-factor sign-in is off");
    },
    onError: (error) => showRequestError(error),
  });
  const renew = useMutation({
    mutationFn: (password: string) =>
      unwrap(api.POST("/api/v1/me/two-factor/recovery-codes", { body: { password } })),
    onSuccess: (result) => {
      setCodes(result.codes);
      changed();
    },
    onError: (error) => showRequestError(error),
  });

  const data = status.data;
  return (
    <Card withBorder padding="lg" id="two-factor">
      <Stack>
        <Group justify="space-between">
          <Title order={4}>Two-factor sign-in</Title>
          {data ? (
            data.enabled ? (
              <Badge color="teal">On</Badge>
            ) : (
              <Badge color={data.required ? "orange" : "gray"}>Off</Badge>
            )
          ) : null}
        </Group>
        <Text size="sm" c="dimmed">
          After your password, signing in asks for a code from an app on your phone, so a stolen password
          alone is not enough.
        </Text>
        {data?.required && !data.enabled ? (
          <Alert color="orange">Some of your roles work only once two-factor sign-in is on.</Alert>
        ) : null}
        {data?.enabled ? (
          <>
            <Text size="sm">
              On since {formatDateTime(data.enabled_at)}. Recovery codes left:{" "}
              <b>{data.recovery_codes_left}</b>
            </Text>
            {data.recovery_codes_left <= 3 ? (
              <Alert color="yellow">Few recovery codes are left. Make new ones.</Alert>
            ) : null}
            <Group>
              <PasswordAction label="New recovery codes" onConfirm={renew.mutate} pending={renew.isPending} />
              <PasswordAction
                label="Turn off"
                color="red"
                onConfirm={disable.mutate}
                pending={disable.isPending}
              />
            </Group>
          </>
        ) : setup ? (
          <SetUp
            setup={setup}
            onDone={(recovery) => {
              setSetup(null);
              setCodes(recovery);
              changed();
            }}
          />
        ) : data ? (
          <Group>
            <Button onClick={() => begin.mutate()} loading={begin.isPending}>
              Set up two-factor sign-in
            </Button>
          </Group>
        ) : null}
      </Stack>
      {codes ? <RecoveryCodes codes={codes} onClose={() => setCodes(null)} /> : null}
    </Card>
  );
}
