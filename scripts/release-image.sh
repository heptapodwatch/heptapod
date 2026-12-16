#!/bin/sh
# The sourcing script sets release_dir (scripts/lifecycle-lock.sh).
# shellcheck disable=SC2154
# Resolve a published commit, from Git or an explicit export revision. Never deploy a moving tag.
release_checkout() {
    release_revision=${1:-}
    if command -v git >/dev/null 2>&1 && release_sha=$(git rev-parse HEAD 2>/dev/null); then
        if [ -n "$release_revision" ] && [ "$release_revision" != "$release_sha" ]; then
            echo '--revision must match the Git checkout HEAD; check with git rev-parse HEAD and use that SHA. See https://heptapod.watch/docs/running-it/hetzner/#recover-a-failed-first-install' >&2
            exit 1
        fi
        release_dirty=$(git status --porcelain --untracked-files=no)
        if [ "${build:-false}" != true ] && [ -n "$release_dirty" ]; then
            echo 'Dirty checkout has no published image; inspect git diff and commit or save your edits before installing a published release. For source-build upgrades, run ./scripts/upgrade.sh --build. See https://heptapod.watch/docs/running-it/updating/' >&2
            exit 1
        fi
    else
        if ! printf '%s\n' "$release_revision" | grep -Eq '^[a-f0-9]{40}$'; then
            echo 'No Git revision found. Pass --revision "$(cat REVISION)" from the release folder, or fill that SHA into the printed recovery block: https://heptapod.watch/docs/running-it/hetzner/#recover-a-failed-first-install' >&2
            exit 1
        fi
        release_sha=$release_revision
    fi
}

# Release bundles are GitHub release assets. The overrides select a mirror or a test fixture (file:// works).
release_api=${HEPTAPOD_RELEASE_API:-https://api.github.com/repos/heptapodwatch/heptapod}
release_download=${HEPTAPOD_RELEASE_DOWNLOAD:-https://github.com/heptapodwatch/heptapod/releases/download}

# Heptapod publishes only vMAJOR.MINOR.PATCH releases; pre-release tags are refused, not ordered.
validate_release_tag() {
    printf '%s\n' "$1" | grep -Eq '^v[0-9]+\.[0-9]+\.[0-9]+$' || { echo "Invalid release tag: $1. Heptapod publishes only vX.Y.Z release tags, e.g. v0.2.0." >&2; exit 1; }
}

# True when release tag $1 is older than $2, comparing major, minor and patch as numbers.
release_tag_older() {
    awk -v older="${1#v}" -v newer="${2#v}" 'BEGIN {
        split(older, a, "."); split(newer, b, ".")
        for (i = 1; i <= 3; i++) { if (a[i] + 0 != b[i] + 0) exit !(a[i] + 0 < b[i] + 0) }
        exit 1
    }'
}

latest_release_tag() {
    latest_json=$(curl -fsSL "$release_api/releases/latest") || { echo "Cannot read the latest release from $release_api/releases/latest; pass --to <tag>." >&2; exit 1; }
    latest_tag=$(printf '%s\n' "$latest_json" | grep -o '"tag_name": *"[^"]*"' | head -n 1 | sed 's/.*"\([^"]*\)"$/\1/')
    validate_release_tag "$latest_tag"
    printf '%s\n' "$latest_tag"
}

# Publish release $1 as releases/$1 and point current at it: bundle installs, from the instance root, with the
# lifecycle lock held. An interrupted run leaves current unchanged, plus at worst a releases/.<tag>.tmp folder
# or an unswapped releases/$1, which the next run deletes and unpacks again from the verified archive.
publish_release() {
    mkdir -p releases
    find releases -mindepth 1 -maxdepth 1 -name '.*.tmp' -exec rm -rf {} +
    # Never current or the previous release: upgrades only publish a newer tag than current.
    rm -rf "releases/$1"
    bundle_name=heptapod-$1.tar.gz
    mkdir "releases/.$1.tmp"
    publish_tag=$1
    trap 'rm -rf "releases/.$publish_tag.tmp"' EXIT
    for bundle_file in "$bundle_name" "$bundle_name.sha256"; do
        curl -fsSL -o "releases/.$1.tmp/$bundle_file" "$release_download/$1/$bundle_file" || { echo "Cannot download $release_download/$1/$bundle_file" >&2; exit 1; }
    done
    bundle_expected=$(awk 'NR == 1 { print $1 }' "releases/.$1.tmp/$bundle_name.sha256")
    bundle_actual=$(sha256sum "releases/.$1.tmp/$bundle_name" | awk '{ print $1 }')
    if ! printf '%s\n' "$bundle_expected" | grep -Eq '^[a-f0-9]{64}$' || [ "$bundle_actual" != "$bundle_expected" ]; then
        echo "Checksum mismatch for $bundle_name: expected $bundle_expected, got $bundle_actual. Nothing was changed." >&2
        exit 1
    fi
    tar -xzf "releases/.$1.tmp/$bundle_name" -C "releases/.$1.tmp" --no-same-owner
    publish_release_dir "releases/.$1.tmp/heptapod-$1" "$1"
    rm -rf "releases/.$1.tmp"
    trap - EXIT
}

# Publish the unpacked bundle $1 of release $2 as releases/$2, then swap current to it. Creating the root
# symlinks before the swap keeps every entry reachable through current. Sets bundle_revision.
# The hosted installer calls this from the bundle it unpacked: keep its name and arguments.
publish_release_dir() {
    bundle_revision=$(cat "$1/REVISION")
    printf '%s\n' "$bundle_revision" | grep -Eq '^[a-f0-9]{40}$' || { echo "heptapod-$2.tar.gz has no valid REVISION. Nothing was changed. Download it again by rerunning the bootstrap command with --version $2: https://heptapod.watch/docs/getting-started/install/" >&2; exit 1; }
    [ "$(cat "$1/RELEASE")" = "$2" ] || { echo "heptapod-$2.tar.gz has no RELEASE file for $2. Nothing was changed. Download it again by rerunning the bootstrap command with --version $2: https://heptapod.watch/docs/getting-started/install/" >&2; exit 1; }
    validate_bundle_manifest "$1" || { echo "heptapod-$2.tar.gz does not match its MANIFEST. Nothing was changed. Download it again by rerunning the bootstrap command with --version $2: https://heptapod.watch/docs/getting-started/install/" >&2; exit 1; }
    link_release_entries "$1" || exit 1
    # The unpacked files are durable before the rename publishes them.
    sync
    mv -T "$1" "releases/$2"
    swap_current "$2" || exit 1
}

# Adds the root symlink current/<entry> for each top-level entry of the release folder $1 that has none yet. Refuses,
# before it links any, when an entry exists as something else.
link_release_entries() {
    for release_entry in $(release_entries "$1"); do
        if { [ -e "$release_entry" ] || [ -L "$release_entry" ]; } && { ! [ -L "$release_entry" ] || ! owned_by_us "$release_entry" || [ "$(readlink "$release_entry")" != "current/$release_entry" ]; }; then
            echo "Refusing $PWD/$release_entry: expected a symlink to current/$release_entry owned by root or you. current is unchanged. Inspect it with ls -ld -- $(shell_quote "$PWD/$release_entry") and restore the expected link before rerunning: https://heptapod.watch/docs/running-it/updating/" >&2
            return 1
        fi
    done
    for release_entry in $(release_entries "$1"); do
        if ! [ -e "$release_entry" ] && ! [ -L "$release_entry" ]; then ln -s "current/$release_entry" "$release_entry" || return 1; fi
    done
}

# Points current at releases/$1, then removes the root symlinks of entries that release does not ship.
swap_current() {
    { rm -f .current.tmp && ln -s "releases/$1" .current.tmp && sync releases . && mv -T .current.tmp current && sync .; } || return 1
    for release_link in * .[!.]*; do
        if [ -L "$release_link" ] && [ "$(readlink "$release_link")" = "current/$release_link" ] && [ ! -e "$release_link" ]; then
            rm "$release_link" || return 1
        fi
    done
}

# The value of key $1 in .env.prod from its one assignment, in any spelling Compose reads (export, spaces around = or
# :, matching quotes); empty without one. Fails when .env.prod assigns it more than once.
env_prod_value() {
    awk -v key="$1" -v quote="'" '
        BEGIN { pattern = "^[[:space:]]*(export[[:space:]]+)?" key "[[:space:]]*[=:][[:space:]]*" }
        $0 ~ pattern {
            count++
            value = $0
            sub(pattern, "", value)
            sub(/[[:space:]]+$/, "", value)
            first = substr(value, 1, 1)
            if (length(value) >= 2 && (first == "\"" || first == quote) && substr(value, length(value)) == first) value = substr(value, 2, length(value) - 2)
        }
        END { if (count > 1) exit 1; print value }
    ' .env.prod
}

# The bundle holds exactly the regular files its newline-terminated MANIFEST lists, REVISION last; no
# installation state or names the instance root reserves, no absolute or parent paths.
validate_bundle_manifest() {
    [ -f "$1/MANIFEST" ] && [ -z "$(tail -c 1 "$1/MANIFEST")" ] && [ "$(tail -n 1 "$1/MANIFEST")" = ./REVISION ] &&
        [ "$(cd "$1" && find . -type f | LC_ALL=C sort)" = "$(LC_ALL=C sort "$1/MANIFEST")" ] &&
        [ -z "$(cd "$1" && find . ! -type f ! -type d)" ] &&
        ! grep -Ev '^\./[A-Za-z0-9_.-]+(/[A-Za-z0-9_.-]+)*$' "$1/MANIFEST" > /dev/null &&
        ! grep -E '^\./(.*/)?\.\.?(/|$)|^\./(\.env\.prod|\.heptapod|releases|current|\.current\.tmp)(/|$)' "$1/MANIFEST" > /dev/null
}

# The highest annotated vX.Y.Z tag on commit $1; prereleases and lightweight tags never name an install.
release_tag_at() {
    command -v git >/dev/null 2>&1 && git rev-parse --git-dir >/dev/null 2>&1 || return 0
    # awk, not grep: no matching tag is a normal result, not a failure under pipefail. The highest version is picked in awk
    # too, because installs run with a minimal PATH (no sort or tail).
    git tag --points-at "$1" | awk '/^v[0-9]+\.[0-9]+\.[0-9]+$/' | while IFS= read -r tag; do
        [ "$(git cat-file -t "refs/tags/$tag")" != tag ] || printf '%s\n' "$tag"
    done | awk -F. '{ major = substr($1, 2) + 0; minor = $2 + 0; patch = $3 + 0
        if (best == "" || major > bm || (major == bm && (minor > bn || (minor == bn && patch > bp)))) { best = $0; bm = major; bn = minor; bp = patch } }
        END { if (best != "") print best }'
}

# The registry release images come from: HEPTAPOD_IMAGE_REGISTRY, or the registry of compose.prod.yaml's defaults.
release_registry() {
    default_app_repository=$(bash "$release_dir/scripts/image-reference.sh" app) || return 1
    registry=${HEPTAPOD_IMAGE_REGISTRY:-${default_app_repository%/*}}
    registry_host=${registry%%/*}
    case "$registry" in
        ''|*://*|/*|*/|*[!a-zA-Z0-9._:/-]*) echo 'Invalid HEPTAPOD_IMAGE_REGISTRY; use a registry/repository prefix without a scheme, or run unset HEPTAPOD_IMAGE_REGISTRY to use the official registry. See https://heptapod.watch/docs/running-it/hetzner/#recover-a-failed-first-install' >&2; exit 1 ;;
    esac
}

# Succeeds when every image resolve_release_images would pull for $release_sha is already in the local store, with one
# release digest of its repository and the release's revision label: the same checks it runs after its pull.
release_images_present() {
    release_browser=${1:?Pass the browser selection}
    release_registry || return 1
    for component in app lighthouse; do
        [ "$component" != lighthouse ] || [ "$release_browser" = true ] || continue
        default_repository=$(bash "$release_dir/scripts/image-reference.sh" "$component") || return 1
        repository="$registry/${default_repository##*/}"
        digests=$(docker image inspect --format '{{range .RepoDigests}}{{println .}}{{end}}' "$repository:$release_sha" 2>/dev/null) || return 1
        digest=$(printf '%s\n' "$digests" | awk -v prefix="$repository@sha256:" 'index($0, prefix) == 1')
        [ "$(printf '%s\n' "$digest" | wc -l | tr -d ' ')" = 1 ] && printf '%s\n' "${digest#"$repository@"}" | grep -Eq '^sha256:[a-f0-9]{64}$' || return 1
        [ "$(docker image inspect --format '{{index .Config.Labels "org.opencontainers.image.revision"}}' "$digest" 2>/dev/null)" = "$release_sha" ] || return 1
    done
}

resolve_release_images() {
    release_browser=${1:?Pass the browser selection}
    release_version=$(release_tag_at "$release_sha")
    release_registry || return 1
    candidate_app=
    candidate_lighthouse=
    for component in app lighthouse; do
        [ "$component" != lighthouse ] || [ "$release_browser" = true ] || continue
        default_repository=$(bash "$release_dir/scripts/image-reference.sh" "$component") || return 1
        repository="$registry/${default_repository##*/}"
        if ! docker pull "$repository:$release_sha"; then
            echo "Cannot pull $repository:$release_sha: check registry access (docker login $registry_host for private packages), network/disk errors, and whether CI has published this main commit. Old stack untouched. See https://heptapod.watch/docs/running-it/hetzner/#recover-a-failed-first-install" >&2
            exit 1
        fi
        digests=$(docker image inspect --format '{{range .RepoDigests}}{{println .}}{{end}}' "$repository:$release_sha")
        digest=$(printf '%s\n' "$digests" | awk -v prefix="$repository@sha256:" 'index($0, prefix) == 1')
        if [ "$(printf '%s\n' "$digest" | wc -l | tr -d ' ')" != 1 ] || ! printf '%s\n' "${digest#"$repository@"}" | grep -Eq '^sha256:[a-f0-9]{64}$'; then
            echo "Expected exactly one release digest for $repository:$release_sha; got: $digests. Check with docker image inspect $repository:$release_sha; use Docker Engine, not Podman: https://heptapod.watch/docs/running-it/hetzner/#other-linux-distributions" >&2
            exit 1
        fi
        # Not "revision": this file is sourced by install.sh, whose global $revision holds the operator's --revision.
        image_revision=$(docker image inspect --format '{{index .Config.Labels "org.opencontainers.image.revision"}}' "$digest")
        [ "$image_revision" = "$release_sha" ] || { echo "Revision label mismatch for $digest: expected $release_sha, got $image_revision. Check docker image inspect $digest; do not start this image. Verify the release and registry before rerunning: https://heptapod.watch/docs/running-it/hetzner/#recover-a-failed-first-install" >&2; exit 1; }
        case "$component" in app) candidate_app=$digest ;; lighthouse) candidate_lighthouse=$digest ;; esac
    done
}

validate_image_keys() {
    for image_key in APP_IMAGE LIGHTHOUSE_IMAGE; do
        image_mentions=$(grep -cE "(^|[^[:alnum:]_])$image_key([^[:alnum:]_]|$)" .env.prod || [ "$?" = 1 ])
        [ "$image_mentions" -le 1 ] || { echo "Ambiguous $image_key in .env.prod; find duplicates with grep -n $image_key .env.prod and remove them. See https://heptapod.watch/docs/running-it/configuration/" >&2; exit 1; }
        case "$image_key" in
            APP_IMAGE) image_shell_set=${APP_IMAGE+x} ;;
            LIGHTHOUSE_IMAGE) image_shell_set=${LIGHTHOUSE_IMAGE+x} ;;
        esac
        [ "$image_shell_set" != x ] || { echo "Unset exported $image_key; release images are managed in .env.prod (empty exports also override pins). Run unset $image_key, then run the command again: https://heptapod.watch/docs/running-it/configuration/" >&2; exit 1; }
    done
}

pin_release_images() {
    # Compose accepts export, colon and whitespace dotenv spellings. Replace the whole managed definition.
    command -v sync >/dev/null 2>&1 || { echo 'sync (coreutils) is required to persist release pins. Install coreutils with your package manager and check command -v sync before rerunning: https://heptapod.watch/docs/running-it/hetzner/#other-linux-distributions' >&2; exit 1; }
    # Published images are main builds and report sha-<short>; a bundle install reports its release tag instead, a Git
    # checkout the release_version its candidate was resolved with. Without one the image's own version applies (a
    # --build bakes git describe), so a stale pinned tag is dropped.
    if [ -f "$release_dir/RELEASE" ]; then release_version=$(cat "$release_dir/RELEASE"); fi
    pin_tmp=$(mktemp .env.prod.XXXXXX)
    awk -v app="$candidate_app" -v lighthouse="$candidate_lighthouse" -v version="${release_version:-}" '
        /^[[:space:]]*(export[[:space:]]+)?APP_IMAGE[[:space:]]*[=:]/ { print "APP_IMAGE=" app; app_seen=1; next }
        /^[[:space:]]*(export[[:space:]]+)?LIGHTHOUSE_IMAGE[[:space:]]*[=:]/ { if (lighthouse != "") { print "LIGHTHOUSE_IMAGE=" lighthouse; lighthouse_seen=1; next } }
        /^[[:space:]]*(export[[:space:]]+)?HEPTAPOD_VERSION[[:space:]]*[=:]/ { if (version != "") { print "HEPTAPOD_VERSION=" version; version_seen=1 }; next }
        { print }
        END { if (!app_seen) print "APP_IMAGE=" app; if (lighthouse != "" && !lighthouse_seen) print "LIGHTHOUSE_IMAGE=" lighthouse; if (version != "" && !version_seen) print "HEPTAPOD_VERSION=" version }
    ' .env.prod > "$pin_tmp"
    chmod 600 "$pin_tmp"
    sync "$pin_tmp"
    mv "$pin_tmp" .env.prod
    sync .
}
