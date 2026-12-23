#!/bin/sh
# Installs, upgrades or removes the Heptapod server agent. Run as root. Downloads come from the GitHub release over
# HTTPS, never from the Heptapod instance, which only hands out the endpoint and the token.
set -eu
# useradd and userdel: a root shell from `su` without `-` lacks these directories on Debian.
PATH=$PATH:/usr/sbin:/sbin

repository=heptapodwatch/heptapod
release_url=https://github.com/$repository/releases/download
binary=/usr/local/bin/heptapod-agent
config=/etc/heptapod-agent
unit=/etc/systemd/system/heptapod-agent.service
service=heptapod-agent.service
# The unit's User=. dbus-daemon (Debian, Ubuntu) refuses systemd's dynamic users, so without this account the agent cannot
# ask systemd about services.
account=heptapod-agent

usage() {
    cat >&2 <<'EOF'
Usage:
  install.sh --version vX.Y.Z --endpoint https://heptapod.example.com/agent/v1/report
  install.sh --uninstall

The script asks for the agent token (input hidden), or reads it from stdin when stdin is not a terminal.
Re-running it is an upgrade: without --endpoint the installed endpoint is kept, and the installed token is kept
unless you enter a new one.
EOF
    exit 2
}

fail() {
    echo "heptapod-agent install: $*" >&2
    exit 1
}

# Hides systemd's dynamic users: an agent installed before the account existed runs as one of the same name.
static() { SYSTEMD_NSS_DYNAMIC_BYPASS=1 "$@"; }
account_exists() { static getent passwd "$account" > /dev/null; }
# True only for an account as this script creates it: a system user without a home or a login shell.
account_is_ours() {
    system_max=$(awk '$1 == "SYS_UID_MAX" { print $2 }' /etc/login.defs 2> /dev/null || true)
    static getent passwd "$account" | awk -F : -v max="${system_max:-999}" \
        '{ ours = $3 > 0 && $3 <= max + 0 && $6 == "/nonexistent" && $7 ~ /\/nologin$/ } END { exit !ours }'
}

version='' endpoint='' token='' uninstall=''
while [ $# -gt 0 ]; do
    case $1 in
        --version) [ $# -ge 2 ] || usage; version=$2; shift 2 ;;
        --endpoint) [ $# -ge 2 ] || usage; endpoint=$2; shift 2 ;;
        --token)
            [ $# -ge 2 ] || usage
            token=$2
            shift 2
            echo "warning: --token puts the token into your shell history and sudo's log; leave it out and enter the token at the prompt instead" >&2
            ;;
        --uninstall) uninstall=1; shift ;;
        *) usage ;;
    esac
done

[ "$(id -u)" = 0 ] || fail "run as root"
[ -d /run/systemd/system ] || fail "systemd is not running on this host"

if [ -n "$uninstall" ]; then
    if [ -f "$unit" ]; then
        systemctl disable --now "$service"
    fi
    rm -f "$unit" "$binary" "$binary.new"
    rm -rf "$config"
    systemctl daemon-reload
    if account_is_ours; then
        userdel "$account" || echo "warning: could not remove the system user $account" >&2
    fi
    echo "Heptapod agent removed."
    exit 0
fi

printf '%s\n' "$version" | grep -Eq '^v[0-9]+\.[0-9]+\.[0-9]+$' || fail "--version must look like v1.2.3"
case $(uname -m) in
    x86_64 | amd64) arch=amd64 ;;
    aarch64 | arm64) arch=arm64 ;;
    *) fail "unsupported architecture $(uname -m) (amd64 and arm64 only)" ;;
esac
if [ -z "$endpoint" ] && [ -f "$config/endpoint" ]; then
    endpoint=$(cat "$config/endpoint")
fi
[ -n "$endpoint" ] || fail "--endpoint is required"
if account_exists; then
    account_is_ours || fail "an account named $account exists that this script did not create (expected a system user without home and login shell); nothing was changed"
elif static getent group "$account" > /dev/null; then
    # systemd starts the service neither with this group alone nor with a dynamic user of the same name.
    fail "a group named $account exists without a user of that name; remove or rename it first; nothing was changed"
fi

saved_tty='' tmp=''
# shellcheck disable=SC2329 # invoked by the EXIT trap
cleanup() {
    if [ -n "$saved_tty" ]; then
        stty "$saved_tty"
    fi
    if [ -n "$tmp" ]; then
        rm -rf "$tmp"
    fi
}
trap cleanup EXIT
trap 'exit 130' INT TERM

if [ -z "$token" ]; then
    if [ -t 0 ]; then
        # Echo goes off before the prompt appears, so a token pasted at once is never shown.
        saved_tty=$(stty -g)
        stty -echo
        if [ -f "$config/token" ]; then
            printf 'Agent token (press Enter to keep the installed one): ' >&2
        else
            printf 'Agent token: ' >&2
        fi
        IFS= read -r token || fail "no token entered"
        stty "$saved_tty"
        saved_tty=''
        echo >&2
    else
        IFS= read -r token || [ -n "$token" ] || true
    fi
fi
if [ -n "$token" ]; then
    case $token in
        *[[:space:]]*) fail "the token must not contain spaces" ;;
        hpa_?*) ;;
        *) fail "the token must be the hpa_... value shown in Heptapod" ;;
    esac
elif [ ! -f "$config/token" ]; then
    fail "no token entered"
fi

tmp=$(mktemp -d)
asset=heptapod-agent-linux-$arch

# Test-only: HEPTAPOD_AGENT_TEST_ASSET_DIR names a local directory with the release assets, so the script can be
# tested without publishing a release. It takes no URL, so it can never download over plain HTTP.
if [ -n "${HEPTAPOD_AGENT_TEST_ASSET_DIR:-}" ]; then
    case $HEPTAPOD_AGENT_TEST_ASSET_DIR in
        /*) [ -d "$HEPTAPOD_AGENT_TEST_ASSET_DIR" ] || fail "HEPTAPOD_AGENT_TEST_ASSET_DIR is not a directory" ;;
        *) fail "HEPTAPOD_AGENT_TEST_ASSET_DIR must be an absolute local directory" ;;
    esac
    echo "TEST MODE: using local assets from $HEPTAPOD_AGENT_TEST_ASSET_DIR instead of the GitHub release" >&2
    fetch() { cp "$HEPTAPOD_AGENT_TEST_ASSET_DIR/$1" "$tmp/$1"; }
else
    command -v curl > /dev/null 2>&1 || fail "curl is required"
    fetch() { curl -fsSL --proto '=https' --proto-redir '=https' -o "$tmp/$1" "$release_url/$version/$1"; }
    echo "Downloading $asset $version from $release_url/$version/"
fi
fetch "$asset" || fail "download of $asset failed"
fetch SHA256SUMS || fail "download of SHA256SUMS failed"
expected=$(awk -v name="$asset" '$2 == name || $2 == "*" name { print $1 }' "$tmp/SHA256SUMS")
actual=$(sha256sum "$tmp/$asset" | cut -d ' ' -f 1)
[ -n "$expected" ] && [ "$expected" = "$actual" ] || fail "checksum mismatch for $asset: expected '$expected', got '$actual'"
echo "Checksum verified: $actual"
chmod 0755 "$tmp/$asset"
[ "$("$tmp/$asset" --version)" = "${version#v}" ] || fail "$asset does not report version ${version#v}"

# Stage the new config and let the new binary validate it before any live file changes.
(umask 077 && mkdir "$tmp/config")
printf '%s\n' "$endpoint" > "$tmp/config/endpoint"
if [ -n "$token" ]; then
    (umask 077 && printf '%s\n' "$token" > "$tmp/config/token")
else
    cp "$config/token" "$tmp/config/token"
fi
"$tmp/$asset" --check-config "$tmp/config" || fail "the endpoint or token is invalid; nothing was changed"
"$tmp/$asset" --print-unit > "$tmp/unit"

if ! account_exists && ! static useradd --system --user-group --no-create-home --home-dir /nonexistent \
    --shell /usr/sbin/nologin --comment "Heptapod server agent" "$account"; then
    echo "warning: could not create the system user $account; the agent works, but may not see failed services" >&2
fi

install -m 0755 -o root -g root "$tmp/$asset" "$binary.new"
mv -f "$binary.new" "$binary"
install -d -m 0755 -o root -g root "$config"
install -m 0644 -o root -g root "$tmp/config/endpoint" "$config/endpoint"
install -m 0600 -o root -g root "$tmp/config/token" "$config/token"
install -m 0644 -o root -g root "$tmp/unit" "$unit"

echo "Sample this agent will send (dry run):"
"$binary" --once --dry-run

systemctl daemon-reload
systemctl enable "$service" > /dev/null 2>&1
systemctl restart "$service"
invocation=$(systemctl show -p InvocationID --value "$service")
echo "Waiting for the first report..."
waited=0
while [ "$waited" -lt 90 ]; do
    # The agent's log lines never contain the token or response bodies, so they are safe to print.
    log=$(journalctl "_SYSTEMD_INVOCATION_ID=$invocation" --output cat --no-pager 2> /dev/null || true)
    case $log in
        *'report accepted'*)
            echo "Heptapod agent $version installed and reporting to $endpoint."
            exit 0
            ;;
        # 'rate limited' is not here: a reinstall sends its first report within the instance's 20-second window, the
        # instance answers 429 and the agent's next report goes through, so keep waiting.
        *'heptapod-agent: '* | *'rejected'* | *'not found'* | *'send failed'* | *'collect failed'* | *'instance error'*)
            printf '%s\n' "$log" >&2
            fail "installed, but the first report did not go through (see above); the service keeps retrying"
            ;;
    esac
    sleep 1
    waited=$((waited + 1))
done
journalctl "_SYSTEMD_INVOCATION_ID=$invocation" --output cat --no-pager >&2 || true
fail "installed, but no report within 90 seconds; check: journalctl -u $service"
