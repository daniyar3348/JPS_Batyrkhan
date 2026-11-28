import { Alert, Button, Group, Text } from "@mantine/core";
import { IconShieldLock } from "@tabler/icons-react";
import { Link } from "react-router";
import { useSignedInUser } from "../auth";
import { ROLE_LABELS } from "../lib/roles";

/** Roles such as administrator wait until the user turns on two-factor sign-in. */
export function TwoFactorBanner() {
  const me = useSignedInUser();
  const waiting = me.roles_awaiting_two_factor ?? [];
  if (waiting.length === 0) return null;
  const names = waiting.map((role) => ROLE_LABELS[role].toLowerCase()).join(", ");
  return (
    <Alert color="orange" icon={<IconShieldLock />} title="Turn on two-factor sign-in">
      <Group justify="space-between" gap="sm">
        <Text size="sm">
          Your {waiting.length > 1 ? "roles" : "role"} <b>{names}</b> {waiting.length > 1 ? "work" : "works"}{" "}
          only with two-factor sign-in. It takes a minute with an authenticator app on your phone.
        </Text>
        <Button size="xs" variant="light" color="orange" component={Link} to="/profile#two-factor">
          Set it up
        </Button>
      </Group>
    </Alert>
  );
}
