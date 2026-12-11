#!/usr/bin/env bash
# levant-api.sh — Hermes's tools onto the LEVANT operator API (the request
# lifecycle). Every subcommand is one bearer call to an endpoint Hermes is
# authorized to reach as its own Intake Operator identity. No browser, no
# Starlink write — those are the extension + the deterministic worker.
#
# Auth: the scoped bearer token lives in the profile .env as LEVANT_AGENT_TOKEN,
# minted by the owner with `php artisan intake:hermes-operator <email>
# --abilities=read` (the READ-ONLY pilot; `operate` is a later, separately
# authorized step) on LEVANT and pasted in by hand. Never printed, never logged,
# never committed. Until it is set, every call is --dry-run only.
#
# The token is read from the environment if present, else loaded from the
# profile .env directly (below) — so the skill works whether or not the Hermes
# terminal tool exports the profile .env into the command environment. The value
# is only ever used in the Authorization header; it is never echoed.
#
# Base URL: LEVANT_BASE_URL (default the production host). Reached over the
# company VPN, exactly as the inventory worker reaches LEVANT.
#
# Usage:
#   levant-api.sh requests [--status pending] [--type plan_change] [--page 1]
#   levant-api.sh request <id>
#   levant-api.sh claim <id>
#   levant-api.sh escalate <id> <revision>            # reason is payment_due only
#   levant-api.sh withdraw <id> <handoff_id> <revision>
#   levant-api.sh convert <id> <target> <reason> <revision>
#   levant-api.sh complete <id> <done|not_done> <revision>
#   add --dry-run to any command to print the request without sending it.
set -uo pipefail

# Load the scoped token (and optional base URL) from the profile .env when the
# environment did not already supply them. We do NOT `source` the file (that
# would execute shell); we read only these two keys, taking the last assignment
# and stripping one layer of surrounding quotes. This is the one place the token
# is read; it is never printed. Override the path with LEVANT_ENV_FILE.
ENV_FILE="${LEVANT_ENV_FILE:-$HOME/.hermes/profiles/starlink-ops/.env}"
if [[ -f "$ENV_FILE" ]]; then
  if [[ -z "${LEVANT_AGENT_TOKEN:-}" ]]; then
    _v="$(grep -E '^[[:space:]]*LEVANT_AGENT_TOKEN=' "$ENV_FILE" | tail -1 | cut -d= -f2-)"
    _v="${_v%\"}"; _v="${_v#\"}"; _v="${_v%\'}"; _v="${_v#\'}"
    [[ -n "$_v" ]] && export LEVANT_AGENT_TOKEN="$_v"
    unset _v
  fi
  if [[ -z "${LEVANT_BASE_URL:-}" ]]; then
    _b="$(grep -E '^[[:space:]]*LEVANT_BASE_URL=' "$ENV_FILE" | tail -1 | cut -d= -f2-)"
    _b="${_b%\"}"; _b="${_b#\"}"; _b="${_b%\'}"; _b="${_b#\'}"
    [[ -n "$_b" ]] && export LEVANT_BASE_URL="$_b"
    unset _b
  fi
fi

BASE="${LEVANT_BASE_URL:-https://sl-helper.levant-link.com}"
TOKEN="${LEVANT_AGENT_TOKEN:-}"
DRY=0
ARGS=()
for a in "$@"; do
  if [[ "$a" == "--dry-run" ]]; then DRY=1; else ARGS+=("$a"); fi
done
set -- "${ARGS[@]:-}"

die() { echo "levant-api: $*" >&2; exit 2; }
[[ $# -ge 1 ]] || die "no subcommand (see the header for usage)"

# Build and run (or print) one call. $1 METHOD, $2 PATH, $3 JSON body or ''.
call() {
  local method="$1" path="$2" body="${3:-}"
  local url="${BASE%/}${path}"
  if [[ $DRY -eq 1 || -z "$TOKEN" ]]; then
    [[ -z "$TOKEN" && $DRY -eq 0 ]] && echo "levant-api: LEVANT_AGENT_TOKEN is not set — showing the request only (dry run)." >&2
    echo "# ${method} ${url}"
    echo "# Authorization: Bearer <LEVANT_AGENT_TOKEN>"
    [[ -n "$body" ]] && echo "# body: ${body}"
    return 0
  fi
  # The token travels on curl's stdin (`-H @-`, curl >= 7.55), written by the
  # `printf` builtin — never in curl's argv, where any user on the host reads
  # it from the process list (`ps`, /proc/<pid>/cmdline) while the call runs.
  local args=(-sS -X "$method" "$url"
    -H @-
    -H "Accept: application/json"
    -w $'\n{"http_status": %{http_code}}\n')
  if [[ -n "$body" ]]; then args+=(-H "Content-Type: application/json" --data "$body"); fi
  printf 'Authorization: Bearer %s\n' "$TOKEN" | curl "${args[@]}"
}

# An id, a revision or a page goes into a URL or a body as a bare number, and
# nothing else: `1/../../<path>?` would otherwise steer this token to another
# endpoint (the server refuses non-numeric ids too; this refuses them first).
number() { [[ "$2" =~ ^(0|[1-9][0-9]{0,17})$ ]] || die "$1 must be a whole number"; }
# A filter value is a plain word; anything that could add a query parameter
# (`&`, `=`, `#`, spaces) is refused rather than encoded.
word() { [[ "$2" =~ ^[A-Za-z0-9_-]{1,64}$ ]] || die "$1 must be a plain word (letters, digits, _ or -)"; }

# One JSON string literal for $2 (named $1 in a refusal), into JSON_OUT.
#
# Byte by byte in the C locale, so it behaves the same on every bash (3.2 on a
# Mac, 5.x on the VPS) and never depends on how a bash version treats a
# backslash in a ${v//…/…} replacement: `"` and `\` are escaped, every C0
# control character (U+0000–U+001F) becomes its escape, and every other byte
# is kept. Text that is not well-formed UTF-8 (a stray byte, an overlong form,
# a surrogate) cannot be a JSON string, and is refused before any request —
# never sent for the server to read as garbage.
json_string() {
  local LC_ALL=C
  local s="$2" out='"' i n ch code need=0 lo=128 hi=191
  n=${#s}
  (( n <= 8192 )) || die "$1 is too long"
  for (( i = 0; i < n; i++ )); do
    ch="${s:i:1}"
    printf -v code '%d' "'$ch"
    (( code < 0 )) && (( code += 256 ))
    if (( code >= 128 )); then
      if (( need > 0 )); then
        (( code >= lo && code <= hi )) || die "$1 is not valid UTF-8 text"
        (( need -= 1 )); lo=128; hi=191
      elif (( code >= 0xC2 && code <= 0xDF )); then need=1
      elif (( code == 0xE0 )); then need=2; lo=0xA0
      elif (( code == 0xED )); then need=2; hi=0x9F
      elif (( code >= 0xE1 && code <= 0xEF )); then need=2
      elif (( code == 0xF0 )); then need=3; lo=0x90
      elif (( code >= 0xF1 && code <= 0xF3 )); then need=3
      elif (( code == 0xF4 )); then need=3; hi=0x8F
      else die "$1 is not valid UTF-8 text"
      fi
      out+="$ch"
      continue
    fi
    (( need == 0 )) || die "$1 is not valid UTF-8 text"
    case "$code" in
      34) out+='\"' ;;
      92) out+='\\' ;;
      8) out+='\b' ;;
      9) out+='\t' ;;
      10) out+='\n' ;;
      12) out+='\f' ;;
      13) out+='\r' ;;
      *)
        if (( code < 32 )); then
          printf -v ch '\\u%04x' "$code"
        fi
        out+="$ch" ;;
    esac
  done
  (( need == 0 )) || die "$1 is not valid UTF-8 text"
  JSON_OUT="${out}\""
}

# A JSON object from typed fields: json <int|str> key value ...
#
# The type is the CALLER's, never guessed from the value: an id or a revision
# is a number (canonical — `007` is refused, it is not JSON), and a text field
# is a string whatever it looks like — a reason of `007` or `123` stays text.
# (It used to emit anything digit-shaped bare: `"reason":007`, not JSON.)
# Run in $( … ): a refusal exits that subshell only, so every caller checks it.
json() {
  local out="{" first=1 type k v
  while [[ $# -ge 3 ]]; do
    type="$1"; k="$2"; v="$3"; shift 3
    [[ $first -eq 1 ]] || out+=","
    first=0
    case "$type" in
      int)
        [[ "$v" =~ ^(0|[1-9][0-9]{0,17})$ ]] || die "$k must be a whole number"
        out+="\"${k}\":${v}" ;;
      str)
        json_string "$k" "$v"
        out+="\"${k}\":${JSON_OUT}" ;;
      *) die "json: unknown field type '$type'" ;;
    esac
  done
  [[ $# -eq 0 ]] || die "json: incomplete field"
  printf '%s}\n' "$out"
}

sub="$1"; shift || true
case "$sub" in
  requests)
    q=""
    while [[ $# -gt 0 ]]; do
      [[ $# -ge 2 ]] || die "$1 needs a value"
      case "$1" in
        --status) word status "$2"; q+="${q:+&}status=$2"; shift 2;;
        --type)   word type "$2"; q+="${q:+&}type=$2"; shift 2;;
        --page)   number page "$2"; q+="${q:+&}page=$2"; shift 2;;
        --reference) word reference "$2"; q+="${q:+&}reference=$2"; shift 2;;
        *) die "unknown flag $1";;
      esac
    done
    call GET "/api/starlink/intake/requests${q:+?$q}" "" ;;
  request)
    [[ $# -ge 1 ]] || die "request <id>"
    number id "$1"
    call GET "/api/starlink/intake/requests/$1" "" ;;
  claim)
    [[ $# -ge 1 ]] || die "claim <id>"
    number id "$1"
    call POST "/api/starlink/intake/requests/$1/claim" "" ;;
  escalate)
    # The agent surface accepts reason=payment_due only (no free text to the
    # supplier's Telegram group) — DECISIONS 2026-11-01.
    [[ $# -ge 2 ]] || die "escalate <id> <revision>"
    number id "$1"; number revision "$2"
    body="$(json str reason payment_due int revision "$2")" || exit 2
    call POST "/api/starlink/intake/requests/$1/supplier-handoff" "$body" ;;
  withdraw)
    [[ $# -ge 3 ]] || die "withdraw <id> <handoff_id> <revision>"
    number id "$1"; number handoff_id "$2"; number revision "$3"
    body="$(json int handoff_id "$2" int revision "$3")" || exit 2
    call POST "/api/starlink/intake/requests/$1/supplier-handoff/withdraw" "$body" ;;
  convert)
    # target: stopped_device_reactivation | device_stop | device_temporary_stop | fault
    # (plan_change is refused on the agent surface). A Supervisor still approves.
    # The reason is free text, always sent as a JSON string.
    [[ $# -ge 4 ]] || die "convert <id> <target> <reason> <revision>"
    number id "$1"; word target "$2"; number revision "$4"
    body="$(json str target "$2" str reason "$3" int revision "$4")" || exit 2
    call POST "/api/starlink/intake/requests/$1/convert" "$body" ;;
  complete)
    # outcome: done (ONLY on verified execution evidence) | not_done.
    [[ $# -ge 3 ]] || die "complete <id> <done|not_done> <revision>"
    number id "$1"; number revision "$3"
    [[ "$2" == "done" || "$2" == "not_done" ]] || die "outcome must be done or not_done"
    body="$(json str outcome "$2" int revision "$3")" || exit 2
    call POST "/api/starlink/intake/requests/$1/complete" "$body" ;;
  *) die "unknown subcommand '$sub'";;
esac
