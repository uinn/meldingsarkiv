#!/usr/bin/env bash
# altinn.sh — registrer institusjonens system i Altinns systemregister og be om én systembruker på det
# overordnede orgnr-et. Tokenet hentes fra institusjonens IntArk-gateway (/maskinporten); skriptet snakker aldri
# direkte med Maskinporten. Se docs/altinn/README.md og docs/oppsett.md.
# Skriver aldri ut tokens (bare dekodede claims) med mindre ALTINN_PRINT_TOKEN=1.
# --dry-run skriver kall (uten hemmeligheter) til stderr og gjør ingen nettverkskall.
#
# Bruk: docs/altinn/altinn.sh [--dry-run] <kommando> [arg]
#   token <scope>          Maskinporten-token fra gatewayen; viser consumer/scope/exp
#   exchange <scope>       token + veksling til Altinn-token; viser Altinn-claims
#   list-systems           GET  systemregister/vendor
#   register-system        POST systemregister/vendor  (docs/altinn/system.json)
#   get-system             GET  systemregister/vendor/<systemId>
#   request-systemuser     POST systemuser/request/vendor  (part ALTINN_PARTY_ORGNO, rettigheter fra system.json)
#   get-request <id>       GET  systemuser/request/vendor/<id>
#   list-systemusers       GET  systemuser/vendor/bysystem/<systemId>
#
# Påkrevd (i .env.maskinporten i repo-rota, eller eksportert): GATEWAY_URL (https://gw-<inst>.intark.uh-it.no),
# GATEWAY_API_KEY (alias MASKINPORTEN_API_KEY), ALTINN_PARTY_ORGNO (for request-systemuser).
# MP_CLIENT_ID: standard er clientId fra system.json. system.json må være fylt inn (ingen SETT_INN igjen).
# Valgfritt: ALTINN_BASE_URL, TOKEN_PATH, TOKEN_METHOD, ALTINN_ENV_FILE, ALTINN_SYSTEM_FILE, ALTINN_RAW_TOKEN=1.

set -euo pipefail
shopt -s inherit_errexit

HERE=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
ENV_FILE=${ALTINN_ENV_FILE:-"$HERE/../../.env.maskinporten"}
if [[ -f "$ENV_FILE" ]]; then
    # Allerede eksporterte variabler vinner over fila.
    while IFS='=' read -r k v; do
        [[ -z "$k" || "$k" == \#* ]] && continue
        v=${v%\"}; v=${v#\"}
        [[ -z "${!k:-}" ]] && export "$k=$v"
    done < "$ENV_FILE"
fi

ALTINN_BASE_URL=${ALTINN_BASE_URL:-https://platform.altinn.no}
GATEWAY_URL=${GATEWAY_URL:-}               # institusjonens IntArk-gateway; ingen standard
GATEWAY_URL=${GATEWAY_URL%/}
TOKEN_PATH=${TOKEN_PATH:-/maskinporten}   # f.eks. /test/maskinporten
TOKEN_METHOD=${TOKEN_METHOD:-POST}        # GET virker bare der GET-til-POST-rettelsen er på plass
SYSTEM_FILE=${ALTINN_SYSTEM_FILE:-"$HERE/system.json"}
# Fylt inn: ingen SETT_INN-plassholdere igjen i system.json.
SYSTEM_FILLED=0
if [[ -f "$SYSTEM_FILE" ]] && ! grep -q SETT_INN "$SYSTEM_FILE"; then SYSTEM_FILLED=1; fi
SYSTEM_ID=$( (( SYSTEM_FILLED )) && jq -r .id "$SYSTEM_FILE" || true)
# MASKINPORTEN_API_KEY godtas som alias; klient-id er den som står i system.json.
GATEWAY_API_KEY=${GATEWAY_API_KEY:-${MASKINPORTEN_API_KEY:-}}
MP_CLIENT_ID=${MP_CLIENT_ID:-$( (( SYSTEM_FILLED )) && jq -r '.clientId[0]' "$SYSTEM_FILE" || true)}
PARTY_ORGNO=${ALTINN_PARTY_ORGNO:-}        # overordnet orgnr (orgledd/hovedenhet); ingen standard
API="$ALTINN_BASE_URL/authentication/api/v1"

SCOPE_REGISTER=altinn:authentication/systemregister.write
SCOPE_REQ_WRITE=altinn:authentication/systemuser.request.write
SCOPE_REQ_READ=altinn:authentication/systemuser.request.read

DRY=0
if [[ "${1:-}" == "--dry-run" ]]; then DRY=1; shift; fi
CMD=${1:-}
ARG=${2:-}

usage() { sed -n '2,21p' "$0" >&2; exit 2; }

# Hemmeligheter går aldri på kommandolinja (synlig i /proc): headere skrives til en 0600-fil som curl leser.
umask 077
HDR=$(mktemp)
trap 'rm -f "$HDR" "${REQ_BODY:-}"' EXIT
need() { [[ -n "${!1:-}" ]] || { echo "Mangler $1 (sett i $ENV_FILE eller eksporter)" >&2; exit 2; }; }
need_system() {
    (( SYSTEM_FILLED )) && return 0
    echo "Fyll inn $SYSTEM_FILE først: SETT_INN-plassholderne må byttes ut (se docs/altinn/README.md)" >&2
    exit 2
}
need_gateway() {
    need GATEWAY_URL
    [[ "$GATEWAY_URL" == https://* ]] || { echo "GATEWAY_URL må begynne med https://" >&2; exit 2; }
}

# Dekoder JWT-payload (del 2) til JSON.
jwt_payload() {
    local p
    p=$(cut -d. -f2 <<<"$1" | tr '_-' '/+')
    case $(( ${#p} % 4 )) in 2) p="$p==";; 3) p="$p=";; esac
    base64 -d <<<"$p" 2>/dev/null | jq .
}

# http METHOD URL BEARER-TOKEN [BODYFILE]  → setter STATUS og BODY
http() {
    local method=$1 url=$2 bearer=$3 bodyfile=${4:-}
    if (( DRY )); then
        {
            echo "$method $url"
            echo "  Authorization: Bearer ***"
            [[ -n "$bodyfile" ]] && { echo "  Content-Type: application/json"; cat "$bodyfile"; }
        } >&2
        STATUS=000; BODY='{}'
        return
    fi
    local raw
    printf 'Authorization: Bearer %s\n' "$bearer" > "$HDR"
    if [[ -n "$bodyfile" ]]; then
        raw=$(curl -sS -X "$method" -H "@$HDR" -H "Content-Type: application/json" \
              --data-binary "@$bodyfile" -w $'\n%{http_code}' "$url")
    else
        raw=$(curl -sS -X "$method" -H "@$HDR" -w $'\n%{http_code}' "$url")
    fi
    STATUS=${raw##*$'\n'}
    BODY=${raw%$'\n'*}
}

# mp_token SCOPE → Maskinporten access_token (via gatewayen, POST)
mp_token() {
    need_gateway; need GATEWAY_API_KEY; need MP_CLIENT_ID
    local url="$GATEWAY_URL$TOKEN_PATH"
    if (( DRY )); then
        {
            echo "$TOKEN_METHOD $url"
            echo "  X-Gravitee-Api-Key: ***"
            echo "  scope: $1"
            echo "  iss: $MP_CLIENT_ID"
        } >&2
        echo "dry-run-token"
        return
    fi
    local raw status body
    printf 'X-Gravitee-Api-Key: %s\n' "$GATEWAY_API_KEY" > "$HDR"
    raw=$(curl -sS -X "$TOKEN_METHOD" -H "@$HDR" -H "scope: $1" -H "iss: $MP_CLIENT_ID" -w $'\n%{http_code}' "$url")
    status=${raw##*$'\n'}; body=${raw%$'\n'*}
    if [[ "$status" != 200 ]]; then
        echo "Gateway $TOKEN_PATH svarte $status:" >&2; echo "$body" >&2; exit 1
    fi
    jq -er .access_token <<<"$body" || { echo "Ingen access_token i svaret" >&2; exit 1; }
}

# altinn_token SCOPE → Altinn-JWT (vekslet), eller rått Maskinporten-token med ALTINN_RAW_TOKEN=1
altinn_token() {
    local mp
    mp=$(mp_token "$1" | tail -1) || exit 1
    [[ -n "$mp" ]] || exit 1
    if [[ "${ALTINN_RAW_TOKEN:-0}" == 1 ]]; then echo "$mp"; return; fi
    http GET "$API/exchange/maskinporten" "$mp"
    if (( DRY )); then echo "dry-run-altinn-token"; return; fi
    if [[ "$STATUS" != 200 ]]; then
        echo "Veksling svarte $STATUS (prøv ALTINN_RAW_TOKEN=1):" >&2; echo "$BODY" >&2; exit 1
    fi
    tr -d '"' <<<"$BODY"
}

show_token() { # skriver dekodede claims, eller selve tokenet ved ALTINN_PRINT_TOKEN=1
    if [[ "${ALTINN_PRINT_TOKEN:-0}" == 1 ]]; then echo "$1"; else jwt_payload "$1" | jq 'del(.jti)'; fi
}

# report [JQ-FILTER] — 2xx: skriv svaret (gjennom filteret, om gitt); ellers hele feilsvaret og avslutt med 1.
report() {
    (( DRY )) && return 0
    local filter=${1:-.}
    echo "HTTP $STATUS"
    if [[ "$STATUS" == 2* ]]; then
        jq "$filter" <<<"$BODY" 2>/dev/null || echo "$BODY"
        return 0
    fi
    jq . <<<"$BODY" 2>/dev/null || echo "$BODY"
    if [[ "$STATUS" == 409 ]] || jq -e '.validationErrors[]? | select(.code == 2)' <<<"$BODY" >/dev/null 2>&1; then
        echo "Systemet finnes alt – bruk get-system og gå videre til request-systemuser." >&2
    fi
    exit 1
}

case "$CMD" in
    token)
        [[ -n "$ARG" ]] || usage
        t=$(mp_token "$ARG" | tail -1); (( DRY )) || show_token "$t" ;;
    exchange)
        [[ -n "$ARG" ]] || usage
        t=$(altinn_token "$ARG" | tail -1); (( DRY )) || show_token "$t" ;;
    list-systems)
        t=$(altinn_token "$SCOPE_REGISTER" | tail -1)
        http GET "$API/systemregister/vendor" "$t"
        report '.[] | {systemId, vendor: .systemVendorOrgNumber, isVisible}' ;;
    register-system)
        need_system
        t=$(altinn_token "$SCOPE_REGISTER" | tail -1)
        http POST "$API/systemregister/vendor" "$t" "$SYSTEM_FILE"
        report ;;
    get-system)
        need_system
        t=$(altinn_token "$SCOPE_REGISTER" | tail -1)
        http GET "$API/systemregister/vendor/$SYSTEM_ID" "$t"; report ;;
    request-systemuser)
        need_system; need ALTINN_PARTY_ORGNO
        [[ "$PARTY_ORGNO" =~ ^[0-9]{9}$ ]] || { echo "ALTINN_PARTY_ORGNO må være 9 sifre" >&2; exit 2; }
        t=$(altinn_token "$SCOPE_REQ_WRITE" | tail -1)
        REQ_BODY=$(mktemp)
        jq --arg sid "$SYSTEM_ID" --arg org "$PARTY_ORGNO" \
           '{integrationTitle: .name.nb, systemId: $sid, partyOrgNo: $org, rights: .rights, accessPackages: []}' \
           "$SYSTEM_FILE" > "$REQ_BODY"
        http POST "$API/systemuser/request/vendor" "$t" "$REQ_BODY"
        report '{id, status, confirmUrl, created, escalated, timedOut}' ;;
    get-request)
        [[ -n "$ARG" ]] || usage
        t=$(altinn_token "$SCOPE_REQ_READ" | tail -1)
        http GET "$API/systemuser/request/vendor/$ARG" "$t"
        report '{id, status, confirmUrl, created, partyOrgNo, systemId, escalated, timedOut}' ;;
    list-systemusers)
        need_system
        t=$(altinn_token "$SCOPE_REGISTER" | tail -1)
        http GET "$API/systemuser/vendor/bysystem/$SYSTEM_ID" "$t"
        report '(.items // .data // .)[] | {id, reporteeOrgNo, userType, created, integrationTitle}' ;;
    *) usage ;;
esac
