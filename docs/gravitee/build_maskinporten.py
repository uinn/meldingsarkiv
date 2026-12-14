"""Build an update of the Gravitee API /maskinporten (prod) or /test/maskinporten from an export of it.

Usage: python3 -I docs/gravitee/build_maskinporten.py <maskinporten-export.json> <out.json>
           [--client-id <maskinporten client id>] [--systembruker-orgnr <orgnr>] [--id-seed <text>]

--client-id and --systembruker-orgnr are required for a prod export (the NAV plan needs them) and ignored for test.
--id-seed changes the seed of the ids this script makes up (the NAV plan and the flows); keep one value per
installation, so a rebuild gives the same ids.

The update keeps the API's id, crossId, name, version, description, context path, pages and the existing plans' ids,
so subscriptions and API keys survive "Import -> update". It keeps the Maskinporten client and private key (Generate
JWT is copied unchanged apart from the issuer and one extra claim) and fixes F1-F9 (docs/gravitee/README.md).
The environment comes from the export's audience. In prod it adds the plan "NAV inntektsmelding plan", which sets the
client id and the Altinn systembruker claim; test (test.maskinporten.no) gets no NAV plan, as there is no systembruker
in tt02.

If the export holds a real private key, the output must be written outside any git checkout; it is created
readable by the owner only. With a sanitized fixture (key "SETT_INN") the output is a committed template.
"""
import argparse
import copy
import json
import os
import re
import sys
import uuid

ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
ap.add_argument("export")
ap.add_argument("out")
ap.add_argument("--client-id", help="Maskinporten client id bound to the Altinn system (a UUID)")
ap.add_argument("--systembruker-orgnr", help="orgnr of the organisation that owns the systembruker (9 digits)")
ap.add_argument("--id-seed", default="maskinporten-prod-")
args = ap.parse_args()
src_path, dst = args.export, args.out

NAV_CLIENT_ID = args.client_id
SYSTEMBRUKER_ORGNR = args.systembruker_orgnr
ID_SEED = args.id_seed
NAV_SCOPES = ["nav:helseytelser/sykepenger", "nav:inntektsmelding/foreldrepenger", "nav:inntektsmelding/sif"]
TTL = 90  # Maskinporten tokens live 120 s; a cached token has at least 30 s left.
PLACEHOLDER = "SETT_INN"


def in_git_checkout(path):
    # Walk up the resolved folder looking for .git (file or dir), so worktrees and symlinks are caught too.
    d = os.path.dirname(os.path.abspath(path))
    while not os.path.isdir(d):
        d = os.path.dirname(d)
    d = os.path.realpath(d)
    while True:
        if os.path.exists(os.path.join(d, ".git")):
            return True
        if os.path.dirname(d) == d:
            return False
        d = os.path.dirname(d)


def uid(name):
    # Derived from the seed, so a rebuild gives the NAV plan and the flows the same ids.
    return str(uuid.uuid5(uuid.NAMESPACE_URL, ID_SEED + name))


def step(name, policy, configuration, description=""):
    return {"name": name, "description": description, "enabled": True, "policy": policy, "configuration": configuration}


def validate(name, expr, message, description):
    rule = {"input": expr, "isRequired": True, "constraint": {"type": "PATTERN", "parameters": ["^true$"], "message": message}}
    return step(name, "policy-request-validation", {"scope": "REQUEST", "status": "400", "rules": [rule]}, description)


def one(header, extra=""):
    h = "#request.headers['" + header + "']"
    return h + " != null && " + h + ".size() == 1" + extra


def flow(name, pre):
    return {
        "id": uid("flow-" + name),
        "name": name,
        "path-operator": {"path": "/", "operator": "STARTS_WITH"},
        "condition": "",
        "consumers": [],
        "methods": [],
        "pre": pre,
        "post": [],
        "enabled": True,
    }


def cache(label, methods, base=None):
    """Cache-key step + Cache step for one plan.

    cache 3.0.0 computes its key when Maskinporten is called, after the API flow has removed iss and scope,
    so the key is captured here, before that, in the attribute mpCacheKey (F4). The plan name keeps plans apart.
    """
    key = step("Cache-nøkkel", "policy-assign-attributes", {"scope": "REQUEST", "attributes": [
        {"name": "mpCacheKey", "value": label + "|{#request.headers['iss']}|{#request.headers['scope']}"}]},
        "Plan, klient-ID og scope; regnes ut før headerne fjernes")
    conf = dict(base or {})
    conf.update({
        "cacheName": "token-cache",
        "key": "{#context.attributes['mpCacheKey']}",
        "timeToLiveSeconds": TTL,  # F5
        "methods": methods,  # F6
        "scope": "APPLICATION",
    })
    return [key, step("Cache", "cache", conf, "Token per applikasjon, plan, klient-ID og scope")]


src = json.load(open(src_path, encoding="utf-8"))
api = copy.deepcopy(src)
old_pre = src["flows"][0]["pre"]
by_policy = {s["policy"]: s for s in old_pre}
for needed in ("ip-filtering", "policy-generate-jwt", "policy-assign-content", "transform-queryparams", "transform-headers"):
    if needed not in by_policy:
        sys.exit(f"Export has no {needed} step in its first flow; is it the /maskinporten API?")

TEST_ENV = any("test.maskinporten.no" in a for a in by_policy["policy-generate-jwt"]["configuration"].get("audiences", []))
key = by_policy["policy-generate-jwt"]["configuration"].get("content", "")
if key != PLACEHOLDER:
    if in_git_checkout(dst) or in_git_checkout(os.path.realpath(dst)):
        sys.exit("Refusing to write the private key inside a git checkout. Write it somewhere else.")

# Identity: kept as in the export (an update, not a new API).
api_id = api["id"]
api["proxy"]["logging"] = {"mode": "NONE"}  # F9
for g in api["proxy"]["groups"]:
    g.setdefault("ssl", {})["hostnameVerifier"] = True  # F8
    g["ssl"]["trustAll"] = False
for r in api.get("resources", []):
    if r.get("type") == "cache":
        r["configuration"]["timeToLiveSeconds"] = TTL  # F5

# The NAV plan only exists where there is a systembruker: Maskinporten prod (tt02 has none).
NAV_PLAN = not TEST_ENV
if NAV_PLAN:
    if not NAV_CLIENT_ID or not SYSTEMBRUKER_ORGNR:
        ap.error("a prod export needs --client-id and --systembruker-orgnr")
    if not re.fullmatch(r"[0-9a-fA-F]{8}(-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}", NAV_CLIENT_ID):
        ap.error("--client-id must be a UUID")
    if not re.fullmatch(r"\d{9}", SYSTEMBRUKER_ORGNR):
        ap.error("--systembruker-orgnr must be 9 digits")
    props = [p for p in api.get("properties", []) if p.get("key") not in ("nav_client_id", "systembruker_orgnr")]
    props += [
        {"key": "nav_client_id", "value": NAV_CLIENT_ID, "encrypted": False},
        {"key": "systembruker_orgnr", "value": SYSTEMBRUKER_ORGNR, "encrypted": False},
    ]
    api["properties"] = props

# API flow (F1, F2, F3, F7); the GET override flow is dropped.
jwt = copy.deepcopy(by_policy["policy-generate-jwt"])
jwt["configuration"]["issuer"] = "{#request.headers['iss'][0]}"  # F1
jwt["configuration"]["customClaims"] = [
    {"name": "scope", "value": "{#request.headers['scope'][0]}"},
    # Set only by the NAV plan's flow. Null for the other plans, and Generate JWT then leaves the claim out.
    {"name": "authorization_details", "value": "{#context.attributes['mpRarList']}"},
]
headers = copy.deepcopy(by_policy["transform-headers"])
removed = headers["configuration"].get("removeHeaders", [])
headers["configuration"]["removeHeaders"] = removed + [h for h in ("scope",) if h not in removed]  # F7
api["flows"] = [flow("Hent token", [
    copy.deepcopy(by_policy["ip-filtering"]),
    validate("Valider iss og scope", "{" + one("iss") + " && " + one("scope") + "}",
             "Send nøyaktig én iss- og én scope-header", "F3"),
    jwt,
    step("Override HTTP Method", "policy-override-request-method", {"method": "POST"}, "F2: Maskinporten krever POST"),
    copy.deepcopy(by_policy["policy-assign-content"]),
    copy.deepcopy(by_policy["transform-queryparams"]),
    headers,
])]

# Plans: existing ones keep only their cache step (fixed); the NAV plan builds the systembruker claim.
plans = []
for p in src["plans"]:
    q = copy.deepcopy(p)
    # Plan ids stay as in the export, so subscriptions and API keys survive.
    old_cache = next((s for f in p.get("flows", []) for s in f.get("pre", []) if s.get("policy") == "cache"), None)
    # GET only: GET never worked on /maskinporten (405), so no caller changes; POST callers keep fresh tokens,
    # because a cached reply would still say expires_in 120.
    q["flows"] = [flow(p["name"], cache(p["name"], ["GET"], old_cache["configuration"] if old_cache else None))]
    plans.append(q)

if NAV_PLAN:
    scope_ok = "{" + one("scope", " && #request.headers['scope'][0].matches('^(" + "|".join(NAV_SCOPES) + ")$')") + "}"
    nav_id = uid("plan-nav")
    plans.append({
        "id": nav_id, "hrid": nav_id, "crossId": uid("plan-crossId-nav"), "api": api_id,
        "definitionVersion": "2.0.0",
        "name": "NAV inntektsmelding plan",
        "description": "Token med Altinn systembruker-claim for institusjonen (" + SYSTEMBRUKER_ORGNR + "). Bare NAV-scopene.",
        "validation": "MANUAL", "security": "API_KEY", "securityDefinition": "{ }", "type": "API", "status": "PUBLISHED",
        "order": len(plans), "characteristics": [], "tags": [], "excluded_groups": [], "comment_required": True,
        "paths": {},
        "flows": [flow("NAV inntektsmelding", [
            validate("Valider NAV-scope", scope_ok, "scope mangler eller er ikke et NAV-scope", "Bare de tre NAV-scopene"),
            step("Sett klient-ID", "transform-headers",
                 {"scope": "REQUEST", "addHeaders": [{"name": "iss", "value": "{#properties['nav_client_id']}"}]},
                 "Klienten som er bundet til systemet i Altinn; den som kaller kan ikke velge"),
            step("RAR 1/3", "policy-assign-attributes", {"scope": "REQUEST", "attributes": [
                {"name": "mpSysOrg", "value": "{({'authority':'iso6523-actorid-upis','ID':'0192:' + #properties['systembruker_orgnr']})}"}]}),
            step("RAR 2/3", "policy-assign-attributes", {"scope": "REQUEST", "attributes": [
                {"name": "mpRar", "value": "{({'type':'urn:altinn:systemuser','systemuser_org':#context.attributes['mpSysOrg']})}"}]}),
            step("RAR 3/3", "policy-assign-attributes", {"scope": "REQUEST", "attributes": [
                {"name": "mpRarList", "value": "{({true ? #context.attributes['mpRar'] : null})}"}]}),
            # The NAV API's callout uses the token at once, so a cached reply is fine for GET and POST.
            *cache("NAV inntektsmelding plan", ["GET", "POST"]),
        ])],
    })
api["plans"] = plans

text = json.dumps(api, ensure_ascii=False, indent=2) + "\n"
if key != PLACEHOLDER:
    fd = os.open(dst, os.O_WRONLY | os.O_CREAT | os.O_TRUNC | os.O_NOFOLLOW, 0o600)
    os.fchmod(fd, 0o600)  # O_CREAT's mode only applies to a new file
    with os.fdopen(fd, "w", encoding="utf-8") as f:
        f.write(text)
else:
    with open(dst, "w", encoding="utf-8") as f:
        f.write(text)
