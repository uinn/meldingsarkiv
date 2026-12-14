"""Anonymise a Gravitee API export so it can be published.

Usage: python3 -I docs/gravitee/anonymise.py [--orgnr NNNNNNNNN ...] [--replace OLD=NEW ...] <in.json> <out.json>

- every UUID becomes uuid5(NAMESPACE, original), so the same id maps to the same new id everywhere (also in upper case)
- e-mail addresses become api-eier@institusjon.example
- gateway hosts gw-<name>.intark.uh-it.no become gw-INSTITUSJON.intark.uh-it.no
- each orgnr given with --orgnr (repeatable, or comma separated) becomes 999999999
- each --replace OLD=NEW is a plain text replacement (for names the other rules cannot know)
- IPv4 addresses and ranges (also inside longer text) become addresses in the documentation ranges (RFC 5737),
  at most /24; IPv6 becomes 2001:db8::/32 addresses, at least /32
- keys for time stamps, owners and members are dropped; the export date is set to a fixed value
- private keys and other secrets become SETT_INN (also values next to a credential header name or marked encryptable);
  a URL under a credential-like key is kept only if the key names an endpoint (...Url, ...Uri, ...Endpoint) and the
  URL has no userinfo, query, fragment or token-like part; a credential header's value is never kept as a URL;
  a JWT key id that is not a UUID becomes maskinporten-kid
- in a Maskinporten API, every plan except those named NAV... is renamed "Eksisterende plan N" and loses its
  description; IP filter steps get the description "IP-filter"; the API description becomes "Maskinporten Token API"

The output is deterministic. The script exits non-zero if the output still holds a UUID or e-mail address from the input.
"""
import argparse
import ipaddress
import json
import re
import sys
import uuid

NAMESPACE = uuid.UUID("5b0f3a52-8e41-4c7d-9a36-2d1f6c0e7b94")  # fixed, so reruns give the same ids
PLACEHOLDER = "SETT_INN"
EXAMPLE_EMAIL = "api-eier@institusjon.example"
EXAMPLE_ORGNR = "999999999"
DROP_KEYS = {"created_at", "updated_at", "deployed_at", "published_at", "lastModificationDate",
             "createdAt", "updatedAt", "deployedAt", "publishedAt",
             "owner", "members", "primaryOwner", "metadata"}
EXPORT_DATE = "1970-01-01T00:00:00Z"
CREDENTIAL_NAME = re.compile(r"(authorization|api-?key|cookie|token|secret|password)", re.I)
SCHEME = re.compile(r"(Bearer|Basic)\s+")
URL_WITH_SECRET = re.compile(r"^https?://[^/?#]*@|[?&;][^=&]*(token|key|secret|pass|pwd|sig|auth|credential)[^=&]*=", re.I)
ENDPOINT_KEY = re.compile(r"(url|uri|endpoints?)$", re.I)
CLEAN_URL = re.compile(r"https?://[^\s/?#@]+(?:/[^\s?#@]*)?")  # no userinfo, query or fragment
TOKENISH_RE = re.compile(r"(?<![A-Za-z0-9_-])(?=[A-Za-z0-9_-]*\d)(?=[A-Za-z0-9_-]*[A-Za-z])[A-Za-z0-9_-]{16,}"
                         r"(?![A-Za-z0-9_-])|eyJ[A-Za-z0-9_-]{5,}\.")  # a path segment that looks like a key or a JWT
DATA_URI = re.compile(r"data:image/[a-z+.-]+;base64,[A-Za-z0-9+/=]+")
SECRET_KEY = re.compile(r"(api[-_]?key|token|secret|password|passphrase|private[-_]?key|authorization|keystore|truststore|credential)", re.I)
SECRET_PROPERTY = re.compile(r"(token|secret|password|passphrase|private_?key)", re.I)
UUID_RE = re.compile(r"[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}")
EMAIL_RE = re.compile(r"[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}")
HOST_RE = re.compile(r"gw-[A-Za-z0-9-]+\.intark\.uh-it\.no")
IPV4_RE = re.compile(r"(?<![\d.])(\d{1,3}(?:\.\d{1,3}){3})(?:/(\d{1,2}))?(?![\d.])")
IPV6_RE = re.compile(r"(?<![0-9A-Za-z:])((?:[0-9A-Fa-f]{0,4}:){2,7}[0-9A-Fa-f]{0,4})(?:/(\d{1,3}))?(?![0-9A-Za-z:])")
DOC_NETS = ["192.0.2", "198.51.100", "203.0.113"]
DOC_V4 = [ipaddress.ip_network(n + ".0/24") for n in DOC_NETS]
DOC_V6 = ipaddress.ip_network("2001:db8::/32")
BEARER_RE = re.compile(r"Bearer\s+(?!\{|SETT_INN)(?=\S*\d)\S{6,}")
OPAQUE_RE = re.compile(r"(?<![A-Za-z0-9+/_-])[A-Za-z0-9+/_-]{32,}={0,2}(?![A-Za-z0-9+/_-])")
JWT_RE = re.compile(r"eyJ[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}(?:\.[A-Za-z0-9_-]*)?")
PLAN_PREFIX = "Eksisterende plan "


def is_expression(v):
    """True if v is only Gravitee expressions ({#...} or {(...)}), balanced, optionally after Bearer/Basic."""
    m = SCHEME.match(v)
    i = m.end() if m else 0
    if i >= len(v):
        return False
    while i < len(v):
        if v[i:i + 2] not in ("{#", "{("):
            return False
        depth = 0
        while i < len(v):
            depth += (v[i] == "{") - (v[i] == "}")
            i += 1
            if depth == 0:
                break
        if depth != 0:
            return False
    return True


def is_endpoint_url(key, v):
    """A URL kept under a credential-like key: the key names an endpoint (…Url, …Uri, …Endpoint, …Endpoints) and the
    URL has no userinfo, query or fragment, and nothing in it looks like a token. Anything else is redacted."""
    if not (isinstance(key, str) and isinstance(v, str) and ENDPOINT_KEY.search(key)):
        return False
    if CLEAN_URL.fullmatch(v) is None or URL_WITH_SECRET.search(v) is not None:
        return False
    return not (opaque_runs(v) or BEARER_RE.search(v) or TOKENISH_RE.search(v))


def parse_v6(text):
    if text in ("::", ""):
        return None
    try:
        return ipaddress.IPv6Address(text)
    except ValueError:
        return None


def stray_ips(text):
    """IPv4/IPv6 addresses in text that are not in the documentation ranges."""
    out = []
    for m in IPV4_RE.finditer(text):
        try:
            a = ipaddress.IPv4Address(m.group(1))
        except ValueError:
            continue
        if not any(a in n for n in DOC_V4):
            out.append(m.group(0))
    for m in IPV6_RE.finditer(text):
        a = parse_v6(m.group(1))
        if a is not None and a not in DOC_V6:
            out.append(m.group(0))
    return out


def opaque_runs(text):
    """JWTs and long base64/hex-like runs that are not UUIDs (a key or token left behind).

    A run needs a digit and both letter cases (base64 key) or a digit and 32+ hex characters; plain words, paths and
    URLs are lower case or have no digits.
    """
    out = [m.group(0) for m in JWT_RE.finditer(text)]
    for m in OPAQUE_RE.finditer(text):
        r = m.group(0)
        if UUID_RE.fullmatch(r):
            continue
        if re.search(r"\d", r) and ((re.search(r"[a-z]", r) and re.search(r"[A-Z]", r)) or re.fullmatch(r"[0-9a-fA-F]{32,}", r)):
            out.append(r)
    return out


class Anonymiser:
    def __init__(self, orgnrs, replacements):
        self.orgnrs = orgnrs
        self.replacements = replacements
        self.input_uuids = set()
        self.input_emails = set()
        self.ips = {}
        self.ips6 = {}
        self.redacted = set()
        self.plan_names = {}
        self.plans = set()

    def uuid(self, m):
        original = m.group(0).lower()
        self.input_uuids.add(original)
        return str(uuid.uuid5(NAMESPACE, original))

    def ip(self, m):
        addr = m.group(1)
        if addr not in self.ips:
            n = len(self.ips)
            self.ips[addr] = DOC_NETS[(n // 250) % len(DOC_NETS)] + "." + str(n % 250 + 1)
        return self.ips[addr] + ("/" + str(max(24, int(m.group(2)))) if m.group(2) else "")

    def ip6(self, m):
        addr = parse_v6(m.group(1))
        if addr is None:
            return m.group(0)
        if addr not in self.ips6:
            self.ips6[addr] = "2001:db8::" + format(len(self.ips6) + 1, "x")
        return self.ips6[addr] + ("/" + str(max(32, int(m.group(2)))) if m.group(2) else "")

    def text(self, s):
        if "PRIVATE KEY" in s or s.startswith("-----BEGIN"):
            return PLACEHOLDER
        if DATA_URI.fullmatch(s):
            return s
        s = UUID_RE.sub(self.uuid, s)
        for e in EMAIL_RE.findall(s):
            self.input_emails.add(e.lower())
        s = EMAIL_RE.sub(EXAMPLE_EMAIL, s)
        s = HOST_RE.sub("gw-INSTITUSJON.intark.uh-it.no", s)
        s = IPV4_RE.sub(self.ip, s)
        s = IPV6_RE.sub(self.ip6, s)
        for old, new in self.replacements:
            s = s.replace(old, new)
        for old, new in self.plan_names.items():
            if s == old:
                s = new
            elif s.startswith(old + "|"):  # a cache key built from the plan name
                s = new + s[len(old):]
        for n in self.orgnrs:
            s = re.sub(r"(?<!\d)" + re.escape(n) + r"(?!\d)", EXAMPLE_ORGNR, s)
        return s

    def find_plans(self, data):
        """In a Maskinporten API, plan names (except NAV...) and descriptions say which others use the gateway."""
        api = data.get("api") if isinstance(data.get("api"), dict) else data
        if "askinporten" not in str(api.get("name", "")):
            return
        n = 0
        for plan in api.get("plans") or data.get("plans") or []:
            name = plan.get("name") if isinstance(plan, dict) else None
            if isinstance(name, str) and name and not name.startswith("NAV"):
                n += 1
                self.plan_names[name] = PLAN_PREFIX + str(n)
                self.plans.add(id(plan))
        self.api = api

    def redact(self, v):
        if isinstance(v, str) and len(v) >= 8 and v != PLACEHOLDER:
            self.redacted.add(v)
        return PLACEHOLDER if v not in (None, "") else v

    def walk(self, o, parent=None):
        if isinstance(o, dict):
            out = {}
            name = o.get("name") if isinstance(o.get("name"), str) else ""
            prop_key = o.get("key") if isinstance(o.get("key"), str) else ""
            flagged = o.get("encrypted") is True or o.get("encryptable") is True or CREDENTIAL_NAME.search(name) is not None
            secret_property = SECRET_PROPERTY.search(prop_key) is not None or flagged
            for k, v in o.items():
                if k in DROP_KEYS:
                    continue
                nk = self.text(k) if isinstance(k, str) else k
                if SECRET_KEY.search(k) and isinstance(v, (dict, list)) and v:
                    out[nk] = PLACEHOLDER  # a keystore, credentials or secrets object goes as a whole
                elif (SECRET_KEY.search(k) and isinstance(v, str) and not is_endpoint_url(k, v)) or (k == "content" and "keyResolver" in o):
                    out[nk] = self.redact(v)
                elif k == "value" and secret_property and not (isinstance(v, str) and (
                        is_expression(v) or (not flagged and is_endpoint_url(prop_key, v)))):
                    out[nk] = self.redact(v)
                elif k == "kid" and isinstance(v, str) and not UUID_RE.fullmatch(v):
                    out[nk] = "maskinporten-kid"
                elif parent == "export" and k == "date":
                    out[nk] = EXPORT_DATE
                elif k == "description" and id(o) in self.plans:
                    out[nk] = ""
                elif k == "description" and (o.get("policy") == "ip-filtering" or o.get("name") == "IPFiltering"):
                    out[nk] = "IP-filter"
                elif k == "description" and o is getattr(self, "api", None):
                    out[nk] = "Maskinporten Token API"
                else:
                    out[nk] = self.walk(v, k)
            return out
        if isinstance(o, list):
            return [self.walk(v, parent) for v in o]
        if isinstance(o, str):
            return self.text(o)
        return o


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("src")
    ap.add_argument("dst")
    ap.add_argument("--orgnr", action="append", default=[], help="orgnr to replace with 999999999 (repeatable, or comma separated)")
    ap.add_argument("--replace", action="append", default=[], metavar="OLD=NEW", help="plain text replacement (repeatable)")
    a = ap.parse_args()
    orgnrs = [n.strip() for v in a.orgnr for n in v.split(",") if n.strip()]
    for n in orgnrs:
        if not re.fullmatch(r"\d{9}", n):
            ap.error("--orgnr must be 9 digits: " + n)
    reps = []
    for r in a.replace:
        if "=" not in r:
            ap.error("--replace needs OLD=NEW: " + r)
        reps.append(tuple(r.split("=", 1)))

    with open(a.src, encoding="utf-8") as fh:
        data = json.load(fh)
    an = Anonymiser(orgnrs, reps)
    if isinstance(data, dict):
        an.find_plans(data)
    text = json.dumps(an.walk(data), ensure_ascii=False, indent=2) + "\n"

    leaked = [u for u in an.input_uuids if u in text.lower()]
    leaked += [e for e in an.input_emails if e in text.lower() and e != EXAMPLE_EMAIL]
    leaked += [n for n in orgnrs if re.search(r"(?<!\d)" + n + r"(?!\d)", text)]
    leaked += stray_ips(text)
    leaked += BEARER_RE.findall(text) and ["Bearer token"]
    leaked += opaque_runs(DATA_URI.sub("data-uri", text))
    for v in an.redacted:
        if json.dumps(v, ensure_ascii=False)[1:-1] in text:
            leaked.append("a redacted secret (" + str(len(v)) + " characters)")
    if leaked:
        sys.exit("Output still holds values from the input: " + ", ".join(sorted(set(leaked))))
    with open(a.dst, "w", encoding="utf-8") as fh:
        fh.write(text)


if __name__ == "__main__":
    main()
