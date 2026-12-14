# Navne-API: navn per fødselsnummer

NAVs dokumenter har bare den ansattes fødselsnummer. Filnavnene i arkivet skal ha navnet
(`Nordmann_Kari_…`), og inntektsmelding-PDF-ene viser det. Appen spør derfor et HTTP-endepunkt
institusjonen selv lager, typisk foran HR-systemet, om juridisk navn.

Innstillinger i `.env` (se [oppsett.md](oppsett.md#env)):

| Innstilling | |
|---|---|
| `NAME_API_URL` | Hele URL-en til endepunktet, for eksempel `https://gw-<institusjon>.intark.uh-it.no/hr/navn`. Må være https |
| `NAME_API_TOKEN` | Tokenet appen sender som `Authorization: Bearer …` |
| `NAMES_OPTIONAL` | `true` lar kjøringen gå uten endepunkt (alle får `Ukjent_`-navn). Standard `false` |

## Forespørsel

```
POST <NAME_API_URL>
Authorization: Bearer <NAME_API_TOKEN>
Content-Type: application/json
Accept: application/json

{"nins": ["01019912345", "01010100000"]}
```

- `nins` har 1 til 100 fødselsnumre, 11 sifre hver. Appen sender bare ID-er med 11 sifre.
- Appen samler fødselsnumrene på en side med dokumenter og spør for 100 om gangen. Svarene huskes resten av
  kjøringen, så samme person slås ikke opp to ganger i én kjøring.
- Appen følger ikke omdirigeringer (3xx), siden de ville sendt fødselsnumrene videre et annet sted.
  Tidsgrense 30 sekunder per kall, 10 sekunder for å koble til.

## Svar

HTTP 200 med ett element per fødselsnummer, i samme rekkefølge som i forespørselen:

```json
{
  "data": [
    { "legal_surname": "Nordmann", "legal_given_name": "Kari" },
    null
  ]
}
```

- `legal_surname` er etternavn, `legal_given_name` fornavn. Filnavnet får etternavn først,
  PDF-en fornavn først.
- `null` betyr at personen ikke finnes. Dokumentet arkiveres da under `Ukjent_<kode>`, og kjøringen logger en
  advarsel (cron sender den på e-post).
- Har `data` et annet antall elementer enn forespørselen, regnes svaret som feil.
- Andre felt i svaret ignoreres.

## Statuskoder

| Svar | Hva appen gjør |
|---|---|
| 200 | Bruker svaret |
| 401, 403, 422 | Stopper navneoppslag for resten av kjøringen med meldingen `name API refused the request (HTTP …): check NAME_API_TOKEN and NAME_API_URL` |
| 429 | Prøver igjen. Venter så mange sekunder som `Retry-After` sier (bare hele sekunder, høyst 60); uten headeren 1, 2 og 4 sekunder |
| 5xx eller ingen forbindelse | Prøver igjen etter 1, 2 og 4 sekunder |
| Annen 4xx eller 3xx | Feiler med en gang |

Appen gjør høyst fire forsøk per kall. Feiler oppslaget, arkiveres ikke dokumentet med et plassholdernavn:
dokumentet feiler, cursoren står, og neste natt prøver igjen. Feiler et kall på HTTP-nivå (avvist, eller
fortsatt feil etter siste forsøk), spør appen ikke navne-API-et mer den kjøringen. Et svar med feil antall
elementer gjør bare det ene oppslaget feil; neste side spør igjen. Feilmeldinger inneholder aldri token,
fødselsnummer eller navn.

## Krav til endepunktet

- https, og bare appen skal nå det. Svaret er personopplysninger.
- Ikke logg innholdet (fødselsnumre og navn).
- Svar for opptil 100 fødselsnumre i ett kall.
- Gi juridisk navn slik det står i HR-systemet.

## Test

```sh
curl -sS -X POST -H "Authorization: Bearer $NAME_API_TOKEN" -H 'Content-Type: application/json' \
     -d '{"nins": ["<fødselsnummer til en ansatt>", "01019912345"]}' "$NAME_API_URL"
```

Svaret skal ha to elementer: navnet til den ansatte, og `null` for det oppdiktede nummeret.

## Eksempel: endepunktet gjennom Gravitee

Har HR-systemet allerede en intern tjeneste som slår opp navn, kan institusjonens IntArk-gateway gi den en
https-adresse og tilgangskontroll. Skissen under bruker bare policyer NAV-API-et også bruker. INN bruker sitt
eget API og har ikke kjørt dette oppsettet; test det før bruk.

Gravitees API-nøkkelplan leser nøkkelen fra `X-Gravitee-Api-Key`, mens appen sender `Authorization: Bearer`.
Derfor: en nøkkelløs plan, og tokenet sjekkes i flyten.

1. Nytt API, kontekststi for eksempel `/hr/navn`, endepunkt = den interne tjenesten.
2. Egenskap `navne_api_token`, merket krypterbar, med en lang tilfeldig verdi. Samme verdi i appens
   `NAME_API_TOKEN`.
3. Plan: nøkkelløs (keyless).
4. Flyt for `POST /`, i denne rekkefølgen:
   1. **IP Filtering**: bare serverens adresse.
   2. **Request Validation**, status 401, regel `^true$` på
      `{#request.headers['Authorization'] != null && #request.headers['Authorization'].size() == 1 && #request.headers['Authorization'][0] == 'Bearer ' + #properties['navne_api_token']}`.
   3. **Transform Headers**: fjern `Authorization`, og legg til det den interne tjenesten krever.
   4. Eventuelt **JSON to JSON** (JOLT), hvis den interne tjenesten har et annet format enn
      `{"data": [...]}` over.
5. Logging av innhold: av.

Sjekk med curl-kommandoen over, og at et feil token gir 401.
