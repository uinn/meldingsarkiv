"""Build the corrected NAV-Inntektsmeldinger Gravitee export (v2 definition, v4 emulation).

Usage: python3 -I docs/gravitee/build_export.py <export.json> <out.json> --gateway https://gw-<institution>.intark.uh-it.no
           [--id-seed <text>]
--gateway is your own IntArk gateway; the token calls go to its /maskinporten and /test/maskinporten.
--id-seed changes the seed of the flow ids; keep one value per installation.
Keeps ids, plan, members, pages and picture. Replaces proxy, flows, plan flows and properties.
API tokens are written as placeholders, never copied from the input.
"""
import argparse
import copy
import json
import re
import uuid

ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
ap.add_argument("src")
ap.add_argument("dst")
ap.add_argument("--gateway", required=True, help="https://gw-<institution>.intark.uh-it.no")
ap.add_argument("--id-seed", default="nav-inntektsmeldinger")
args = ap.parse_args()
src, dst = args.src, args.dst
if not re.fullmatch(r"https://[A-Za-z0-9.-]+(:\d+)?/?", args.gateway):
    ap.error("--gateway must be an https:// base URL such as https://gw-institusjon.intark.uh-it.no")
GATEWAY = args.gateway.rstrip("/")
ID_SEED = args.id_seed
api = json.load(open(src, encoding="utf-8"))

# The existing /maskinporten APIs (see docs/gravitee/README.md). The NAV API's key belongs to their plan
# "NAV inntektsmelding plan", which sets the client id and the Altinn systembruker claim itself.
TOKEN_SVC = {
    "prod": GATEWAY + "/maskinporten",
    "test": GATEWAY + "/test/maskinporten",
}

# route prefix -> (env, endpoint name, NAV base URL, Maskinporten scope)
ROUTES = [
    ("/sykepenger/", "prod", "sykepenger-prod", "https://sykepenger-api.nav.no", "nav:helseytelser/sykepenger"),
    ("/fp/", "prod", "fp-prod", "https://foreldrepenger-inntektsmelding-api.nav.no", "nav:inntektsmelding/foreldrepenger"),
    ("/k9/", "prod", "k9-prod", "https://k9-inntektsmelding-api.nav.no", "nav:inntektsmelding/sif"),
    ("/test/sykepenger/", "test", "sykepenger-test", "https://sykepenger-api.ekstern.dev.nav.no", "nav:helseytelser/sykepenger"),
    ("/test/fp/", "test", "fp-test", "https://foreldrepenger-inntektsmelding-api.ekstern.dev.nav.no", "nav:inntektsmelding/foreldrepenger"),
    ("/test/k9/", "test", "k9-test", "https://k9-inntektsmelding-api.ekstern.dev.nav.no", "nav:inntektsmelding/sif"),
]

# Only the calls the archiver makes. Everything else, including every endpoint that submits data, is blocked.
ALLOWED = {
    "sykepenger": [
        ("POST", "v1/sykmeldinger"),
        ("GET", "v1/sykmelding/*/pdf"),
        ("POST", "v1/sykepengesoeknader"),
        ("GET", "v1/sykepengesoeknad/*/pdf"),
        ("POST", "v1/forespoersler"),
        ("POST", "v1/inntektsmeldinger"),
    ],
    "imhent": [
        ("POST", "v1/forespoersel/forespoersler"),
        ("GET", "v1/forespoersel/*"),
        ("POST", "v1/inntektsmelding/hent/inntektsmeldinger"),
        ("GET", "v1/inntektsmelding/hent/*"),
    ],
}

PATH_PATTERN = "^[A-Za-z0-9/_-]+$"

HTTP = {
    "connectTimeout": 5000,
    "idleTimeout": 60000,
    "keepAliveTimeout": 30000,
    "keepAlive": True,
    "readTimeout": 60000,
    "pipelining": False,
    "maxConcurrentConnections": 100,
    "useCompression": True,
    "propagateClientAcceptEncoding": False,
    "followRedirects": False,
    "clearTextUpgrade": False,
    "version": "HTTP_1_1",
    "maxHeaderSize": 8192,
    "maxChunkSize": 8192,
}


def endpoint(name, target):
    return {
        "name": name,
        "target": target,
        "weight": 1,
        "backup": False,
        "tenants": [],
        "type": "http",
        "inherit": False,
        "headers": [],
        "proxy": {"enabled": False, "useSystemProxy": False, "port": 0, "type": "HTTP"},
        "http": copy.deepcopy(HTTP),
        "ssl": {"trustAll": False, "hostnameVerifier": True, "headers": []},
        "healthcheck": {"steps": [], "enabled": False, "inherit": False},
    }


def org_check(env):
    # One header value, digits only, and on the allowlist for this environment.
    h = "#request.headers['X-Org-Nr']"
    expr = (
        "{" + h + " != null && " + h + ".size() == 1 && " + h + "[0].matches('^[0-9]+$') && "
        "(',' + #properties['inntektsmelding_orgnr_" + env + "'] + ',').contains(',' + " + h + "[0] + ',')}"
    )
    return {
        "name": "Valider X-Org-Nr",
        "policy": "policy-request-validation",
        "enabled": True,
        "description": "Orgnr må være ett av institusjonens orgnr for dette miljøet",
        "configuration": {
            "scope": "REQUEST",
            "status": "403",
            "rules": [
                {
                    "input": expr,
                    "isRequired": True,
                    "constraint": {"type": "PATTERN", "parameters": ["^true$"], "message": "X-Org-Nr mangler eller er ikke tillatt"},
                }
            ],
        },
    }


def flow(prefix, env, ep, scope):
    pattern = "^" + prefix.replace("/", "\\/") + "(.*)$"
    return {
        "id": str(uuid.uuid5(uuid.NAMESPACE_URL, ID_SEED + prefix)),
        "name": prefix.strip("/"),
        "path-operator": {"path": prefix, "operator": "STARTS_WITH"},
        "condition": "",
        "consumers": [],
        "methods": [],
        "pre": [
            org_check(env),
            {
                "name": "Maskinporten-scope",
                "policy": "policy-assign-attributes",
                "enabled": True,
                "description": "",
                "configuration": {"scope": "REQUEST", "attributes": [{"name": "mp_scope", "value": scope}]},
            },
            {
                "name": "Hent Maskinporten-token",
                "policy": "policy-http-callout",
                "enabled": True,
                "description": "Token fra /maskinporten, planen «NAV inntektsmelding plan»: den setter klient-ID og systembruker-claimet.",
                "configuration": {
                    # GET (or POST): the plan's Cache policy covers both; /maskinporten overrides to POST towards Maskinporten.
                    "method": "GET",
                    "url": TOKEN_SVC[env],
                    "headers": [
                        {"name": "X-Gravitee-Api-Key", "value": "{#properties['maskinporten_" + env + "_api_token']}"},
                        {"name": "scope", "value": "{#context.attributes['mp_scope']}"},
                    ],
                    "variables": [
                        {"name": "token", "value": "{#jsonPath(#calloutResponse.content, '$.access_token')}", "evaluateAsString": True}
                    ],
                    "fireAndForget": False,
                    "scope": "REQUEST",
                    "exitOnError": True,
                    "errorCondition": "{#calloutResponse.status >= 400 and #calloutResponse.status <= 599}",
                    "errorStatusCode": "502",
                    "errorContent": "Kunne ikke hente Maskinporten-token",
                },
            },
            {
                "name": "Bearer-token mot NAV",
                "policy": "transform-headers",
                "enabled": True,
                "description": "",
                "configuration": {
                    "scope": "REQUEST",
                    "addHeaders": [{"name": "Authorization", "value": "Bearer {#context.attributes['token']}"}],
                    "removeHeaders": ["X-Org-Nr", "X-Gravitee-Api-Key"],
                },
            },
            {
                "name": "Ruting",
                "policy": "dynamic-routing",
                "enabled": True,
                "description": "",
                "configuration": {"rules": [{"pattern": pattern, "url": "{#endpoints['" + ep + "']}/{#group[0]}"}]},
            },
        ],
        "post": [],
        "enabled": True,
    }


def whitelist():
    out = []
    for prefix, _, ep, _, _ in ROUTES:
        kind = "sykepenger" if ep.startswith("sykepenger") else "imhent"
        for method, path in ALLOWED[kind]:
            out.append({"methods": [method], "pattern": prefix + path})
    return out


api["version"] = "1.2"
api["description"] = "Lesetilgang til NAVs LPS-API-er for sykepenger, foreldrepenger/svangerskapspenger og k9"
api["flow_mode"] = "BEST_MATCH"

proxy = api["proxy"]
proxy["logging"] = {"mode": "NONE", "content": "NONE", "scope": "NONE"}
proxy["groups"] = [
    {
        # APIM rejects a group with the same name as an endpoint.
        "name": "gruppe-" + ep,
        "endpoints": [endpoint(ep, base)],
        "load_balancing": {"type": "ROUND_ROBIN"},
        "http": copy.deepcopy(HTTP),
    }
    for _, _, ep, base, _ in ROUTES
]

api["flows"] = [flow(prefix, env, ep, scope) for prefix, env, ep, _, scope in ROUTES]

assert len(api["plans"]) == 1, "expected one plan"
plan = api["plans"][0]
plan["description"] = "Lesetilgang til inntektsmeldinger, forespørsler, sykmeldinger og søknader"
plan["flows"] = [
    {
        "id": str(uuid.uuid5(uuid.NAMESPACE_URL, ID_SEED + "-plan-lesetilgang")),
        "name": "Tillatte kall",
        "path-operator": {"path": "/", "operator": "STARTS_WITH"},
        "condition": "",
        "consumers": [],
        "methods": [],
        "pre": [
            {
                # Dynamic routing forwards the raw path, while Resource Filtering checks a normalized one.
                # Allowing only these characters rules out encoded slashes and dot segments.
                "name": "Gyldig sti",
                "policy": "policy-request-validation",
                "enabled": True,
                "description": "Bare bokstaver, sifre, '/', '-' og '_' i stien",
                "configuration": {
                    "scope": "REQUEST",
                    "status": "400",
                    "rules": [
                        {
                            "input": "{#request.path}",
                            "isRequired": True,
                            "constraint": {"type": "PATTERN", "parameters": [PATH_PATTERN], "message": "Ugyldig sti"},
                        }
                    ],
                },
            },
            {
                "name": "Resource Filtering",
                "policy": "resource-filtering",
                "enabled": True,
                "description": "Bare kallene arkiveringsskriptet gjør. Alt som sender inn data er blokkert.",
                "configuration": {"whitelist": whitelist(), "normalizeRequestPath": True, "decodeEncodedSlash": False},
            }
        ],
        "post": [],
        "enabled": True,
    }
]

api["properties"] = [
    # encryptable: APIM encrypts the value when the API is saved. encrypted would mean it already is.
    {"key": "maskinporten_prod_api_token", "value": "SETT_INN", "encrypted": False, "encryptable": True},
    {"key": "maskinporten_test_api_token", "value": "SETT_INN", "encrypted": False, "encryptable": True},
    {"key": "inntektsmelding_orgnr_prod", "value": "SETT_INN_KOMMASEPARERT", "encrypted": False},
    {"key": "inntektsmelding_orgnr_test", "value": "SETT_INN_KOMMASEPARERT", "encrypted": False},
]

with open(dst, "w", encoding="utf-8") as fh:
    json.dump(api, fh, ensure_ascii=False, indent=2)
    fh.write("\n")
