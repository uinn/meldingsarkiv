#!/usr/bin/env bash
# deploy.sh — ship one commit of this repo to the archiver host and switch to it (docs/oppsett.md, avsnitt 10).
#
#   deploy/deploy.sh [--dry-run] --host root@archiver.institusjon.example [--base /opt/inntektsmelding] [--ref HEAD]
#   deploy/deploy.sh [--dry-run] --host … [--base …] rollback
#
# The host is required: --host user@host, or the environment variable DEPLOY_HOST (--host wins). There is
# no default host.
# Layout on the host: <base>/releases/<sha>, <base>/current -> releases/<sha>, <base>/shared/.env (secrets,
# linked into each release), <base>/var (state DB, logs, backups). The host needs no GitHub access: the
# commit travels as `git archive` over ssh; composer installs the dependencies there.
# Steps stop at the first failure, so `current` only ever points at a release that installed and linted;
# such a release gets a .deployed marker, and rollback only returns to marked releases. Failed releases are
# pruned by the next good deploy; the 5 newest good ones are kept. shared/ and var/ are never touched.
# --dry-run prints the commands (DRY: …) and runs nothing.

set -Eeuo pipefail

HOST=${DEPLOY_HOST:-}
BASE=/opt/inntektsmelding
REF=HEAD
DRY=0
CMD=deploy
KEEP=5

while (($#)); do
    case "$1" in
        --dry-run) DRY=1 ;;
        --host) HOST=$2; shift ;;
        --base) BASE=${2%/}; shift ;;
        --ref) REF=$2; shift ;;
        rollback) CMD=rollback ;;
        -h|--help) sed -n '2,15p' "$0"; exit 0 ;;
        *) echo "unknown argument: $1" >&2; exit 2 ;;
    esac
    shift
done

[[ -n $HOST ]] || { echo "deploy: --host (or DEPLOY_HOST) is required" >&2; exit 2; }

SWITCHED=0
trap 'if ((SWITCHED)); then echo "deploy: failed after the switch (line $LINENO); current points at the new release" >&2; else echo "deploy: failed (line $LINENO); current not switched" >&2; fi' ERR

# remote SCRIPT: run SCRIPT on the host under bash -euo pipefail.
remote() {
    if ((DRY)); then
        echo "DRY: ssh $HOST $1"
        return
    fi
    ssh -o BatchMode=yes "$HOST" "bash -euo pipefail -c $(printf '%q' "$1")"
}

if [[ $CMD == rollback ]]; then
    trap - ERR
    remote "cd $BASE && cur=\$(basename \"\$(readlink current)\") && prev=\$({ ls -1t releases/*/.deployed 2>/dev/null || true; } | cut -d/ -f2 | { grep -vx \"\$cur\" || true; } | head -n 1) && if [ -z \"\$prev\" ]; then echo \"rollback: no earlier deployed release; current stays releases/\$cur\" >&2; exit 1; fi && ln -sfn \"releases/\$prev\" current && echo \"current -> releases/\$prev\""
    exit 0
fi

REPO=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
SHA=$(git -C "$REPO" rev-parse --verify --quiet "${REF}^{commit}") || { echo "unknown ref: $REF" >&2; exit 2; }
REL=$BASE/releases/$SHA

if ((DRY)); then
    echo "DRY: git archive $SHA | ssh $HOST mkdir -p $REL && tar -x -C $REL"
else
    git -C "$REPO" archive --format=tar "$SHA" | ssh -o BatchMode=yes "$HOST" "mkdir -p '$REL' && tar -x -C '$REL'"
fi
remote "test -f $BASE/shared/.env && ln -sfn $BASE/shared/.env $REL/.env"
remote "cd $REL && XDEBUG_MODE=off COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --no-progress --classmap-authoritative"
remote "cd $REL && find src bin -name '*.php' -print0 | xargs -0 -n 1 env XDEBUG_MODE=off php -l > /dev/null"
remote "cd $BASE && touch releases/$SHA/.deployed && ln -sfn releases/$SHA current && echo \"current -> releases/$SHA\""
SWITCHED=1
# Prune: releases without a marker (failed deploys) and good ones beyond the KEEP newest; never this one.
remote "cd $BASE/releases && { { ls -1td */.deployed 2>/dev/null || true; } | cut -d/ -f1 | tail -n +$((KEEP + 1)); for d in */; do [ -e \"\$d.deployed\" ] || echo \"\${d%/}\"; done; } | { grep -vx $SHA || true; } | xargs -r rm -rf --"
