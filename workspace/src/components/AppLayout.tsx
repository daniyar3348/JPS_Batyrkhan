import type { Capability, MeOut } from "@jps/api-client";
import {
  AppShell,
  Avatar,
  Burger,
  Group,
  Menu,
  NavLink,
  ScrollArea,
  Stack,
  Text,
  ThemeIcon,
  UnstyledButton,
} from "@mantine/core";
import { useDisclosure } from "@mantine/hooks";
import {
  IconAdjustments,
  IconBook2,
  IconBooks,
  IconCash,
  IconChecklist,
  IconChevronDown,
  IconClipboardList,
  IconDiscount,
  IconFileDescription,
  IconFileText,
  IconForms,
  IconHome,
  IconLayoutList,
  IconLogout,
  IconMail,
  IconMessageCheck,
  IconPencil,
  IconReceipt,
  IconSettings,
  IconSettings2,
  IconSpeakerphone,
  IconStack2,
  IconUser,
  IconUsers,
  IconWorld,
  IconWorldWww,
} from "@tabler/icons-react";
import { useMutation } from "@tanstack/react-query";
import type { ReactNode } from "react";
import { Link, Outlet, useLocation } from "react-router";
import { api, unwrap } from "../api";
import { can, hasRole, useSignedInUser } from "../auth";
import { usePublicJournal } from "../journal";
import { initials } from "../lib/format";
import { showRequestError } from "../lib/forms";
import { EmailVerificationBanner } from "./EmailVerificationBanner";
import { TwoFactorBanner } from "./TwoFactorBanner";

interface NavItem {
  to: string;
  label: string;
  icon: ReactNode;
  capability?: Capability;
  visible?: (me: MeOut) => boolean;
  /** When the item is highlighted; by default, for its path and everything below it. */
  active?: (path: string) => boolean;
}

const MAIN_NAV: NavItem[] = [
  { to: "/", label: "Dashboard", icon: <IconHome size={18} /> },
  { to: "/submissions", label: "My submissions", icon: <IconFileText size={18} /> },
  {
    to: "/reviews",
    label: "My reviews",
    icon: <IconMessageCheck size={18} />,
    visible: (me) => hasRole(me, "reviewer"),
  },
  {
    to: "/editorial",
    label: "Editorial queue",
    icon: <IconStack2 size={18} />,
    visible: (me) => can(me, "submissions.view_all") || hasRole(me, "section_editor"),
  },
  {
    to: "/production",
    label: "Production work",
    icon: <IconPencil size={18} />,
    visible: (me) => hasRole(me, "copyeditor") || hasRole(me, "layout_editor") || hasRole(me, "proofreader"),
  },
  { to: "/profile", label: "My profile", icon: <IconUser size={18} /> },
];

const PUBLISHING_NAV: NavItem[] = [
  {
    to: "/publishing/issues",
    label: "Issues",
    icon: <IconBooks size={18} />,
    visible: (me) =>
      can(me, "publishing.manage") || can(me, "submissions.view_all") || hasRole(me, "section_editor"),
  },
  {
    to: "/publishing/doi",
    label: "DOI registration",
    icon: <IconWorldWww size={18} />,
    capability: "publishing.manage",
  },
  {
    to: "/publishing/settings",
    label: "Publishing settings",
    icon: <IconSettings2 size={18} />,
    capability: "publishing.manage",
  },
];

const SITE_NAV: NavItem[] = [
  {
    to: "/site/pages",
    label: "Pages",
    icon: <IconFileDescription size={18} />,
    capability: "site.manage",
  },
  {
    to: "/site/announcements",
    label: "Announcements",
    icon: <IconSpeakerphone size={18} />,
    capability: "site.manage",
  },
  {
    to: "/site/settings",
    label: "Site settings",
    icon: <IconWorld size={18} />,
    capability: "site.manage",
  },
];

const FINANCE_NAV: NavItem[] = [
  {
    to: "/finance",
    label: "Invoices",
    icon: <IconReceipt size={18} />,
    capability: "payments.manage",
    active: (path) => path === "/finance" || path.startsWith("/finance/invoices"),
  },
  {
    to: "/finance/waivers",
    label: "Waiver requests",
    icon: <IconDiscount size={18} />,
    capability: "payments.manage",
  },
  {
    to: "/finance/settings",
    label: "Payment settings",
    icon: <IconCash size={18} />,
    capability: "payments.manage",
  },
];

const ADMIN_NAV: NavItem[] = [
  {
    to: "/admin/journal",
    label: "Journal settings",
    icon: <IconSettings size={18} />,
    capability: "journal.settings.edit",
  },
  {
    to: "/admin/submission-settings",
    label: "Submission settings",
    icon: <IconChecklist size={18} />,
    capability: "journal.settings.edit",
  },
  {
    to: "/admin/review-settings",
    label: "Review settings",
    icon: <IconAdjustments size={18} />,
    capability: "journal.settings.edit",
  },
  {
    to: "/admin/review-forms",
    label: "Review forms",
    icon: <IconForms size={18} />,
    capability: "journal.settings.edit",
  },
  {
    to: "/admin/email-templates",
    label: "E-mail templates",
    icon: <IconMail size={18} />,
    capability: "journal.settings.edit",
  },
  {
    to: "/admin/sections",
    label: "Sections",
    icon: <IconLayoutList size={18} />,
    capability: "sections.manage",
  },
  { to: "/admin/users", label: "Users and roles", icon: <IconUsers size={18} />, capability: "users.view" },
  { to: "/admin/audit", label: "Audit log", icon: <IconClipboardList size={18} />, capability: "audit.view" },
];

export function AppLayout() {
  const me = useSignedInUser();
  const { data: journal } = usePublicJournal();
  const [opened, { toggle, close }] = useDisclosure();
  const location = useLocation();

  const logout = useMutation({
    mutationFn: () => unwrap(api.POST("/api/v1/auth/logout")),
    // A full reload drops everything the previous user loaded, and the next person to sign in
    // starts from the dashboard rather than the page the previous user was on.
    onSuccess: () => window.location.replace("/login"),
    onError: (error) => showRequestError(error),
  });

  const allowed = (item: NavItem) =>
    (!item.capability || can(me, item.capability)) && (!item.visible || item.visible(me));
  const mainItems = MAIN_NAV.filter(allowed);
  const publishingItems = PUBLISHING_NAV.filter(allowed);
  const siteItems = SITE_NAV.filter(allowed);
  const financeItems = FINANCE_NAV.filter(allowed);
  const adminItems = ADMIN_NAV.filter(allowed);
  const isActive = (item: NavItem) =>
    item.active
      ? item.active(location.pathname)
      : item.to === "/"
        ? location.pathname === "/"
        : location.pathname.startsWith(item.to);
  const renderItem = (item: NavItem) => (
    <NavLink
      key={item.to}
      component={Link}
      to={item.to}
      label={item.label}
      leftSection={item.icon}
      active={isActive(item)}
      onClick={close}
    />
  );

  return (
    <AppShell
      header={{ height: 60 }}
      navbar={{ width: 250, breakpoint: "sm", collapsed: { mobile: !opened } }}
      padding="lg"
    >
      <AppShell.Header>
        <Group h="100%" px="md" justify="space-between" wrap="nowrap">
          <Group gap="sm" wrap="nowrap">
            <Burger
              opened={opened}
              onClick={toggle}
              hiddenFrom="sm"
              size="sm"
              aria-label="Toggle navigation"
            />
            <ThemeIcon size={32} variant="filled">
              <IconBook2 size={20} />
            </ThemeIcon>
            <Text fw={650} truncate maw={{ base: 180, sm: 420 }}>
              {journal?.name ?? "Editorial workspace"}
            </Text>
          </Group>
          <Menu position="bottom-end" width={220}>
            <Menu.Target>
              <UnstyledButton aria-label="Account menu">
                <Group gap="xs" wrap="nowrap">
                  <Avatar color="indigo" radius="xl" size={34}>
                    {initials(me.user.full_name)}
                  </Avatar>
                  <Text size="sm" fw={500} visibleFrom="sm">
                    {me.user.full_name}
                  </Text>
                  <IconChevronDown size={14} />
                </Group>
              </UnstyledButton>
            </Menu.Target>
            <Menu.Dropdown>
              <Menu.Label>{me.user.email}</Menu.Label>
              <Menu.Item component={Link} to="/profile" leftSection={<IconUser size={16} />}>
                My profile
              </Menu.Item>
              <Menu.Item
                color="red"
                leftSection={<IconLogout size={16} />}
                onClick={() => logout.mutate()}
                disabled={logout.isPending}
              >
                Sign out
              </Menu.Item>
            </Menu.Dropdown>
          </Menu>
        </Group>
      </AppShell.Header>

      <AppShell.Navbar p="sm">
        <AppShell.Section grow component={ScrollArea}>
          <Stack gap={2}>{mainItems.map(renderItem)}</Stack>
          {publishingItems.length > 0 ? (
            <>
              <Text size="xs" fw={700} c="dimmed" tt="uppercase" mt="lg" mb={6} px="sm">
                Publishing
              </Text>
              <Stack gap={2}>{publishingItems.map(renderItem)}</Stack>
            </>
          ) : null}
          {siteItems.length > 0 ? (
            <>
              <Text size="xs" fw={700} c="dimmed" tt="uppercase" mt="lg" mb={6} px="sm">
                Journal site
              </Text>
              <Stack gap={2}>{siteItems.map(renderItem)}</Stack>
            </>
          ) : null}
          {financeItems.length > 0 ? (
            <>
              <Text size="xs" fw={700} c="dimmed" tt="uppercase" mt="lg" mb={6} px="sm">
                Finance
              </Text>
              <Stack gap={2}>{financeItems.map(renderItem)}</Stack>
            </>
          ) : null}
          {adminItems.length > 0 ? (
            <>
              <Text size="xs" fw={700} c="dimmed" tt="uppercase" mt="lg" mb={6} px="sm">
                Administration
              </Text>
              <Stack gap={2}>{adminItems.map(renderItem)}</Stack>
            </>
          ) : null}
        </AppShell.Section>
      </AppShell.Navbar>

      <AppShell.Main>
        <Stack maw={1200} gap="lg">
          <EmailVerificationBanner />
          <TwoFactorBanner />
          <Outlet />
        </Stack>
      </AppShell.Main>
    </AppShell>
  );
}
