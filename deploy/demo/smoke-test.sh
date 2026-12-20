#!/usr/bin/env bash
# Usage: deploy/demo/smoke-test.sh http://localhost:10000
set -euo pipefail
base="${1%/}"
j=(-s --max-time 60 -H 'Accept: application/json' -H 'Content-Type: application/json')

expect() { # label, wanted status, curl args...
  local label="$1" want="$2" got; shift 2
  got="$(curl -s -o /dev/null -w '%{http_code}' --max-time 60 "$@")"
  echo "$label: $got"
  [ "$got" = "$want" ] || { echo "FAILED: $label wanted $want"; exit 1; }
}

expect "health" 200 "$base/up"
expect "home page" 200 "$base/"
expect "login page" 200 "$base/login"
expect "member portal page" 200 "$base/portal"
expect "missing build file" 404 "$base/assets/none.js"
expect "private file" 200 "$base/.env"
curl -s "$base/.env" | grep -q '<div id="root">' || { echo "FAILED: .env is exposed"; exit 1; }
expect "api without login" 401 -H 'Accept: application/json' "$base/api/auth/me"

login="$(curl "${j[@]}" -X POST -d '{"username":"admin","password":"Password@123"}' "$base/api/auth/login")"
token="$(sed -n 's/.*"token":"\([^"]*\)".*/\1/p' <<<"$login")"
[ -n "$token" ] || { echo "FAILED: admin login: $login"; exit 1; }
for path in auth/me dashboard members loans mpesa/transactions setup/branches setup/mpesa_shortcodes; do
  expect "api $path" 200 -H "Authorization: Bearer $token" -H 'Accept: application/json' "$base/api/$path"
done
members="$(curl "${j[@]}" -H "Authorization: Bearer $token" "$base/api/members" | grep -o '"member_no":"M[0-9]*"' | sort -u | wc -l)"
echo "sample members: $members"
[ "$members" -ge 8 ] || { echo "FAILED: sample data missing"; exit 1; }
echo "ALL CHECKS PASSED"
