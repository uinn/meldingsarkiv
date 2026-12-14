# Altinn: system og systembruker for inntektsmelding-arkivet

`altinn.sh` registrerer institusjonens system i Altinns systemregister og ber om én systembruker på det
overordnede orgnr-et. Det er steg 6 og 7 i [oppsett.md](../oppsett.md). Tokenet hentes fra institusjonens
IntArk-gateway (`/maskinporten`, POST), veksles til et Altinn-token og brukes mot
`https://platform.altinn.no/authentication/api/v1`. Appen (`src/`) er ikke involvert.

Feltnavn og regler er lest fra Altinns kildekode i november 2026 (`Altinn/altinn-authentication`:
`SystemRegisterController`, `RequestSystemUserController`, `RegisterSystemRequest`, `CreateRequestSystemUser`,
`ValidationErrors`). Sidene om systembruker på docs.altinn.studio svarte 404 da.

## De to kallene

1. **`POST systemregister/vendor`** med `system.json`: registrerer `<orgnr>_inntektsmelding-arkiv` med
   institusjonen som leverandør (`vendor.ID 0192:<orgnr>`), de fem NAV-ressursene som rettigheter, og
   Maskinporten-klienten som `clientId`. Krever scope `altinn:authentication/systemregister.write`, og Altinn
   sjekker at `consumer` i tokenet er samme orgnr som `vendor`.
2. **`POST systemuser/request/vendor`**: ber om en standard systembruker for det overordnede orgnr-et
   (`ALTINN_PARTY_ORGNO`) med de samme rettighetene. Svaret har en `confirmUrl`. En tilgangsstyrer på det
   orgnr-et, som selv har rettighetene, åpner den og godkjenner. Deretter kan NAV-planen på `/maskinporten`
   utstede tokens med `authorization_details`.

En standard systembruker kan ikke opprettes direkte med et Maskinporten-token
(`POST systemuser/{party}/create` krever en innlogget person). Uten API: Altinn → Systemtilganger → Lag ny
systemtilgang (oppsett.md, steg 7).

## Fyll inn `system.json`

`system.json` er en mal. Bytt ut alle plassholderne; skriptet nekter å registrere så lenge det står `SETT_INN`
i fila.

| Plassholder | Verdi |
|---|---|
| `SETT_INN_ORGNR` | Orgnr-et som eier Maskinporten-klienten (`consumer.ID` i et token, uten `0192:`). Står i `id` og `vendor.ID` |
| `SETT_INN_KORTNAVN` | Et navn tilgangsstyreren kjenner igjen, for eksempel institusjonens forkortelse. Vises i Altinn-portalen og blir tittelen på systembrukeren |
| `SETT_INN_CLIENT_ID` | Klient-ID-en (UUID) til Maskinporten-klienten i dette miljøet |

Rettighetene (`rights`) står som de skal: de fem NAV-ressursene. `tests/AltinnSystemBodyTest.php` sjekker at
malen, fylt inn, følger Altinns regler.

## Forutsetninger

- Kjør fra en maskin som står på IP-listen til `/maskinporten`, med `jq` og `curl`.
- `.env.maskinporten` i repo-rota (står i `.gitignore`):

  ```
  GATEWAY_URL=https://gw-<institusjon>.intark.uh-it.no
  GATEWAY_API_KEY=<nøkkel til en eksisterende plan på /maskinporten, ikke NAV-planen>
  ALTINN_PARTY_ORGNO=<overordnet orgnr>
  ```

  `MASKINPORTEN_API_KEY` godtas i stedet for `GATEWAY_API_KEY`. Eksporterte variabler vinner over fila.
- Klienten må ha scopene `altinn:authentication/systemregister.write`, `…/systemuser.request.write` og
  `…/systemuser.request.read` (oppsett.md, steg 5).

## Kommandoer

```
docs/altinn/altinn.sh [--dry-run] <kommando> [arg]
```

| Kommando | Gjør | Scope |
|---|---|---|
| `token <scope>` | Henter Maskinporten-token, viser `consumer`/`scope`/`exp` | (valgt) |
| `exchange <scope>` | Som over, og veksler til Altinn-token, viser claims | (valgt) |
| `list-systems` | `GET systemregister/vendor`: institusjonens systemer | systemregister.write |
| `register-system` | `POST systemregister/vendor` med `system.json` | systemregister.write |
| `get-system` | `GET systemregister/vendor/<id fra system.json>` | systemregister.write |
| `request-systemuser` | `POST systemuser/request/vendor` for `ALTINN_PARTY_ORGNO` | systemuser.request.write |
| `get-request <id>` | `GET systemuser/request/vendor/<id>`: status og `confirmUrl` | systemuser.request.read |
| `list-systemusers` | `GET systemuser/vendor/bysystem/<systemId>` | systemregister.write |

`--dry-run` skriver kallene (uten hemmeligheter) til stderr og gjør ingen nettverkskall.
`tests/AltinnHelperTest.php` kjører skriptet slik.

Hele løpet:

```
docs/altinn/altinn.sh exchange altinn:authentication/systemregister.write   # consumer = 0192:<klient-eier>
docs/altinn/altinn.sh list-systems                                          # systemer dere har fra før
docs/altinn/altinn.sh register-system                                       # HTTP 200
docs/altinn/altinn.sh get-system
docs/altinn/altinn.sh request-systemuser                                    # noter id og confirmUrl
docs/altinn/altinn.sh get-request <id>                                      # status Accepted etter godkjenning
docs/altinn/altinn.sh list-systemusers
```

| Innstilling | |
|---|---|
| `GATEWAY_URL` | Påkrevd. Institusjonens IntArk-gateway, https. Ingen standardverdi |
| `GATEWAY_API_KEY` | Påkrevd. Nøkkel til en plan på `/maskinporten` |
| `ALTINN_PARTY_ORGNO` | Påkrevd for `request-systemuser`. Det overordnede orgnr-et, 9 sifre |
| `MP_CLIENT_ID` | Klient-ID i `iss`. Standard: `clientId` fra `system.json` |
| `ALTINN_BASE_URL` | Standard `https://platform.altinn.no` (test: `https://platform.tt02.altinn.no`) |
| `TOKEN_PATH` | Standard `/maskinporten` (test: `/test/maskinporten`) |
| `TOKEN_METHOD` | Standard `POST`. GET virker bare når `/maskinporten` har rettelsen i oppsett.md steg 8a |
| `ALTINN_ENV_FILE` | Annen fil enn `.env.maskinporten` |
| `ALTINN_SYSTEM_FILE` | Annen fil enn `docs/altinn/system.json` |
| `ALTINN_RAW_TOKEN=1` | Hopp over vekslingen (et rått Maskinporten-token virket for GET-kallene) |
| `ALTINN_PRINT_TOKEN=1` | Skriv selve tokenet. Unngå |

**Skriv aldri ut tokens** i logg, chat eller saker. Skriptet viser bare dekodede claims.

## Feilkoder fra Altinn

Altinn svarer HTTP 400 med en liste `validationErrors`:

| Kode | Betyr | Fiks |
|---|---|---|
| 0 | `vendor.ID` er ikke `0192:<orgnr>` | rett `system.json` |
| 1 | `id` starter ikke med `<orgnr>_` | rett `id` |
| 2 | system-ID-en finnes | bruk `get-system`, gå videre |
| 3 | ressursen finnes ikke i ressursregisteret | sjekk ressurs-ID-en |
| 4 | `clientId` er alt knyttet til et annet system | finn systemet med `list-systems` |
| 6 | dupliserte rettigheter | fjern duplikatet |
| 9 | ressurs-ID ikke på formen `urn:altinn:resource` | rett `rights` |
| 13 | mellomrom i `id` | rett `id` |
| 17 / 21 | ressursen kan ikke delegeres | ta kontakt med NAV |
| 19 / 20 | navn eller beskrivelse mangler nb, nn eller en | fyll inn alle tre |

Ved kode 2 (eller HTTP 409) skriver skriptet «Systemet finnes alt»; bruk `get-system` og gå videre. HTTP 403:
tokenets `consumer` er ikke `vendor`, altså feil klient (`MP_CLIENT_ID`) eller feil orgnr i `system.json`.
Ved alle andre svar enn 2xx skrives hele feilsvaret fra Altinn, og skriptet avslutter med 1. Sender du
`request-systemuser` på nytt mens forespørselen venter, får du samme forespørsel tilbake (nøkkel: orgnr,
`externalRef` og systemId); etter godkjenning svarer Altinn `SystemUser_AlreadyExists`.
