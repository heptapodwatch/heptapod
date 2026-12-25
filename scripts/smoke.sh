#!/usr/bin/env bash
# HTTP smoke for the running local stack: logs in as the standard demo user through the login form,
# re-confirms the password for this session, then requires 200 from the main GET pages. The only redirects
# accepted are the landing redirects (302) from / and /dashboard to /status, the incident permalink's 302 to its
# check page and the exact 301 aliases of moved
# pages (/settings/appearance to /settings/profile, the System pages' old addresses, the cut Activity and Upcoming).
# Fails on any other status, on a login
# page served in place of a page, or on a new error entry
# in the Laravel log written during the run. Run after scripts/dev-up.sh.
# Deliberately excluded: side-effecting GETs (cron pings, signed accept links, auth callbacks), downloads
# (incident export, client logo), JSON data endpoints (settings/*/data) and guest pages.
# Only the origin validated in scripts/dev-stack-lib.sh is contacted; the demo password never goes elsewhere.
set -euo pipefail

started=$(date +%s)

[ "$#" -eq 0 ] || { echo 'smoke: takes no arguments' >&2; exit 1; }
checkout=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd -P)
cd "$checkout"
# shellcheck source=scripts/dev-stack-lib.sh
. "$checkout/scripts/dev-stack-lib.sh"

base=$(validate_app_origin "$(env_value APP_URL)" "$(env_value APP_PORT)")
[ "$(env_value APP_ENV)" = local ] || die 'APP_ENV in .env must be local'
[ "$(env_value LOG_CHANNEL)" = stack ] && [ "$(env_value LOG_STACK)" = single ] ||
    die 'smoke reads storage/logs/laravel.log; .env must set LOG_CHANNEL=stack and LOG_STACK=single'
require_owned_stack
require_checkout_source
require_local_targets

log=storage/logs/laravel.log
log_start=0
if [ -e "$log" ]; then
    [ -r "$log" ] || die "$log exists but is unreadable"
    log_start=$(wc -c < "$log")
fi

workdir=$(mktemp -d)
trap 'rm -rf "$workdir"' EXIT
jar="$workdir/jar"
body="$workdir/body"

# Scenario entities come from the database, so coverage follows whatever the scenario seeded.
entities=$(docker compose exec -T app php artisan tinker --no-interaction --execute '$site = \Heptapod\Models\Site::query()->orderBy("id")->first(); echo json_encode(["client" => \Heptapod\Models\Client::query()->where("is_internal", false)->orderBy("id")->value("id"), "site" => $site?->id, "check" => $site?->checks()->orderBy("id")->value("id"), "incident" => \Heptapod\Models\Incident::query()->orderBy("id")->first(["id", "site_id", "check_id"])]);')
client=$(jq -r '.client // empty' <<<"$entities")
site=$(jq -r '.site // empty' <<<"$entities")
check=$(jq -r '.check // empty' <<<"$entities")
incident=$(jq -r '.incident.id // empty' <<<"$entities")
incident_page=$(jq -r 'if .incident then "/sites/\(.incident.site_id)/checks/\(.incident.check_id)?incident=\(.incident.id)" else empty end' <<<"$entities")

pages=(/status '/search?q=demo' /clients /clients/create /maintenance /incidents /sites /sites/create
    /system /system/runs /system/updates /settings/instance /settings/email
    /settings/profile /settings/security /settings/members /settings/api-tokens /settings/ai-apps /settings/alerts)
not_applicable=()
if [ -n "$client" ]; then
    pages+=("/clients/$client" "/clients/$client/notifications" "/clients/$client/settings")
else
    not_applicable+=('clients/{client}: no non-internal client in this scenario')
fi
if [ -n "$site" ]; then
    pages+=("/sites/$site" "/sites/$site/settings" "/sites/$site/maintenance")
else
    not_applicable+=('sites/{site}: no sites in this scenario')
fi
if [ -n "$site" ] && [ -n "$check" ]; then
    pages+=("/sites/$site/checks/$check")
else
    not_applicable+=('sites/{site}/checks/{check}: no checks in this scenario')
fi
if [ -n "$incident" ]; then
    # The incident permalink redirects to its block on the check page; that page is checked like any other.
    pages+=("$incident_page")
else
    not_applicable+=('incidents/{incident}: no incidents in this scenario')
fi

# Laravel's XSRF-TOKEN cookie is URL-encoded; the header needs the decoded value.
xsrf_token() {
    local raw
    raw=$(awk '$6 == "XSRF-TOKEN" {value = $7} END {print value}' "$jar")
    [ -n "$raw" ] || die 'no XSRF-TOKEN cookie in the session jar'
    printf '%b' "${raw//%/\\x}"
}

# Real login over HTTP with the demo credentials, then an authenticated page as proof of the session.
login_page=$(curl -sS -c "$jar" -o /dev/null -w '%{http_code}' --max-time 30 "$base/login")
[ "$login_page" = 200 ] || die "GET /login returned $login_page"
login=$(curl -sS -b "$jar" -c "$jar" -o /dev/null -w '%{http_code} %{redirect_url}' --max-time 30 \
    -H "X-XSRF-TOKEN: $(xsrf_token)" -H 'Accept: text/html' \
    --data-urlencode 'email=test@example.test' --data-urlencode 'password=password' "$base/login")
[ "${login%% *}" = 302 ] || die "POST /login returned ${login%% *}; the demo login failed or is throttled"
# Fortify answers a rejected login with a redirect too, so the session is proven by an authenticated page.
session=$(curl -sS -b "$jar" -c "$jar" -o /dev/null -w '%{http_code} %{redirect_url}' --max-time 30 "$base/sites")
[ "${session%% *}" = 200 ] || die "no authenticated session after login: GET /sites returned $session"

# Fortify's password.confirm gate sends /settings/security to a password prompt; confirming with the demo
# password lets that page render, so it is checked for 200 like every other page.
confirm=$(curl -sS -b "$jar" -c "$jar" -o /dev/null -w '%{http_code} %{redirect_url}' --max-time 30 \
    -H "X-XSRF-TOKEN: $(xsrf_token)" -H 'Accept: text/html' \
    --data-urlencode 'password=password' "$base/user/confirm-password")
[ "${confirm%% *}" = 302 ] || die "POST /user/confirm-password returned ${confirm%% *}; password confirmation failed"

checked=0
failures=0
check_page() {
    local path=$1 response code redirect
    checked=$((checked + 1))
    response=$(curl -sS -b "$jar" -c "$jar" -o "$body" -w '%{http_code} %{redirect_url}' --max-time 30 "$base$path")
    code=${response%% *}
    redirect=${response#* }
    if [ "$code" != 200 ]; then
        failures=$((failures + 1))
        echo "FAIL $code $path${redirect:+ -> $redirect}"
    elif grep -q 'auth/login' "$body"; then
        failures=$((failures + 1))
        echo "FAIL 200 $path rendered the login page"
    else
        echo "ok 200 $path"
    fi
}

# Compare the raw Location header, not curl's normalized redirect URL. A lost session (302 to login) fails.
check_alias() {
    local path=$1 expected_location=$2 expected_code=${3:-301} code redirect
    checked=$((checked + 1))
    code=$(curl -sS -b "$jar" -c "$jar" -D "$workdir/alias.headers" -o /dev/null -w '%{http_code}' --max-time 30 "$base$path")
    redirect=$(awk 'tolower($1) == "location:" {sub(/^[^:]*:[[:space:]]*/, ""); sub(/\r$/, ""); print}' "$workdir/alias.headers")
    if [ "$code" = "$expected_code" ] && [ "$redirect" = "$expected_location" ]; then
        echo "ok $code $path -> $redirect"
    else
        failures=$((failures + 1))
        echo "FAIL $code $path -> ${redirect:-no Location}; expected $expected_code -> $expected_location"
    fi
}

for path in "${pages[@]}"; do
    check_page "$path"
done
# The landing is a product choice, not a moved page: a temporary redirect, so browsers do not keep it.
check_alias / /status 302
check_alias /dashboard /status 302
check_alias /settings/appearance "$base/settings/profile"
# The System pages' old addresses keep their query.
check_alias '/runs?state=queued' "$base/system/runs?state=queued"
check_alias /settings/system "$base/system"
check_alias '/settings/updates?backup_archives_page=2' "$base/system/updates?backup_archives_page=2"
# My notifications and the team's Notifications are sections of Settings › Alerts; mail links keep their channel.
check_alias '/settings/notifications?channel=1' "$base/settings/alerts?channel=1#you"
check_alias /settings/notifications/team "$base/settings/alerts#team"
# Cut pages lead to where their content lives now, without their old filters.
check_alias '/activity?period=7d' /incidents
check_alias '/upcoming?days=30' /maintenance
[ -z "$incident" ] || check_alias "/incidents/$incident" "$base$incident_page" 302

if [ "$failures" -gt 0 ]; then
    echo "smoke: $failures of $checked pages failed" >&2
    exit 1
fi
if [ -e "$log" ]; then
    log_size=$(wc -c < "$log")
    [ "$log_size" -ge "$log_start" ] || die "$log shrank during the run; rerun smoke"
    new_errors=$(tail -c +$((log_start + 1)) "$log" | grep -E '\.(ERROR|CRITICAL|ALERT|EMERGENCY):' || true)
else
    [ "$log_start" = 0 ] || die "$log disappeared during the run"
    new_errors=''
fi
if [ -n "$new_errors" ]; then
    echo "smoke: $(wc -l <<<"$new_errors") new error entries in $log during the run (first 5, truncated):" >&2
    cut -c1-200 <<<"$new_errors" | head -n 5 >&2
    exit 1
fi

echo "smoke: $checked pages ok in $(( $(date +%s) - started ))s"
echo "coverage: static pages plus scenario entities; not applicable: ${not_applicable[*]:-none}"
