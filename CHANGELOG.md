# Endringer

Alle endringer som betyr noe for den som drifter appen, står her. Formatet følger
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), og versjonene følger
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [3.0.1] - 2026-12-14

### Rettet

- Testene går grønt i en fersk klone av det offentlige repoet. En deploy-test brukte de tre siste commitene i
  repoet, men det offentlige repoet har én commit per versjon. Testen lager nå sitt eget repo. Appen er uendret.

## [3.0.0] - 2026-12-14

Første offentlige versjon.

Appen arkiverer sykepengesøknader og inntektsmeldinger fra NAVs tre LPS-API-er (sykepenger,
foreldrepenger/svangerskapspenger og k9) som PDF på en filressurs, i samme mapper og filnavn som det gamle
Altinn 2-skriptet. Alle kall går gjennom institusjonens IntArk-gateway, som henter Maskinporten-token med
Altinn-systembruker. Inntektsmelding-PDF-ene lages av appen etter NAVs egne layouter; søknadene er NAVs PDF-er.
Oppsett: [`docs/oppsett.md`](docs/oppsett.md).

### Endret

Ingenting i koden er knyttet til én institusjon lenger. For dere som kjørte en intern versjon før 3.0.0, må
`.env`, cron-fila og deploy-kommandoen endres. En gammel innstilling som fortsatt står, stopper kjøringen med en
melding som sier hva den heter nå.

- `INN_API_URL` → `NAME_API_URL`, nå hele URL-en til endepunktet, ikke en base-URL.
- `INN_API_TOKEN` → `NAME_API_TOKEN`.
- `BAM_ENABLED`, `BAM_DSN`, `BAM_USER` og `BAM_PASS` er fjernet. Navn kommer bare fra navne-API-et
  ([`docs/navne-api.md`](docs/navne-api.md)).
- `ARCHIVE_FROM` er påkrevd. Standardverdien `2026-01-01` er borte.
- Ny: `ORG_NAMES` (`orgnr=Navn;orgnr=Navn`) gir virksomhetsnavnene i PDF-ene. Listen over navn i koden er
  borte; uten `ORG_NAMES` vises bare orgnr.
- `deploy/deploy.sh` har ingen standardvert: bruk `--host` eller `DEPLOY_HOST`.
- Cron-fila setter `ARCHIVER_SHARE` (påkrevd, monteringspunktet til delingen), eventuelt
  `ARCHIVER_SHARE_FSTYPE` (standard `cifs`), og `MAILTO` er en plassholder.
- Nattjobben stopper med exit 6 og den egentlige meldingen når `.env` ikke kan leses eller en innstilling
  mangler, er utgått eller ugyldig. Før ble dette meldt som exit 5, «cannot read the state DB».
- `docs/altinn/system.json` er en mal med `SETT_INN_*`-plassholdere, og `docs/altinn/altinn.sh` krever
  `GATEWAY_URL` og `ALTINN_PARTY_ORGNO`.
- Gravitee-eksportene i `docs/gravitee/eksempel/` er anonymisert. `build_export.py` krever `--gateway`, og
  `build_maskinporten.py` krever `--client-id` og `--systembruker-orgnr` for prod.

### Rettet

- Et dokument mottatt før `ARCHIVE_FROM` logges som hoppet over én gang, ikke hver natt cursor-overlappet leser
  det på nytt.

[3.0.1]: https://github.com/uinn/meldingsarkiv/releases/tag/v3.0.1
[3.0.0]: https://github.com/uinn/meldingsarkiv/releases/tag/v3.0.0
