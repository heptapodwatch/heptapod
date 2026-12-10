#!/bin/sh
# Generates the issuer-rotation leaves: fixtures.test signed by two intermediates of one organization
# (issuer-r1.crt, issuer-r2.crt: O=Example Trust, CN=Example R1/R2) and by another organization with the
# same CN (issuer-other.crt: O=Other Trust, CN=Example R1), plus an issuer with two O values whose first is
# the same organization (issuer-multi-o.crt: O=Example Trust, O=Example Trust Labs, CN=Example R3). Keys are
# disposable and not retained; tests
# supply the native verdict, so these certificates are never served or trusted.
# Usage (inside the app container): sh addons/certificate_health/tests/Fixtures/generate-issuers.sh
set -eu
out=$(cd "$(dirname "$0")" && pwd)
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
printf 'basicConstraints=critical,CA:FALSE\nextendedKeyUsage=serverAuth\nsubjectAltName=DNS:fixtures.test\n' > "$work/leaf.ext"
serial=3001
for spec in 'issuer-r1:/O=Example Trust/CN=Example R1' 'issuer-r2:/O=Example Trust/CN=Example R2' 'issuer-other:/O=Other Trust/CN=Example R1' 'issuer-multi-o:/O=Example Trust/O=Example Trust Labs/CN=Example R3'; do
    name=${spec%%:*}
    openssl req -x509 -newkey rsa:2048 -nodes -sha256 -days 7300 -subj "${spec#*:}" \
        -addext 'basicConstraints=critical,CA:TRUE' -keyout "$work/$name-ca.key" -out "$work/$name-ca.crt"
    openssl req -new -newkey rsa:2048 -nodes -sha256 -subj '/CN=fixtures.test' \
        -keyout "$work/$name.key" -out "$work/$name.csr"
    openssl x509 -req -in "$work/$name.csr" -CA "$work/$name-ca.crt" -CAkey "$work/$name-ca.key" \
        -set_serial "$serial" -days 7300 -sha256 -extfile "$work/leaf.ext" -out "$out/$name.crt"
    serial=$((serial + 1))
done
