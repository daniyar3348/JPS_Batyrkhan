#!/usr/bin/env bash
# Prepares a new Ubuntu 24.04 server for the journal. Run it as root on the server:
#
#   curl -fsSL https://raw.githubusercontent.com/daniyar3348/JPS_Batyrkhan/main/deploy/setup-server.sh | bash
#
# What it does, each step safe to repeat:
#   1. installs updates and turns on automatic security updates (with a reboot at 05:30 when one needs it);
#   2. sets the time zone to Asia/Almaty;
#   3. installs Docker from Docker's own repository;
#   4. opens only SSH, HTTP and HTTPS in the firewall, and bans addresses that keep guessing SSH passwords;
#   5. turns off SSH password sign-in, but only once an SSH key is set up, so nobody is locked out;
#   6. adds 2 GB of swap if there is none;
#   7. puts the journal's files in /opt/jps;
#   8. schedules the nightly backup and the weekly restore drill, with an e-mail when one fails.
# Afterwards it prints the remaining steps: .env, ./ojs up, ./ojs install.
#
# Settings (environment variables): JPS_DIR (default /opt/jps), JPS_REPO_URL, JPS_SKIP_UPGRADE=1 (skip the
# full system upgrade; for tests).
set -euo pipefail

DIR=${JPS_DIR:-/opt/jps}
REPO_URL=${JPS_REPO_URL:-https://github.com/daniyar3348/JPS_Batyrkhan.git}

step() { echo; echo "== $*"; }
note() { echo "   $*"; }
fail() {
    echo "setup-server: $*" >&2
    exit 1
}

[ "$(id -u)" = 0 ] || fail "run it as root, e.g. with sudo."
# shellcheck disable=SC1091
. /etc/os-release
[ "${ID:-}" = ubuntu ] || fail "made for Ubuntu (24.04); this is ${PRETTY_NAME:-an unknown system}."
[ "${VERSION_ID:-}" = 24.04 ] || note "Made for Ubuntu 24.04; this is $PRETTY_NAME. Going on."
export DEBIAN_FRONTEND=noninteractive

step "1. Updates"
apt-get update -q
if [ "${JPS_SKIP_UPGRADE:-}" != 1 ]; then
    apt-get -y -q -o Dpkg::Options::=--force-confold upgrade
fi
apt-get install -y -q ca-certificates curl git ufw fail2ban unattended-upgrades
cat >/etc/apt/apt.conf.d/20auto-upgrades <<'EOF'
APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "1";
EOF
cat >/etc/apt/apt.conf.d/52jps-unattended-upgrades <<'EOF'
// The journal server: security updates install by themselves, Docker's updates too. When an update needs
// a reboot, the server restarts at 05:30, after the backup (03:00) and the restore drill (Sundays 04:00);
// the journal comes back by itself.
Unattended-Upgrade::Origins-Pattern {
        "origin=Docker,label=Docker CE";
};
Unattended-Upgrade::Automatic-Reboot "true";
Unattended-Upgrade::Automatic-Reboot-Time "05:30";
EOF
note "Security updates install automatically."

step "2. Time zone"
timedatectl set-timezone Asia/Almaty
note "$(timedatectl show -p Timezone --value)"

step "3. Docker"
if docker compose version >/dev/null 2>&1; then
    note "Already installed: $(docker --version)"
else
    # https://docs.docker.com/engine/install/ubuntu/
    install -m 0755 -d /etc/apt/keyrings
    curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
    chmod a+r /etc/apt/keyrings/docker.asc
    echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu ${UBUNTU_CODENAME:-$VERSION_CODENAME} stable" \
        >/etc/apt/sources.list.d/docker.list
    apt-get update -q
    apt-get install -y -q docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
    note "Installed: $(docker --version)"
fi
# Containers keep running while Docker itself is updated.
if [ ! -f /etc/docker/daemon.json ]; then
    mkdir -p /etc/docker
    echo '{ "live-restore": true }' >/etc/docker/daemon.json
    systemctl restart docker
fi
systemctl enable --now docker >/dev/null

step "4. Firewall"
ufw allow OpenSSH >/dev/null
ufw allow 80/tcp >/dev/null
ufw allow 443/tcp >/dev/null
ufw allow 443/udp >/dev/null
ufw --force enable >/dev/null
note "Open: SSH, HTTP, HTTPS. (OJS's own port is not published at all; see compose.production.yaml.)"
if systemctl enable --now fail2ban >/dev/null 2>&1; then
    note "Addresses that keep failing to sign in over SSH are banned for a while (fail2ban)."
else
    note "fail2ban did not start; see: journalctl -u fail2ban"
fi

step "5. SSH"
keys=no
for file in /root/.ssh/authorized_keys /home/*/.ssh/authorized_keys; do
    if [ -s "$file" ]; then keys=yes; fi
done
if [ "$keys" = yes ] && [ -d /etc/ssh/sshd_config.d ]; then
    cat >/etc/ssh/sshd_config.d/50-jps.conf <<'EOF'
# The journal server: sign in with an SSH key only.
PasswordAuthentication no
KbdInteractiveAuthentication no
PermitRootLogin prohibit-password
EOF
    # sshd checks its settings only with this directory, which exists once the SSH service has run.
    install -d -m 0755 /run/sshd
    if sshd -t; then
        systemctl try-reload-or-restart ssh.service
        note "Password sign-in is off; SSH keys only."
    else
        rm -f /etc/ssh/sshd_config.d/50-jps.conf
        note "sshd did not accept the change, so SSH is left as it was."
    fi
else
    note "No SSH key is set up, so password sign-in stays on. Add your key, then run this again."
fi

step "6. Swap"
if [ -n "$(swapon --show --noheadings)" ]; then
    note "Already there: $(swapon --show --noheadings | awk '{print $1, $3}')"
else
    fallocate -l 2G /swapfile
    chmod 600 /swapfile
    mkswap /swapfile >/dev/null
    swapon /swapfile
    grep -q '^/swapfile ' /etc/fstab || echo '/swapfile none swap sw 0 0' >>/etc/fstab
    note "Added 2 GB of swap."
fi

step "7. The journal's files in $DIR"
if [ -d "$DIR/.git" ]; then
    if git -C "$DIR" pull --ff-only -q 2>/dev/null; then
        note "Updated to the latest version."
    else
        note "Kept as they are (local changes, or not on a branch)."
    fi
else
    git clone -q "$REPO_URL" "$DIR"
    note "Downloaded."
fi
chmod 700 "$DIR"

step "8. Nightly backup and weekly restore drill"
for unit in "$DIR"/deploy/systemd/*; do
    sed "s|/opt/jps|$DIR|g" "$unit" >"/etc/systemd/system/$(basename "$unit")"
done
systemctl daemon-reload
systemctl enable --now jps-backup.timer jps-restore-drill.timer >/dev/null
systemctl list-timers 'jps-*' --no-pager | sed 's/^/   /'

step "Done. What is left:"
cat <<EOF
   cd $DIR
   ./ojs init --server https://your-journal-domain     (the domain must already point to this server)
   nano .env        mail service (OJS_SMTP_*), OJS_MAIL_FROM, ALERT_EMAIL, off-site backup storage
   ./ojs up
   ./ojs install
   Keep a copy of BACKUP_PASSWORD from .env outside this server. See docs/SERVER.md.
EOF
