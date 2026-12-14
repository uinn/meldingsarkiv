# Gravitee-oppsett for inntektsmelding-arkivet

Referanse for de to API-ene i institusjonens IntArk-gateway, eksempelfilene og skriptene som bygger dem.
Fremgangsmåten steg for steg står i [oppsett.md](../oppsett.md#8-gravitee), steg 8.

```
appen ──(X-Gravitee-Api-Key, X-Org-Nr)──► /nav/<rute>/v1/...   (NAV Inntektsmeldinger, plan «Lesetilgang»)
                                              │ callout: X-Gravitee-Api-Key, scope
                                              ▼
                     /maskinporten, plan «NAV inntektsmelding plan»  ──► maskinporten.no/token
                     (setter klient-ID og systembruker-claimet)
                                              │ access_token
                                              ▼
                                   Authorization: Bearer … ──► NAV-API
```

Institusjonen henter bare egne data. Tokenet er derfor alltid for institusjonens ene systembruker på det
overordnede orgnr-et; underenhetene rett under arver tilgangen. NAV sjekker orgnr-et i hvert kall mot
systembrukeren i Altinn, så den som kaller velger bare scope.

## Filene

| Fil | Hva |
|---|---|
| `eksempel/nav-inntektsmeldinger.json` | NAV-API-et, klart til import (v2-definisjon med v4-emulering). Bygget med `build_export.py` |
| `eksempel/maskinporten-prod.json` | INNs `/maskinporten` etter endringen og migreringen til native v4, anonymisert. Til sammenligning |
| `eksempel/maskinporten-prod-oppdatering.json` | Det `build_maskinporten.py` lager av en anonymisert v2-eksport av `/maskinporten` |
| `build_export.py` | Setter gatewayens adresse i NAV-API-ets token-kall |
| `build_maskinporten.py` | Lager en oppdatering av `/maskinporten` fra en v2-eksport av det |
| `anonymise.py` | Anonymiserer en Gravitee-eksport før den deles |
| `check/` | Kjører uttrykkene i en bygget oppdatering med Gravitees egen kode |

Eksportene er anonymisert: ID-er, verter, IP-adresser, nøkler og orgnr er byttet ut. Plassholdere er
`SETT_INN`, `SETT_INN_KOMMASEPARERT`, `gw-INSTITUSJON.intark.uh-it.no`, `999999999` og adresser fra
dokumentasjonsområdene (`192.0.2.x`, `2001:db8::`).

## NAV-API-et (`/nav`)

### Ruter

| Rute | NAV-API | Scope | Token fra |
|---|---|---|---|
| `/nav/sykepenger` | `https://sykepenger-api.nav.no` | `nav:helseytelser/sykepenger` | `/maskinporten` |
| `/nav/fp` | `https://foreldrepenger-inntektsmelding-api.nav.no` | `nav:inntektsmelding/foreldrepenger` | `/maskinporten` |
| `/nav/k9` | `https://k9-inntektsmelding-api.nav.no` | `nav:inntektsmelding/sif` | `/maskinporten` |
| `/nav/test/sykepenger` | `https://sykepenger-api.ekstern.dev.nav.no` | `nav:helseytelser/sykepenger` | `/test/maskinporten` |
| `/nav/test/fp` | `https://foreldrepenger-inntektsmelding-api.ekstern.dev.nav.no` | `nav:inntektsmelding/foreldrepenger` | `/test/maskinporten` |
| `/nav/test/k9` | `https://k9-inntektsmelding-api.ekstern.dev.nav.no` | `nav:inntektsmelding/sif` | `/test/maskinporten` |

Appen bruker `GATEWAY_BASE_URL` (`…/nav` eller `…/nav/test`) og legger selv på `/sykepenger`, `/fp`, `/k9` og
`/v1/...`.

### Egenskaper å fylle inn

| Egenskap | Verdi |
|---|---|
| `maskinporten_prod_api_token` | API-nøkkelen til et abonnement på «NAV inntektsmelding plan» i `/maskinporten` |
| `maskinporten_test_api_token` | Tilsvarende på `/test/maskinporten`. La stå som `SETT_INN` uten NAV-plan i test; da gir test-rutene 502 |
| `inntektsmelding_orgnr_prod` | Orgnr-ene som får kalle prod-rutene, kommaseparert uten mellomrom |
| `inntektsmelding_orgnr_test` | Tilsvarende for test-rutene |

De to nøklene er merket krypterbare. En import overskriver egenskapene; lim inn nøklene på nytt etterpå.

### Slik er det bygget

- **Plan «Lesetilgang»** (API-nøkkel, manuell godkjenning): sjekker først at stien bare har bokstaver, sifre,
  `/`, `-` og `_` (ellers 400), og slipper så bare gjennom de 28 kallene appen gjør (Resource Filtering). Alt
  annet gir 403 eller 405, også alle kall som sender inn data til NAV. Kodede skråstreker og `..` stoppes
  fordi Dynamic Routing sender rå sti videre mens Resource Filtering sjekker en normalisert.
- **Orgnr**: `X-Org-Nr` må være én verdi, bare sifre, og stå på listen for miljøet; ellers 403.
- **Ett scope per rute**, fordi NAV krever nøyaktig ett scope per token.
- **Token-feil** stopper kallet med 502 «Kunne ikke hente Maskinporten-token» i stedet for å sende kallet til NAV
  uten token.
- **Til NAV** går bare `Authorization: Bearer …`; `X-Org-Nr` og `X-Gravitee-Api-Key` fjernes.
- **Flytmodus `BEST_MATCH`**: rutene overlapper ikke, så hvert kall kjører én flyt og ett token-kall.
- **Endepunkter**: én gruppe per NAV-API, kalt `gruppe-…`, uten backup og helsesjekk. Gravitee avviser en
  definisjon der en gruppe og et endepunkt har samme navn («An error occurs while trying to JSON deserialize
  the API definition»).
- Ingen `/v1` i målene (appen legger den på), tidsgrense 60 sekunder, ingen omdirigeringer, logging av.
- PDF-er og NAVs header `X-Warning-limit-reached` går uendret gjennom.

`tests/GatewayExportTest.php` feiler hvis appen begynner å bruke et endepunkt eksporten ikke slipper gjennom.

### `build_export.py`

```sh
python3 -I docs/gravitee/build_export.py <eksport.json> <ut.json> --gateway https://gw-<institusjon>.intark.uh-it.no \
    [--id-seed <tekst>]
```

Lager hele NAV-API-et fra en eksport av det: beholder ID-er, plan, medlemmer, sider og bilde, og bytter ut
proxy, flyter, planens flyter og egenskapene. API-nøkler skrives som plassholdere, aldri kopiert fra
inn-fila. `--gateway` må være https. Kjørt på `eksempel/nav-inntektsmeldinger.json` endrer det bare
callout-URL-ene. `--id-seed` gir flytene faste ID-er; bruk én verdi per installasjon.

## `/maskinporten`

### Rettelsene

Endringene i [oppsett.md, steg 8a](../oppsett.md#8a-endre-maskinporten) retter disse feilene i IntArks
standardoppsett, slik INN hadde det:

| # | Feil | Rettet |
|---|---|---|
| F1 | `issuer: {#request.headers[iss]}` (uten anførselstegn og `[0]`) | `{#request.headers['iss'][0]}`. Virker på både v3 og v4 |
| F2 | Flyten «Overwrite from get to post request» kjører aldri (BEST_MATCH velger én `/`-flyt); GET gir 405 | Flyten er fjernet; «Override HTTP Method» er et steg i hovedflyten |
| F3 | Mangler `iss` eller `scope`, går en ødelagt JWT til Maskinporten | 400 hvis ikke nøyaktig én `iss` og én `scope` |
| F4 | Cache-nøkkelen er bare scope, ikke klient-ID | Plan, klient-ID og scope, lagret i attributtet `mpCacheKey` før `iss` og `scope` fjernes |
| F5 | Cache 118 s for et token som lever 120 s | 90 s |
| F6 | Cachen gjelder GET/OPTIONS/HEAD, men GET ga 405 | De gamle planene: bare GET. POST gir ferskt token som før. NAV-planen: GET og POST |
| F7 | `scope`-headeren sendes videre til maskinporten.no | Fjernes |
| F8 | Endepunktet sjekker ikke vertsnavnet i sertifikatet | Sjekker |
| F9 | Logging av headere og innhold | Av |

### NAV-planen

«NAV inntektsmelding plan» finnes bare i prod. Den godtar bare de tre NAV-scopene, setter `iss` til
`nav_client_id` (den som kaller kan ikke velge), bygger `authorization_details` for `systembruker_orgnr` i tre
steg, og cacher GET og POST i 90 sekunder. Claimet legges i det felles Generate JWT-steget, men attributtet
settes bare i NAV-planens flyt; for de andre planene er det tomt, og Generate JWT utelater claimet.

**Kjent svakhet i standardoppsettet:** de gamle planene stoler på `iss` og `scope` fra den som kaller. Med en
nøkkel på en av dem kan man be om token for enhver klient gatewayen signerer for. NAV-planen lukker dette for
seg selv. De andre planene kan lukkes med samme mønster (fast klient-ID og scope-liste per plan).

### `build_maskinporten.py`

```sh
python3 -I docs/gravitee/build_maskinporten.py <eksport.json> <ut.json> \
    --client-id <klient-ID> --systembruker-orgnr <overordnet orgnr> [--id-seed <tekst>]
```

- Leser en **v2-eksport** (`"gravitee": "2.0.0"` øverst), slik IntArks `/maskinporten` var før endringen.
  Det leser ikke v4. Er API-et deres alt på v4, gjør endringene for hånd og sammenlign med
  `eksempel/maskinporten-prod.json`, for eksempel slik:

  ```sh
  cd docs/gravitee
  diff <(jq 'del(..|.content?) | .api.flows' eksempel/maskinporten-prod.json) \
       <(jq 'del(..|.content?) | .api.flows' <deres-v4-eksport.json>)
  diff <(jq 'del(..|.content?) | [.plans[] | {name, flows}]' eksempel/maskinporten-prod.json) \
       <(jq 'del(..|.content?) | [.plans[] | {name, flows}]' <deres-v4-eksport.json>)
  ```

  `del(..|.content?)` tar bort den private nøkkelen (Generate JWT-feltet `content`), og ingenting skrives til
  disk. Legg ikke utdraget i en midlertidig fil.

- Lager en **oppdatering**: samme ID, crossId, navn, kontekststi, sider og plan-ID-er, så abonnementene og
  API-nøklene overlever «import som oppdatering». Nøkkelen og resten av Generate JWT kopieres.
- `--client-id` og `--systembruker-orgnr` er påkrevd for prod. For en test-eksport (audience
  `test.maskinporten.no`) ignoreres de, og den får ingen NAV-plan.
- `--id-seed` (standard `maskinporten-prod-`) bestemmer ID-ene til NAV-planen og flytene. Bruk én verdi per
  installasjon, så en ny bygging gir samme ID-er. Derfor har NAV-planen forskjellig ID i de to eksempelfilene:
  `maskinporten-prod.json` er INNs, `maskinporten-prod-oppdatering.json` er bygget med standardverdien.
- **Kjør det bare på en eksport uten NAV-plan.** Skriptet legger til NAV-planen uten å sjekke om den finnes, så
  en eksport som alt har den, gir to.
- Med en ekte privatnøkkel i eksporten nekter skriptet å skrive inn i et git-repo, og ut-fila får mode 0600.

`tests/MaskinportenExportTest.php` låser rettelsene.

### Eksport av v4-API-er

Konsollets eksport rett etter «Migrate to V4» manglet hovedflyten (`flows: []`), selv om API-et og den deployede
definisjonen hadde den; etter neste lagring kom den med. Bruk ikke en slik eksport til import eller backup.
INN satte sammen en komplett fil fra management-API-et: `GET /management/v2/environments/DEFAULT/apis/{id}/_export/definition`
og `GET /management/v2/environments/DEFAULT/apis/{id}`.

### Test etter endringen

Med `docs/altinn/altinn.sh` (se [altinn/README.md](../altinn/README.md)), som bare viser dekodede claims:

```sh
GATEWAY_API_KEY=<nøkkel på en gammel plan> TOKEN_METHOD=GET docs/altinn/altinn.sh token nav:helseytelser/sykepenger  # GET, caches
GATEWAY_API_KEY=<nøkkel på en gammel plan> docs/altinn/altinn.sh token nav:helseytelser/sykepenger                   # POST, ferskt
GATEWAY_API_KEY=<nøkkel på NAV-planen> docs/altinn/altinn.sh token nav:helseytelser/sykepenger                       # med systembruker
curl -sS -o /dev/null -w '%{http_code}\n' -X POST -H "X-Gravitee-Api-Key: <nøkkel>" -H "scope: x" \
     https://gw-<institusjon>.intark.uh-it.no/maskinporten                                                           # 400
```

Med nøkkelen til NAV-planen skal tokenet ha `authorization_details` som liste med `systemuser_id`. Med en annen
plan skal claimet mangle. Har én applikasjon abonnement på både NAV-planen og en annen plan, blandes de ikke i
cachen, fordi nøkkelen har plannavnet med.

## `anonymise.py`

```sh
python3 -I docs/gravitee/anonymise.py [--orgnr <orgnr> ...] [--replace GAMMEL=NY ...] <inn.json> <ut.json>
```

For å dele en eksport (for eksempel i en feilmelding). Bytter UUID-er, e-postadresser, gateway-verter,
IP-adresser, tidsstempler, eiere og hemmeligheter, og orgnr-ene du gir med `--orgnr`. `--replace` tar navn
reglene ikke kan vite om. Skriptet stopper hvis noe fra inn-fila fortsatt står i ut-fila. Les likevel gjennom
resultatet før du deler det.

## `check/`

Leser en oppdatering bygget av `build_maskinporten.py` med Gravitees egen definisjons-mapper og kjører
uttrykkene med Gravitees uttrykksmotor. Krever Java 21 og Maven. Se [check/README.md](check/README.md); bruk
`eksempel/maskinporten-prod-oppdatering.json` som fil, eller deres egen oppdatering.
