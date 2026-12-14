#!/usr/bin/env bash
# run-archiver.sh — the nightly job (deploy/cron.d/inntektsmelding, docs/oppsett.md, avsnitt 10).
#
#   run-archiver.sh [--allow-empty-state]
#
# Exit: 0 ok, 1 archiver failure, 3 share not mounted, 4 already running (or lock unusable),
# 5 state DB unreadable or empty, 6 configuration error (.env cannot be parsed, or a setting is missing, stale
# or invalid; the message names it).
# Prints nothing on a normal night; warnings and errors go to stdout, which cron mails. Everything, including
# a start and end line per run, goes to var/log/run.log. The state DB is backed up after every run, also a
# failed one (it records the pages that did finish).
# Settings (environment; the cron file sets them): ARCHIVER_SHARE (required: the mounted archive share),
# ARCHIVER_SHARE_FSTYPE (filesystem type of that mount, default cifs). ARCHIVER_BASE is for tests only.

set -uo pipefail

BASE=${ARCHIVER_BASE:-/opt/inntektsmelding}
SHARE=${ARCHIVER_SHARE:-}
FSTYPE=${ARCHIVER_SHARE_FSTYPE:-cifs}
APP=$BASE/current
LOG=$BASE/var/log/run.log
LOCK=$BASE/var/run.lock   # in var/ (0700): only root can create or replace it
ALLOW_EMPTY=0
[[ ${1:-} == --allow-empty-state ]] && ALLOW_EMPTY=1
export XDEBUG_MODE=off

mkdir -p -m 0700 "$BASE/var/log"
stamp() { while IFS= read -r line; do printf '%s %s\n' "$(date '+%F %T')" "$line"; done; }
logonly() { echo "$*" | stamp >> "$LOG"; }
fail() { local code=$1; shift; printf '%s\n' "$@" | stamp | tee -a "$LOG" | cut -d' ' -f3-; exit "$code"; }

[[ -n $SHARE ]] || fail 3 "[ERROR] ARCHIVER_SHARE is not set; nothing archived"

# The share may be a systemd automount: touch it, then require the real mount of type $FSTYPE (an autofs
# point always looks mounted). Without it the app would create <year> folders on the local disk.
ls "$SHARE" > /dev/null 2>&1
findmnt -n -t "$FSTYPE" -M "$SHARE" > /dev/null 2>&1 \
    || fail 3 "[ERROR] $SHARE is not mounted ($FSTYPE); nothing archived"

exec 9>> "$LOCK" || fail 4 "[ERROR] cannot open the lock file $LOCK; nothing archived"
flock -n 9 || fail 4 "[WARN] archiver already running (lock $LOCK); this run skipped"

# state-count.php exits 2 on a configuration error (.env unreadable, a setting missing, stale or invalid) and 1
# when the state DB cannot be read; either way its message is passed on.
count=$(php "$APP/bin/state-count.php" 2>&1)
rc=$?
if [[ $rc -eq 2 ]]; then
    fail 6 "[ERROR] configuration error; nothing archived" "$count"
fi
[[ $rc -eq 0 && $count =~ ^[0-9]+$ ]] || fail 5 "[ERROR] cannot read the state DB; nothing archived" "$count"
if [[ $count == 0 && $ALLOW_EMPTY == 0 ]]; then
    fail 5 "[ERROR] the state DB is empty: a run would archive everything since ARCHIVE_FROM again (duplicates)." \
        "        Restore the newest copy from $BASE/var/backup (docs/oppsett.md, avsnitt 10)." \
        "        Do not use --allow-empty-state on an archive that already has files; it is for a brand-new install only."
fi

logonly "start (state: $count archived)"
php "$APP/bin/run.php" 2>&1 | stamp | tee -a "$LOG"
rc=${PIPESTATUS[0]}
php "$APP/bin/backup-state.php" 2>&1 | stamp | tee -a "$LOG"
logonly "end rc=$rc"

exit "$rc"
