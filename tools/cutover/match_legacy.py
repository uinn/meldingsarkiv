"""Which documents of a trial run are already in the old Altinn 2 archive (docs/cutover.md).

Output is a seed file for bin/seed-archived.php, so the first real run files only what the old script never got.
Each old file stands for one document: a søknad and its corrections share the period, and the old archive has
one file per version. A version left without a file of its own is not in the old archive.

  søknad          the old file name has the same period (yymmdd-yymmdd) and the same person: the same name,
                  or two shared name words (a changed surname or middle name). Failing that, an old PDF with
                  the same period that carries the søknad's national ID (a name changed completely).
  inntektsmelding an old PDF that carries the national ID AND Altinn's submission stamp ("dd.mm.yyyy hh:mm:ss
                  AR...") equal to NAV's innsendtTid. Same person and case is not enough: the old archive
                  holds the institution's own Altinn submissions, NAV's API the ones made in NAV's portal.

Usage (local files only; nothing here talks to a server):
  python3 -I match_legacy.py candidates <trial-state.sqlite3> <share-files.tsv> <nav.json>
      the old PDFs (paths relative to the share) the seed step reads; copy them read-only to <old-pdf-dir>
  python3 -I match_legacy.py seed <trial-state.sqlite3> <share-files.tsv> <share-root> <old-pdf-dir> \\
      <nav.json> <seed.tsv> <report.txt>

share-files.tsv: "<mtime>\\t<size>\\t<path relative to the share>" per file (other lines are ignored).
nav.json: tools/cutover/dump-nav.php. Names stay in the files; stdout gets counts only.
"""
import collections
import datetime
import json
import os
import re
import sqlite3
import subprocess
import sys

SOK = re.compile(r'^(?P<n>.+)_(?P<f>\d{6})-(?P<t>\d{6})_(?P<id>[^_]+)\.pdf$', re.I)
IM = re.compile(r'^(?P<n>.+)_Inntektsmelding_(?P<y>[^_]+)_(?P<d>\d{6})_(?P<id>[^_]+)\.pdf$', re.I)
STAMP = re.compile(r'(\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}:\d{2}) AR\d+')
STAMP_TOLERANCE = 120  # seconds; NAV's time and Altinn's stamp come from different systems
TIMEZONE_SHIFTS = (0, 3600, -3600, 7200, -7200)  # either side may be UTC rather than Norwegian time


def same_name(a, b):
    return a == b or len(set(a.split('_')) & set(b.split('_'))) >= 2


def trial_docs(state_db):
    """(source, doctype, id, status_key, name, period or None) per document the trial run archived."""
    out = []
    con = sqlite3.connect(f'file:{state_db}?mode=ro', uri=True)
    for src, doctype, did, key, path in con.execute(
            'select source_id, doctype, id, status_key, filepath from archived order by source_id, doctype, id'):
        m = (IM if doctype == 'inntektsmelding' else SOK).match(os.path.basename(path))
        if m is None:
            raise SystemExit(f'unexpected file name in the trial run: {src}/{doctype}/{did}')
        period = None if doctype == 'inntektsmelding' else (m['f'], m['t'])
        out.append((src, doctype, did, key, m['n'].lower(), period))
    return out


def share_files(listing):
    """søknad files by period: {(fom, tom): [(name, path)]}, and all inntektsmelding paths."""
    sok, im = collections.defaultdict(list), []
    with open(listing, encoding='utf-8') as f:
        for line in f:
            parts = line.rstrip('\n').split('\t')
            if len(parts) != 3:
                continue
            path = parts[2]
            fn = os.path.basename(path)
            if IM.match(fn):
                im.append(path)
            elif m := SOK.match(fn):
                sok[(m['f'], m['t'])].append((m['n'].lower(), path))
    return sok, im


def altinn_order(path):
    """Old files in the order the old script fetched them (Altinn message id b<number>)."""
    m = re.search(r'_b?(\d+)\.pdf$', path, re.I)
    return (int(m.group(1)) if m else 0, path)


def assign_by_name(docs, share_sok, used):
    """{id: old path} for søknader with a same-period file of the same name, one file per document.
    Exact names first, so a loose (two-word) match cannot take another document's own file."""
    out = {}
    for match in (lambda a, b: a == b, same_name):
        for d in docs:
            if d[5] is None or d[2] in out:
                continue
            files = sorted(share_sok.get(d[5], []), key=lambda np: altinn_order(np[1]))
            p = next((p for n, p in files if p not in used and match(n, d[4])), None)
            if p:
                used.add(p)
                out[d[2]] = p
    return out


def load_nav(nav_path, docs):
    with open(nav_path, encoding='utf-8') as f:
        nav = {(x['source'], x['doctype'], x['id']): x for x in json.load(f)}
    for d in docs:
        if (d[0], d[1], d[2]) not in nav:
            raise SystemExit(f'{d[0]}/{d[1]}/{d[2]} is not in {nav_path}; dump NAV again after the trial run')
    # Oldest first, so an original pairs with the older file and its correction with the newer one.
    docs.sort(key=lambda d: (nav[(d[0], d[1], d[2])]['received'], d[2]))
    return nav


def candidates(docs, share_sok, share_im):
    """Every old PDF the seed may read. docs must be in seed order (load_nav)."""
    named = assign_by_name(docs, share_sok, set())
    out = set(share_im)
    for d in docs:
        if d[5] is not None and d[2] not in named:
            out.update(p for _, p in share_sok.get(d[5], []))
    return sorted(out)


class OldPdfs:
    def __init__(self, root):
        self.root, self.cache = root, {}

    def text(self, path):
        """(text without whitespace, Altinn submission stamps) of an old PDF."""
        if path not in self.cache:
            local = os.path.join(self.root, path)
            if not os.path.isfile(local):
                raise SystemExit('an old PDF the seed needs has no local copy; run "candidates" and copy all of them')
            t = subprocess.run(['pdftotext', '-layout', local, '-'], capture_output=True, text=True, check=True).stdout
            self.cache[path] = (re.sub(r'\s', '', t), [datetime.datetime.strptime(s, '%d.%m.%Y %H:%M:%S')
                                                        for s in STAMP.findall(t)])
        return self.cache[path]


def same_submission(stamps, received):
    if not received:
        return False
    t = datetime.datetime.fromisoformat(received[:19])
    return any(abs((s - t).total_seconds() + shift) <= STAMP_TOLERANCE for s in stamps for shift in TIMEZONE_SHIFTS)


def seed(state_db, listing, share_root, old_dir, nav_path, seed_path, report_path):
    docs = trial_docs(state_db)
    share_sok, share_im = share_files(listing)
    nav = load_nav(nav_path, docs)
    old = OldPdfs(old_dir)

    # Read every candidate first: a missing copy stops the run before anything is written.
    for p in candidates(docs, share_sok, share_im):
        old.text(p)

    used = set()
    named = assign_by_name(docs, share_sok, used)

    rows, counts, unmatched = [], collections.Counter(), []
    for d in docs:
        src, doctype, did, key, _, period = d
        n = nav[(src, doctype, did)]
        fnr = n['fnr']  # empty: never matched on (an empty string is in every PDF)
        if period is not None:
            hit = named.get(did) or next(
                (p for _, p in sorted(share_sok.get(period, []), key=lambda np: altinn_order(np[1]))
                 if fnr and p not in used and fnr in old.text(p)[0]), None)
        else:
            hit = next((p for p in sorted(share_im, key=altinn_order) if fnr and p not in used
                        and fnr in old.text(p)[0] and same_submission(old.text(p)[1], n['received'])), None)
        if hit:
            used.add(hit)
            rows.append((src, doctype, did, key or '', os.path.join(share_root, hit)))
            counts[(src, doctype, 'already in old archive')] += 1
        else:
            counts[(src, doctype, 'not in old archive: will be archived')] += 1
            unmatched.append((src, doctype, did, n['received']))

    summary = [f'{v}\t' + ' / '.join(k) for k, v in sorted(counts.items())]
    os.umask(0o077)  # old paths carry names
    with open(seed_path, 'w', encoding='utf-8') as f:
        f.write('# source_id\tdoctype\tid\tstatus_key\tfilepath (old archive)\n')
        f.writelines('\t'.join(r) + '\n' for r in rows)
    with open(report_path, 'w', encoding='utf-8') as f:
        f.write('\n'.join(summary) + '\n\n# not in the old archive (archived by the first run), by NAV receipt time\n')
        f.writelines('\t'.join(u) + '\n' for u in sorted(unmatched, key=lambda u: u[3]))
    for path in (seed_path, report_path):
        os.chmod(path, 0o600)
    print('\n'.join(summary))
    return 0


def main(argv):
    if len(argv) == 5 and argv[1] == 'candidates':
        docs = trial_docs(argv[2])
        load_nav(argv[4], docs)
        sok, im = share_files(argv[3])
        print('\n'.join(candidates(docs, sok, im)))
        return 0
    if len(argv) == 9 and argv[1] == 'seed':
        return seed(*argv[2:])
    print(__doc__, file=sys.stderr)
    return 2


if __name__ == '__main__':
    sys.exit(main(sys.argv))
