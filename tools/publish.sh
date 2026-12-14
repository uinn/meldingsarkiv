#!/usr/bin/env bash
# Publishes one release tag of this repo to the public repo's `main` branch as a single commit
# "Release <tag>", after a leak scan. History is not published: each release is a copy of the tag's tree.
#
#   tools/publish.sh --tag <tag> --public <public-checkout> --denylist <file> [--init] [--push]
#
#   --tag       release tag in this repo (the repo holding this script)
#   --public    top of a clean checkout of the public repo (origin = the public repo)
#   --denylist  fixed strings, one per line (# comments and blank lines ignored), matched case-insensitively;
#               leading and trailing spaces are part of the entry; kept outside this repo
#   --init      first release: create `main` as an orphan branch (refused if `main` exists)
#   --push      push `main` and the tag to origin; without it the commit and tag stay local
#
# The scan covers every file of the tag (binary files read as text), the file names and symlink targets,
# the commit message, the tag message and the author/committer identity of the public checkout (which
# must be set explicitly there). It looks for denylist strings, 11-digit numbers not listed in
# tools/fnr-allowlist.txt of the tag, and secrets (gitleaks, if installed). Decoded copies are scanned
# too: UTF-16 files and UTF-16 strings inside binary files, and base64 runs of 100+ characters.
# Compressed content (zip, gzip, PDF streams, PNG data) is NOT decoded. Any hit: exit 1, nothing committed.
#
# If anything fails after the scan, the public checkout is put back as it was (branch, files, no new
# `main` or tag). A failed --push keeps the finished local commit and tag, so the push can be retried.
# Other branches of the public repo (`altinn2`) are never touched; nothing is ever force-pushed.
#
# Exit: 0 ok, 1 leak found, 2 usage, state or other error.
set -euo pipefail

usage_lines='5,13'
deliberate=0  # set right before an intended exit; any other non-zero exit is reported and becomes 2
modifying=0   # 1 while the public checkout is being changed: a failure then restores it
tmp=''

die() {
    echo "publish: $*" >&2
    deliberate=1
    exit 2
}
usage() {
    sed -n "${usage_lines}p" "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//' >&2
    die "${1:-usage error}"
}

# Puts the public checkout back to the state found at the start.
restore() {
    trap - ERR
    local g=(git -C "$pub")
    if ((tag_created)); then "${g[@]}" tag -d "$tag" > /dev/null 2>&1 || true; fi
    if [[ -n $old_main ]]; then "${g[@]}" update-ref refs/heads/main "$old_main" 2> /dev/null || true; fi
    "${g[@]}" checkout -q -f "$orig" -- 2> /dev/null || "${g[@]}" checkout -q -f "$orig" 2> /dev/null || true
    "${g[@]}" reset -q --hard 2> /dev/null || true
    "${g[@]}" clean -q -f -d -x 2> /dev/null || true
    if [[ -z $old_main && $orig != main ]]; then "${g[@]}" branch -q -D main 2> /dev/null || true; fi
    if [[ -z $("${g[@]}" status --porcelain --ignored --untracked-files=all 2> /dev/null) ]]; then
        echo "publish: public checkout restored to $orig" >&2
    else
        echo "publish: could not fully restore $pub; check it with git status before the next run" >&2
    fi
}

on_exit() {
    local rc=$?
    trap - ERR
    if ((rc != 0 && !deliberate)); then
        echo "publish: unexpected failure (exit $rc)" >&2
        rc=2
    fi
    if ((rc != 0 && modifying)); then restore; fi
    [[ -z $tmp ]] || rm -rf "$tmp"
    exit "$rc"
}
trap on_exit EXIT
trap 'echo "publish: failed at line $LINENO: $BASH_COMMAND" >&2' ERR
trap 'echo "publish: interrupted" >&2; exit 130' INT TERM

tag='' pub='' denylist='' init=0 push=0
while (($#)); do
    case $1 in
        --tag | --public | --denylist)
            (($# >= 2)) || usage "$1 needs a value"
            case $1 in --tag) tag=$2 ;; --public) pub=$2 ;; --denylist) denylist=$2 ;; esac
            shift 2
            ;;
        --init) init=1; shift ;;
        --push) push=1; shift ;;
        -h | --help) usage 'usage' ;;
        *) usage "unknown option: $1" ;;
    esac
done
[[ -n $tag || -n $pub || -n $denylist ]] || usage 'usage'
[[ -n $tag ]] || usage '--tag is required'
[[ -n $pub ]] || usage '--public is required'
[[ -n $denylist ]] || usage '--denylist is required'

repo=$(git -C "$(dirname "${BASH_SOURCE[0]}")" rev-parse --show-toplevel)
tmp=$(mktemp -d)

# ---- state checks (nothing is changed before all checks and the scan have passed)

[[ -f $denylist && -r $denylist ]] || die "denylist not found or not readable: $denylist"
# Spaces around an entry are part of it (" CAT" finds the word, not "concatenate"); only CR is stripped.
sed -e 's/\r$//' "$denylist" | grep -v -e '^[[:space:]]*#' -e '^[[:space:]]*$' > "$tmp/deny" || true
[[ -s $tmp/deny ]] || die "denylist $denylist has no entries"

commit=$(git -C "$repo" rev-parse -q --verify "refs/tags/$tag^{commit}") || die "tag not found in $repo: $tag"

[[ -d $pub ]] || die "--public is not a git checkout: $pub"
pub=$(cd "$pub" && pwd -P)
top=$(git -C "$pub" rev-parse --show-toplevel 2> /dev/null) || die "--public is not a git checkout: $pub"
[[ $top == "$pub" ]] || die "--public must be the top of a checkout: $pub (top is $top)"
[[ $pub != "$(cd "$repo" && pwd -P)" ]] || die "--public is this repo; give a checkout of the public repo"
! git -C "$pub" cat-file -e "$commit^{commit}" 2> /dev/null \
    || die "$pub holds commit $commit of this repo; the public repo must never contain internal history"
[[ -z $(git -C "$pub" status --porcelain --ignored --untracked-files=all) ]] \
    || die "public checkout is not clean (modified, untracked or ignored files): $pub"
git -C "$pub" rev-parse -q --verify HEAD > /dev/null || die "public checkout has no commit checked out: $pub"
orig=$(git -C "$pub" symbolic-ref -q --short HEAD) || orig=$(git -C "$pub" rev-parse HEAD)
! git -C "$pub" rev-parse -q --verify "refs/tags/$tag" > /dev/null || die "tag $tag already exists in $pub"

has() { git -C "$pub" rev-parse -q --verify "$1" > /dev/null; }
old_main=''
if ((init)); then
    if has refs/heads/main || has refs/remotes/origin/main; then
        die "main already exists in $pub (local or origin/main); --init is only for the first release"
    fi
else
    has refs/heads/main || has refs/remotes/origin/main || die "no main in $pub; use --init for the first release"
    if has refs/heads/main; then
        old_main=$(git -C "$pub" rev-parse refs/heads/main)
        if has refs/remotes/origin/main; then
            git -C "$pub" merge-base --is-ancestor refs/remotes/origin/main refs/heads/main \
                || die "main in $pub is behind origin/main; pull first"
        fi
    fi
    elsewhere=$(git -C "$pub" worktree list --porcelain | awk -v pub="$pub" '
        /^worktree / { wt = substr($0, 10) }
        $0 == "branch refs/heads/main" && wt != pub { print wt }')
    [[ -z $elsewhere ]] || die "main is checked out in another worktree ($elsewhere); free it first"
fi

# The identity goes into the public commit and tag: it must be set (no hostname-derived fallback).
ident() { git -C "$pub" -c user.useConfigOnly=true var "$1" 2> /dev/null; }
if ! author=$(ident GIT_AUTHOR_IDENT) || ! committer=$(ident GIT_COMMITTER_IDENT); then
    die "no git identity in $pub; set user.name and user.email there (git -C $pub config user.email ...)"
fi

# ---- snapshot and messages

mkdir "$tmp/tree" "$tmp/meta" "$tmp/decoded"
git -C "$repo" archive --format=tar "refs/tags/$tag" | tar -x -C "$tmp/tree"
files=$(find "$tmp/tree" -type f -o -type l | wc -l)

printf 'Release %s\n' "$tag" > "$tmp/meta/commit message"
annotated=0
if [[ $(git -C "$repo" cat-file -t "refs/tags/$tag") == tag ]]; then
    annotated=1
    git -C "$repo" for-each-ref --format='%(contents:subject)%0a%0a%(contents:body)' "refs/tags/$tag" \
        | sed -e :a -e '/^\n*$/{$d;N;ba' -e '}' > "$tmp/meta/tag message"
fi
# File names and symlink targets are published too.
(cd "$tmp/tree" && find . -mindepth 1 \( -type l -printf '%P -> %l\n' -o -printf '%P\n' \)) > "$tmp/meta/file names"
# Author, committer and tagger (= committer) of the public commit and tag, without the timestamp.
printf '%s\n%s\n' "$author" "$committer" | sed -E 's/ [0-9]+ [-+][0-9]{4}$//' > "$tmp/meta/identity"

# Decoded copies. UTF-16 with a BOM: iconv. ASCII text as UTF-16 without a BOM, also inside binary files
# (font name tables): NUL bytes removed. Base64 runs of 100+ characters (also URL-safe): decoded, errors
# ignored.
while IFS= read -r -d '' f; do
    out="$tmp/decoded/${f#"$tmp/tree/"}.utf-16"
    bom=$(head -c 2 "$f" | od -An -tx1 | tr -d ' \n')
    if [[ $bom == fffe || $bom == feff ]]; then
        mkdir -p "$(dirname "$out")"
        iconv -f UTF-16 -t UTF-8 "$f" > "$out" 2> /dev/null || tr -d '\000' < "$f" > "$out"
    elif LC_ALL=C grep -q -a -P '(?:[\x20-\x7e]\x00){8}|(?:\x00[\x20-\x7e]){8}' "$f"; then
        mkdir -p "$(dirname "$out")"
        tr -d '\000' < "$f" > "$out"
    fi
done < <(find "$tmp/tree" -type f -print0)
n=0
while IFS= read -r -d '' f && IFS= read -r run; do
    n=$((n + 1))
    rel=${f#tree/}
    out="$tmp/decoded/$rel.base64-$n"
    mkdir -p "$(dirname "$out")"
    pad=$(((4 - ${#run} % 4) % 4))
    { printf '%s' "$run" | tr '_-' '/+' && printf '%.*s' "$pad" '==='; } | base64 -d > "$out" 2> /dev/null || true
done < <(cd "$tmp" && { LC_ALL=C grep -r -a -o -Z -E '[A-Za-z0-9+/_-]{100,}' -- tree meta || true; })

# ---- leak scan

hits="$tmp/hits"
: > "$hits"
where() { sed -E -e 's#^tree/##' -e 's#^meta/([^:]+)#(\1)#' -e 's#^decoded/([^:]+)\.(utf-16|base64-[0-9]+):#\1 (decoded \2):#'; }

# Denylist: fixed strings, case-insensitive, every byte of every file (-a: binary files are read as text).
rc=0
(cd "$tmp" && LC_ALL=C grep -r -a -i -n -o -F -f deny -- tree meta decoded) > "$tmp/deny-hits" || rc=$?
((rc <= 1)) || die "denylist grep failed ($rc)"
where < "$tmp/deny-hits" | sed 's/^/denylist: /' >> "$hits"

# 11-digit numbers (national-ID shaped) that stand alone, i.e. maximal runs of exactly 11 digits.
allow="$tmp/allow"
: > "$allow"
if [[ -f $tmp/tree/tools/fnr-allowlist.txt ]]; then
    sed -e 's/\r$//' -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//' "$tmp/tree/tools/fnr-allowlist.txt" \
        | grep -v -e '^#' -e '^$' > "$allow" || true
    bad=$(grep -v -x -E '[0-9]{11}' "$allow" | head -1 || true)
    [[ -z $bad ]] || die "tools/fnr-allowlist.txt: not an 11-digit number: $bad"
fi
rc=0
(cd "$tmp" && LC_ALL=C grep -r -a -n -o -E '[0-9]{11,}' -- tree meta decoded) > "$tmp/digit-runs" || rc=$?
((rc <= 1)) || die "11-digit grep failed ($rc)"
awk -F: -v allow="$allow" '
    BEGIN { while ((getline l < allow) > 0) ok[l] = 1 }
    length($NF) == 11 && !($NF in ok)
' "$tmp/digit-runs" | where | sed 's/^/11-digit number not in tools\/fnr-allowlist.txt: /' >> "$hits"

# gitleaks (secrets). A finding or a gitleaks error stops the publish. Its config and ignore file come
# from the snapshot, never from the working tree.
if command -v gitleaks > /dev/null 2>&1; then
    cfg=()
    [[ -f $tmp/tree/.gitleaks.toml ]] && cfg=(--config "$tmp/tree/.gitleaks.toml")
    for d in tree meta decoded; do
        if ! (cd "$tmp" && gitleaks dir --no-banner --redact -v --exit-code 1 -l warn "${cfg[@]}" \
            -i "$tmp/tree" "$d"); then
            echo "gitleaks: findings (or an error) in the $d scan input, see above" >> "$hits"
        fi
    done
    gitleaks_state='gitleaks ok'
else
    echo "publish: WARNING: gitleaks not installed; secret scan skipped (denylist and 11-digit scans ran)" >&2
    gitleaks_state='gitleaks skipped'
fi

if [[ -s $hits ]]; then
    sed 's/^/publish: LEAK: /' "$hits" >&2
    echo "publish: leak scan found $(wc -l < "$hits") hit(s) in $tag; nothing committed" >&2
    deliberate=1
    exit 1
fi
decoded=$(find "$tmp/decoded" -type f | wc -l)
echo "publish: scanned $files files of $tag ($decoded decoded copies) and the messages and identity:" \
    "denylist ($(wc -l < "$tmp/deny") entries) ok, 11-digit ok, $gitleaks_state"

# ---- commit to main in the public checkout (restored on any failure until the tag exists)

tag_created=0
modifying=1
if ((init)); then
    git -C "$pub" checkout -q --orphan main
else
    git -C "$pub" checkout -q main
fi
find "$pub" -mindepth 1 -maxdepth 1 ! -name .git -exec rm -rf -- {} +
cp -a "$tmp/tree/." "$pub/"
git -C "$pub" add -A -f .

# The commit should hold exactly the tag's tree; export-ignore or line-ending normalisation would differ.
if [[ $(git -C "$pub" write-tree) != "$(git -C "$repo" rev-parse "refs/tags/$tag^{tree}")" ]]; then
    echo "publish: WARNING: the commit's tree differs from the tag's tree (export-ignore or line endings?):" >&2
    diff <(git -C "$repo" ls-tree -r "refs/tags/$tag^{tree}" | awk -F'\t' '{split($1, a, " "); print a[1], a[3] "\t" $2}') \
        <(git -C "$pub" ls-files -s | awk -F'\t' '{split($1, a, " "); print a[1], a[2] "\t" $2}') >&2 || true
fi

g=(git -C "$pub" -c user.useConfigOnly=true)
"${g[@]}" commit -q -F "$tmp/meta/commit message" || die "commit failed in $pub"
if ((annotated)); then
    "${g[@]}" tag -a -F "$tmp/meta/tag message" "$tag" || die "tagging failed in $pub"
else
    "${g[@]}" tag "$tag" || die "tagging failed in $pub"
fi
tag_created=1
modifying=0
sha=$(git -C "$pub" rev-parse --short HEAD)
echo "publish: committed $sha \"Release $tag\" on main in $pub ($files files), tagged $tag"

refs=(refs/heads/main:refs/heads/main "refs/tags/$tag:refs/tags/$tag")
if ((push)); then
    git -C "$pub" push origin "${refs[@]}" \
        || die "push failed; commit and tag stay local in $pub. Retry: git -C $pub push origin ${refs[*]}"
    echo "publish: pushed main and $tag to $(git -C "$pub" remote get-url origin)"
else
    echo "publish: not pushed. To publish: git -C $pub push origin ${refs[*]}"
fi
