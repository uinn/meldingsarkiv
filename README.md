# inntektsmelding-arkiv

Arkiverer sykepengesøknader og inntektsmeldinger fra NAVs LPS-API-er som PDF på en filressurs. Laget for
universiteter og høgskoler som brukte Altinn 2-skriptet til dette før Altinn 2 ble stengt 2026-06-19, eller som
vil begynne å arkivere disse dokumentene.

Laget av Universitetet i Innlandet (INN), i drift der siden november 2026.

## Hva appen gjør

Et PHP-skript som kjører hver natt. Det henter fra NAVs tre LPS-API-er: sykepenger, foreldrepenger/
svangerskapspenger og k9 (pleie-, omsorgs- og opplæringspenger). Hver kilde leses med en løpenummer-cursor
(`fraLoepenr`), så hver kjøring henter bare det som er nytt. Sykmeldinger og forespørsler arkiveres ikke.

Alle kall går gjennom institusjonens egen IntArk-gateway (Gravitee). Appen sender en API-nøkkel og orgnr-et;
gatewayen henter et Maskinporten-token med Altinn-systembruker og kaller NAV. Appen snakker aldri med
Maskinporten, og det ligger ingen privatnøkkel på serveren. Navn per fødselsnummer kommer fra et navne-API
institusjonen setter opp foran HR-systemet.

Mappene er som i det gamle skriptet: `NAV <år>/00 Sykepenger` (søknader og inntektsmeldinger),
`00 Foreldrepenger`, `00 Annet` (svangerskapspenger, pleiepenger, omsorgspenger, opplæringspenger) og
`00 Altinn API` (importlogg). Navnet i filnavnet er juridisk navn, etternavn først.

Filnavnene følger det gamle skriptet (grenen `altinn2`, `Model.class.php`):

| Dokument | Filnavn | År-mappe fra |
|---|---|---|
| Søknad | `<navn>_<fom>-<tom>_<id>.pdf` (ååmmdd) | `tom` |
| Inntektsmelding sykepenger | `<navn>_Inntektsmelding_Sykepenger_<dato>_<id>.pdf`, dato = bestemmende fraværsdag (`inntekt.inntektsdato`), ellers første arbeidsgiverperiode, ellers innsendt | samme dato (arbeidsgiverperiodens `tom` når den brukes) |
| Inntektsmelding fp/k9 | `<navn>_Inntektsmelding_<Ytelse>_<startdato>_<id>.pdf`, ytelse `Foreldrepenger`, `Svangerskapspenger`, `Omsorgspenger`, `PleiepengerBarn`, `PleiepengerNaerstaaende`, `Opplaeringspenger` | `startdato` |

`<id>` er bare der for å gjøre filnavnet unikt (som Altinn-ID-en `b1234567` i det gamle skriptet): de 8 første
tegnene av NAVs dokument-ID (en UUID), f.eks. `3f2a9c1e`. Hele ID-en står i state-databasen og på
inntektsmeldings-PDF-en. Har et annet dokument allerede fått samme filnavn, får dokumentet hele ID-en i
navnet i stedet, så ingen fil blir skrevet over.

## Hvem lager PDF-ene

Sjekket i kildekoden til NAVs tre API-er i november 2026:

| API | NAV leverer PDF for | Appen lager PDF for |
|---|---|---|
| Sykepenger | Søknader (`GET /v1/sykepengesoeknad/{id}/pdf`); også sykmeldinger, som ikke hentes | Inntektsmeldinger |
| Foreldrepenger/svangerskapspenger | Ingenting | Inntektsmeldinger |
| k9 (pleie-, omsorgs- og opplæringspenger) | Ingenting | Inntektsmeldinger |

Alle inntektsmelding-PDF-er lages altså av appen, fra NAVs data (dompdf). NAV svarer 404 på PDF for
inntektsmelding (`GET /v1/inntektsmelding/{id}/pdf`).

- Hver ytelse har en layout som ligner NAVs egen: sykepenger som NAVs kvitteringsside, foreldrepenger,
  svangerskapspenger og k9 som NAVs egen PDF. Alle har samme ramme (NAV-logo, «Innsendt: …» øverst på side 1,
  «Side n av m» nederst) og samme formater: beløp som 45 000,00 kr, fødselsnummer som 6+5 sifre, datoer som
  dd.mm.åååå. Koden ligger i `src/Domain/Pdf/` og malene i `templates/pdf/`. En ytelse uten layout gir feil,
  ikke en generisk PDF. Felter og koder appen ikke kjenner, logges som advarsler med feltsti (aldri verdi).
- Virksomhetsnavnet i PDF-en kommer fra `ORG_NAMES` i `.env`; uten det vises bare orgnr.
- Skriften er Source Sans 3 under SIL Open Font License ([`fonts/LICENSE.md`](fonts/LICENSE.md)).
- Eksempel-PDF-er lages med `php bin/render-samples.php <mappe>`, fra konstruerte data i `tests/fixtures/im/`.
  Skriptet trenger dev-avhengighetene (`composer install` uten `--no-dev`).
- Sykepenger-API-et har et PDF-endepunkt for refusjon (`GET /v1/refusjon/{id}/pdf`) som var skrudd av i prod i
  november 2026. Kommer det i drift, kan det bli en ny dokumenttype med NAVs egen PDF.

## Forutsetninger

- IntArk (Gravitee) med token-API-et `/maskinporten`, og en Maskinporten-klient institusjonen eier
- Godkjente vilkår hos NAV, et system i Altinns systemregister og én systembruker på det overordnede orgnr-et
- Et navne-endepunkt foran HR-systemet ([`docs/navne-api.md`](docs/navne-api.md))
- En Linux-server med PHP 8.2+, Composer og cron, og en montert filressurs (SMB/CIFS eller NFS)

Hele veien, steg for steg: [`docs/oppsett.md`](docs/oppsett.md).

## Kom i gang

```bash
composer install
cp .env.example .env      # fyll inn; se docs/oppsett.md, steg 10
php bin/smoke-gateway.php # ett kall per orgnr og kilde gjennom gatewayen
php bin/run.php           # én kjøring (eller: composer archive)
```

På serveren deployes appen med `deploy/deploy.sh --host root@<server>`, og nattjobben er
`deploy/cron.d/inntektsmelding`. Se [`docs/oppsett.md`](docs/oppsett.md#10-server).

## Testing

```bash
composer test
```

## Dokumentasjon

| | |
|---|---|
| [`docs/oppsett.md`](docs/oppsett.md) | Oppsett for en ny institusjon: NAV, Maskinporten, Altinn, Gravitee, server, første kjøring, feilsøking |
| [`docs/navne-api.md`](docs/navne-api.md) | Kontrakten for navne-endepunktet |
| [`docs/gravitee/README.md`](docs/gravitee/README.md) | Gravitee-eksportene og skriptene som bygger dem |
| [`docs/altinn/README.md`](docs/altinn/README.md) | Registrere systemet og be om systembrukeren i Altinn |
| [`docs/cutover.md`](docs/cutover.md) | Overgang fra det gamle Altinn 2-skriptet uten dubletter |
| [`CHANGELOG.md`](CHANGELOG.md) | Endringer per versjon |

## Lisens

Denne grenen (`main`) er under Mozilla Public License 2.0 ([`LICENSE`](LICENSE)). Den gamle Altinn 2-versjonen
på grenen `altinn2` er under MIT-lisens.

Spørsmål og feil: lag en sak på GitHub. Sikkerhetsfeil: se [`.github/SECURITY.md`](.github/SECURITY.md).
