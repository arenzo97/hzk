#!/usr/bin/env bash
# Wildcard local DNS for the dev stack: <domain> and *.<domain> -> 127.0.0.1 (default hzk.test)
#
# For Linux with systemd-resolved >= 258 (e.g. Manjaro/Arch). It:
#   1. runs a tiny dnsmasq on 127.0.0.2:53 that only answers for the dev domain
#   2. adds a systemd-resolved DNS delegate so ONLY lookups under that domain go to it
# Normal DNS (and Tailscale MagicDNS) is untouched: the delegate is not a default route.
#
# Usage:  scripts/setup-local-dns.sh                # $APP_DOMAIN, default hzk.test (asks for sudo)
#         scripts/setup-local-dns.sh myapp.test     # any other local domain
#         scripts/setup-local-dns.sh --uninstall
# No systemd-resolved / older systemd? Use /etc/hosts instead (no wildcards):
#   127.0.0.1 hzk.test www.hzk.test admin.hzk.test
set -euo pipefail

LISTEN=127.0.0.2
NAME=local-dev-dns
UNIT=/etc/systemd/system/$NAME.service
# dnsmasq's AppArmor profile only allows configs in a few places; dnsmasq.d-available is one of
# them and isn't auto-loaded by a system-wide dnsmasq. Same for the pid file pattern.
CONF=/etc/dnsmasq.d-available/$NAME.conf
PIDFILE=/run/$NAME-dnsmasq.pid
OLD_CONF_DIR=/etc/$NAME
DELEGATE=/etc/systemd/dns-delegate.d/$NAME.dns-delegate

# Resolve the domain before sudo, which drops APP_DOMAIN from the environment.
DOMAIN=${1:-${APP_DOMAIN:-hzk.test}}
[[ $EUID -eq 0 ]] || exec sudo "$0" "$DOMAIN"

if [[ $DOMAIN == --uninstall ]]; then
  systemctl disable --now "$NAME" 2>/dev/null || true
  rm -f "$UNIT" "$DELEGATE" "$CONF"; rm -rf "$OLD_CONF_DIR"
  systemctl daemon-reload; systemctl restart systemd-resolved
  echo "Removed $NAME."; exit 0
fi

command -v dnsmasq >/dev/null || { echo "dnsmasq not found: sudo pacman -S dnsmasq (or apt install dnsmasq-base)"; exit 1; }
systemctl is-active --quiet systemd-resolved || { echo "systemd-resolved isn't running; use /etc/hosts instead (see header)."; exit 1; }
v=$(systemctl --version | awk 'NR==1{print $2}')
(( v >= 258 )) || { echo "systemd $v < 258 has no DNS delegates; use /etc/hosts instead (see header)."; exit 1; }

rm -rf "$OLD_CONF_DIR"
mkdir -p /etc/dnsmasq.d-available /etc/systemd/dns-delegate.d
cat > "$CONF" <<EOF
# Managed by scripts/setup-local-dns.sh
pid-file=$PIDFILE
listen-address=$LISTEN
bind-interfaces
no-resolv
no-hosts
address=/$DOMAIN/127.0.0.1
EOF

cat > "$UNIT" <<EOF
[Unit]
Description=Wildcard dev DNS for $DOMAIN (dnsmasq on $LISTEN)
After=network.target
Before=systemd-resolved.service

[Service]
ExecStart=$(command -v dnsmasq) --keep-in-foreground --conf-file=$CONF
Restart=on-failure

[Install]
WantedBy=multi-user.target
EOF

cat > "$DELEGATE" <<EOF
# Managed by scripts/setup-local-dns.sh
[Delegate]
DNS=$LISTEN
Domains=$DOMAIN
EOF

systemctl daemon-reload
systemctl reset-failed "$NAME" 2>/dev/null || true
systemctl enable "$NAME" >/dev/null 2>&1
systemctl restart "$NAME"
sleep 1
if ! systemctl is-active --quiet "$NAME"; then
  echo "dnsmasq failed to start. Last log lines:"
  journalctl -u "$NAME" -n 8 --no-pager
  exit 1
fi
systemctl restart systemd-resolved
sleep 1

echo "Checking:"
for h in "$DOMAIN" "www.$DOMAIN" "admin.$DOMAIN" "anything.$DOMAIN"; do
  printf '  %-24s %s\n' "$h" "$(resolvectl query "$h" 2>&1 | awk '/^'"${h//./\\.}"':/{print $2; exit}' || true)"
done
printf '  %-24s %s\n' "example.com (normal DNS)" "$(getent hosts example.com | awk '{print $1; exit}')"
