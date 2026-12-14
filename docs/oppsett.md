# Oppsett for en ny institusjon

Denne veiledningen tar deg fra null til en nattlig arkivkjøring. Den er skrevet for universiteter og høgskoler
som har en egen IntArk-instans (Gravitee) med token-API-et `/maskinporten`, men ikke NAV-API-et.

Universitetet i Innlandet (INN) laget appen og gikk gjennom alle stegene høsten 2026. Der det står «INN:», er
det hva INN gjorde og hvor lang tid det tok. Stegene står i den rekkefølgen de må gjøres.

Innhold:

1. [Hva appen gjør og hva du trenger](#1-hva-appen-gjør-og-hva-du-trenger)
2. [Begrepene kort, og hvem som gjør hva](#2-begrepene-kort-og-hvem-som-gjør-hva)
3. [Forarbeid](#3-forarbeid)
4. [NAV: godta vilkårene og meld fra](#4-nav-godta-vilkårene-og-meld-fra)
5. [Maskinporten-klient og scopes](#5-maskinporten-klient-og-scopes)
6. [Registrere systemet i Altinn](#6-registrere-systemet-i-altinn)
7. [Be om og godkjenne systembrukeren](#7-be-om-og-godkjenne-systembrukeren)
8. [Gravitee](#8-gravitee)
9. [Navne-endepunkt](#9-navne-endepunkt)
10. [Server](#10-server)
11. [Verifisere og første kjøring](#11-verifisere-og-første-kjøring)
12. [Fra det gamle Altinn 2-skriptet](#12-fra-det-gamle-altinn-2-skriptet)
13. [Feilsøking](#13-feilsøking)

## 1. Hva appen gjør og hva du trenger

Appen er et PHP-skript som kjører hver natt. Det henter sykepengesøknader og inntektsmeldinger fra NAVs tre
LPS-API-er (sykepenger, foreldrepenger/svangerskapspenger og k9) og lagrer dem som PDF på en filressurs, i
samme mappe- og filnavnstruktur som det gamle Altinn 2-skriptet. Sykmeldinger og forespørsler arkiveres ikke.

Alle kall går gjennom institusjonens egen IntArk-gateway:

```
server (appen) ──API-nøkkel + X-Org-Nr──► Gravitee: NAV-API-et (/nav)
                                              │ ber om token, ett scope per kall
                                              ▼
                                         Gravitee: /maskinporten, plan «NAV inntektsmelding plan»
                                              │ signerer med institusjonens nøkkel, legger på systembruker-claim
                                              ▼
                                         Maskinporten ──► token
                                              │
                                         Gravitee ──Bearer-token──► NAV
```

Appen snakker aldri med Maskinporten, og det ligger ingen privatnøkkel på serveren. Den sender bare en
API-nøkkel og orgnr-et den spør for.

Du trenger:

- **IntArk med `/maskinporten`.** Token-API-et som signerer med institusjonens Maskinporten-nøkkel. Du endrer
  det i steg 8 og legger til et nytt API ved siden av.
- **En Maskinporten-klient** som institusjonen eier, i Digdirs Samarbeidsportal.
- **Personer med de riktige rollene**: en som kan godta vilkår for institusjonen, en som administrerer
  Maskinporten og IntArk, og en tilgangsstyrer i Altinn (se ansvarskartet i steg 2).
- **En Linux-server** med PHP 8.2 eller nyere, Composer, cron og ssh-tilgang fra der du deployer.
- **En filressurs** (SMB/CIFS eller NFS) montert på serveren, der PDF-ene skal ligge.
- **Et navne-endepunkt** som gir juridisk navn per fødselsnummer, fra HR-systemet. NAVs dokumenter har bare
  fødselsnummeret, og filnavnene skal ha navn. Se [navne-api.md](navne-api.md).

## 2. Begrepene kort, og hvem som gjør hva

**Maskinporten-klient.** En maskinidentitet i Digdirs Samarbeidsportal: en `client_id` (UUID), en offentlig
nøkkel Maskinporten stoler på, en liste med scopes, og en eier (institusjonens orgnr). Test og prod er to
separate klienter i to separate portaler.

**Scope.** En tilgang API-eieren definerer. NAVs scopes sier bare at klienten får kalle API-et, ikke hvilke
organisasjoners data den får lese.

**Altinn-ressurs.** NAV har registrert hver dokumenttype som en ressurs i Altinn, for eksempel
`nav_sykepenger_soeknad`. Ressursene styrer hvilke dokumenter en organisasjon har gitt tilgang til.
**Tilgangspakke** er en samling ressurser; sykepenger-ressursene ligger i
`lonn-personopplysninger-saerlig-kategori`.

**System.** En oppføring i Altinns systemregister: «programmet X, laget av leverandør Y, bruker
Maskinporten-klient Z og trenger disse rettighetene». Den som eier klienten registrerer systemet og er
dermed **leverandør** i Altinn og i NAVs vilkår. Her er institusjonen både leverandør og arbeidsgiver.

**Systembruker / systemtilgang.** Når en organisasjon godkjenner systemet i Altinn, får den en systembruker:
en «bruker» uten person bak, knyttet til systemet, med rettighetene systemet ba om. Altinn-portalen kaller
den *systemtilgang*. Én systembruker på det overordnede orgnr-et dekker underenhetene rett under.

**Hvorfor et vanlig token ikke holder.** Et vanlig token fra `/maskinporten` har bare `scope` og `consumer`.
Alle tre NAV-API-ene avviser et token uten claimet `authorization_details` (systembrukeren) med 401, før de
ser på noe annet. Deretter spør NAV Altinn om systembrukeren har ressursen for orgnr-et i *kallet*. Derfor
må gatewayen be Maskinporten om et token med systembruker-claim. INN leste dette i NAVs kildekode (november
2026): sykepenger `RequiredClaims`, foreldrepenger/k9 `AuthTjeneste` (`UGYLDIG_TOKEN`).

To regler til fra NAVs kode:

- **Ett scope per token.** NAV sammenligner hele `scope`-claimet med sitt eget scope. Et token med to scopes
  gir 401. Gravitee ber om ett scope per rute.
- **Ingen Altinn-veksling.** NAV tar Maskinporten-tokenet direkte. Veksling til Altinn-token brukes bare
  under oppsettet, mot systemregisteret (steg 6).

### Ansvarskart

| Steg | Hvem | Hva |
|---|---|---|
| 3 Forarbeid | HR/lønn og IT | Orgnr-liste, overordnet orgnr, hvem som har hvilke Altinn-roller |
| 4 NAV-vilkår | Den som kan binde institusjonen (arbeidsgiversiden) | Godta vilkårene, melde kontaktperson til NAV |
| 5 Maskinporten | IntArk/plattform | Klient, scopes, nøkkel |
| 6 Altinn-system | IntArk/plattform | Registrere systemet, én gang |
| 7 Systembruker | Plattform ber om, tilgangsstyrer i Altinn godkjenner | Én systemtilgang på overordnet orgnr |
| 8 Gravitee | IntArk/plattform | Endre `/maskinporten`, importere NAV-API-et, API-nøkkel til appen |
| 9 Navne-endepunkt | Eier av HR-systemet / integrasjon | Endepunkt for navn per fødselsnummer |
| 10 Server | Drift | Server, filressurs, `.env`, cron, deploy |
| 11 Verifisere | Drift og plattform, HR ser over resultatet | Røyktest, første kjøring |

Steg 5–8 gjør institusjonen selv. Ingen utenfor må gjøre noe, bortsett fra at Digdir må gi Altinn-scopene i
steg 5 hvis klienten mangler dem.

## 3. Forarbeid

Samle dette før du begynner:

- [ ] **Orgnr-ene som skal arkiveres.** Typisk alle underenhetene (campusene). Sammenlign med listen det gamle
  skriptet brukte, hvis dere hadde det. Disse går i `ORG_NUMBERS` (steg 10) og på gatewayens orgnr-liste
  (steg 8).
- [ ] **Det overordnede orgnr-et.** Orgleddet eller hovedenheten underenhetene ligger rett under. Slå opp i
  Enhetsregisteret (brreg.no). Systembrukeren skal stå her (steg 7).
- [ ] **Krav: én systembruker skal dekke alle orgnr-ene.** Det betyr at alle underenhetene må ligge rett under
  det overordnede orgnr-et. INN: orgleddet har åtte underenheter rett under seg, uten nivåer imellom, og det
  er det tilfellet NAVs dokumentasjon («Systembruker for eget system på orgledd») og INNs test dekker. Har dere
  en annen struktur, må dere sjekke den selv i steg 11. Flere systembrukere støttes ikke av oppsettet her.
- [ ] **Hvem eier Maskinporten-klienten.** Orgnr-et klienten er registrert på (Samarbeidsportalen viser det;
  et token viser det som `consumer.ID`). Det blir `vendor` i steg 6.
- [ ] **Hvem er tilgangsstyrer** på det overordnede orgnr-et i Altinn og har selv tilgangspakken
  `lonn-personopplysninger-saerlig-kategori` (eller de fem ressursene i steg 6). Den personen godkjenner i
  steg 7. Altinn 2-roller holder ikke lenger (NAV fjernet dem 2026-12-01).
- [ ] **Kontaktperson til NAV**: navn og e-post (steg 4).
- [ ] **Hvem drifter IntArk-instansen** og har tilgang til Samarbeidsportalen.

**Sjekk:** du har en liste med orgnr, ett overordnet orgnr, og navn på personene over.

## 4. NAV: godta vilkårene og meld fra

**Hvem:** den som kan binde institusjonen. Institusjonen er både «leverandør» (eier klienten) og
«arbeidsgiver/virksomhet» i vilkårenes forstand, og godtar begge sett.

1. Les og godta **NAVs bruksvilkår for LPS-API-ene** (INN leste versjon 1.0, sist endret 29.09.2025). De ligger
   i NAVs dokumentasjon for API-ene (`navikt/sykepenger-im-lps-api` på GitHub).
2. Godta **Digdirs bruksvilkår for sluttbrukersystemleverandører i Altinn**:
   <https://samarbeid.digdir.no/altinn/bruksvilkar-sluttbrukersystemleverandorer-i-altinn/3002>. NAVs vilkår
   krever det.
3. **Send kontaktinformasjon til NAV.** Ellers regnes vilkårene som ikke oppfylt.
   - sykepenger: `nav.prosjekt.2.inntektsmelding@nav.no`
   - foreldrepenger og svangerskapspenger: `nav.familie.inntektsmelding@nav.no`
   - k9 (pleie-, omsorgs- og opplæringspenger): Team Sykdom i Familien, som eier `k9-inntektsmelding-api`
     (INN fant ingen egen e-postadresse; spør via en av adressene over).

   Ta med institusjonens navn og orgnr, kontaktpersonens navn og e-post, hvilke API-er dere skal bruke, og at
   dere bruker et eget system for egne virksomheter (bare lesing).
4. **Før første kall mot NAVs produksjon** (steg 11): gi beskjed til `nav.prosjekt.2.inntektsmelding@nav.no`.
   Det kreves bare første gang, ikke per virksomhet.

Vilkårene hindrer ikke ren nedlasting: API-ene er åpne for alle, formålet omfatter å hente søknader, og det
er ikke krav om å sende inn noe. Vilkårene har ingen grenser for lagring, oppbevaringstid eller hvor ofte man
henter.

**Hvor lang tid:** det er e-post og avkrysning, ingen godkjenning å vente på. INN noterte ikke svartid fra NAV.

**Sjekk:** dato for e-postene er notert, og NAV har ikke sagt nei.

## 5. Maskinporten-klient og scopes

**Hvem:** IntArk/plattform. **Hvor:** Samarbeidsportalen, selvbetjening:

| | Selvbetjening | Maskinporten (well-known) | Altinn |
|---|---|---|---|
| prod | <https://sjolvbetjening.samarbeid.digdir.no> | `https://maskinporten.no/.well-known/oauth-authorization-server` | `https://platform.altinn.no` |
| test | <https://sjolvbetjening.test.samarbeid.digdir.no> | `https://test.maskinporten.no/.well-known/oauth-authorization-server` | `https://platform.tt02.altinn.no` |

**Hvilken klient.** Enklest er klienten `/maskinporten` i IntArk allerede signerer for. Da ligger nøkkelen der
den skal, og NAV-planen i steg 8 trenger bare klient-ID-en. INN brukte sin eksisterende klient. Bruk samme
klient for godt: systemet i Altinn binder `clientId` (steg 6), så en ny klient senere betyr ny registrering og
ny systemtilgang.

Legg til disse seks scopene på **prod-klienten** (test er en egen klient; ingenting følger med):

| Scope | Brukes til | Hvordan |
|---|---|---|
| `nav:helseytelser/sykepenger` | Sykepengesøknader og inntektsmeldinger for sykepenger | Selvbetjening, åpent for alle |
| `nav:inntektsmelding/foreldrepenger` | Inntektsmeldinger for foreldrepenger og svangerskapspenger | Selvbetjening, åpent for alle |
| `nav:inntektsmelding/sif` | Inntektsmeldinger for pleie-, omsorgs- og opplæringspenger (k9) | Selvbetjening, åpent for alle |
| `altinn:authentication/systemregister.write` | Registrere systemet (steg 6) | Digdir må gi det til klient-eierens orgnr |
| `altinn:authentication/systemuser.request.write` | Be om systembrukeren (steg 7) | Digdir må gi det |
| `altinn:authentication/systemuser.request.read` | Lese forespørselen igjen (steg 7) | Digdir må gi det |

Ett scope per NAV-API dekker alle dokumenttypene der. Det gamle `nav:inntektsmelding/k9` finnes ikke lenger.
De tre Altinn-scopene brukes bare under oppsettet. Mangler de, be Digdir gi dem til klient-eierens orgnr i
prod (Altinn servicedesk, `servicedesk@altinn.no`).

Ikke bestill `altinn:authorization/authorize` (den bruker NAV selv), `altinn:events.subscribe` eller
`digdir:dialogporten`. Appen trenger dem ikke.

**Nøkkel.** Den private nøkkelen ligger i Generate JWT-steget i `/maskinporten`. Bytter dere nøkkel, må den
offentlige nøkkelen i Samarbeidsportalen og den private i Gravitee byttes samtidig, med samme `kid`. Avtal hvem
som gjør det og hvor ofte.

**Hvor lang tid:** NAV-scopene legger du til selv på minutter. INN hadde Altinn-scopene fra før, så vi vet
ikke hvor lang tid Digdir bruker.

**Sjekk:** når `.env.maskinporten` er laget (steg 6, punkt 2, med `MP_CLIENT_ID`), be om et token for hvert
scope:

```sh
docs/altinn/altinn.sh token nav:helseytelser/sykepenger
docs/altinn/altinn.sh token altinn:authentication/systemregister.write
```

Hvert kall skal gi et token med akkurat det scopet. `consumer.ID` er `0192:<orgnr-et som eier klienten>`;
noter det. `invalid_scope` betyr at scopet mangler på klienten i dette miljøet. INN bekreftet alle seks i prod
på denne måten.

## 6. Registrere systemet i Altinn

**Hvem:** IntArk/plattform, på vegne av klient-eieren. **Hvor:** Altinns API, med skriptet
`docs/altinn/altinn.sh`. Ingen nettside trengs. Én gang per miljø. Detaljer og alle kommandoer:
[altinn/README.md](altinn/README.md).

1. **Fyll inn `docs/altinn/system.json`.** Bytt ut plassholderne:
   - `SETT_INN_ORGNR`: orgnr-et som eier Maskinporten-klienten (`consumer.ID` fra steg 5, uten `0192:`).
     Står både i `id` og `vendor.ID`; Altinn krever at `id` starter med `<orgnr>_`.
   - `SETT_INN_KORTNAVN`: et navn tilgangsstyreren kjenner igjen, for eksempel institusjonens forkortelse.
     Navnet er det tilgangsstyreren leter etter i steg 7.
   - `SETT_INN_CLIENT_ID`: klient-ID-en (UUID) fra steg 5.

   La de fem rettighetene stå. Ta med k9 nå selv om dere ikke bruker den med en gang: en rettighet lagt til
   senere krever ny systemtilgang. Ressursene står eksplisitt; tilgangspakke trengs ikke for en systembruker
   på orgledd.
2. **Lag `.env.maskinporten`** i repo-rota (står i `.gitignore`):

   ```
   GATEWAY_URL=https://gw-<institusjon>.intark.uh-it.no
   GATEWAY_API_KEY=<nøkkel til en eksisterende plan på /maskinporten, ikke NAV-planen>
   ALTINN_PARTY_ORGNO=<overordnet orgnr fra steg 3>
   MP_CLIENT_ID=<klient-ID fra steg 5>
   ```

   `MP_CLIENT_ID` trengs til sjekken i steg 5, før `system.json` er fylt inn. Etterpå er standardverdien
   `clientId` fra `system.json`.

   Kjør fra en maskin som står på IP-listen til `/maskinporten`. Skriptet bruker POST. Får du 403 fra
   gatewayen, sjekk om maskinen gikk ut på IPv6 og bare IPv4-adressen står på listen.
3. **Kjør:**

   ```sh
   docs/altinn/altinn.sh exchange altinn:authentication/systemregister.write  # consumer = 0192:<klient-eier>
   docs/altinn/altinn.sh list-systems      # systemene dere har fra før
   docs/altinn/altinn.sh register-system   # HTTP 200
   docs/altinn/altinn.sh get-system        # viser systemet
   ```

   `list-systems` viser om klienten alt er bundet til et annet system (feilkode 4). Institusjonen kan ha andre
   systemer registrert fra før, med andre klienter; da registrerer du et nytt ved siden av.

**Feil:** Altinn svarer 400 med en liste `validationErrors`; kodene står i
[altinn/README.md](altinn/README.md#feilkoder-fra-altinn). HTTP 403 betyr at `consumer` i tokenet ikke er
`vendor`: feil klient eller feil orgnr i `system.json`.

**Hvor lang tid:** INN: noen minutter, samme dag som resten av steg 6–8.

**Sjekk:** `get-system` viser `<orgnr>_inntektsmelding-arkiv` med de fem ressursene og klient-ID-en, og
`isVisible: true`.

## 7. Be om og godkjenne systembrukeren

**Krav:** én systembruker, på det overordnede orgnr-et, som dekker alle orgnr-ene som skal arkiveres.
Institusjonen leser bare sine egne data («systemtilgang for egen virksomhet»), så det er ingen systembruker
per underenhet og ingen lenker til andre organisasjoner.

**Hvem:** plattform ber om den; en **tilgangsstyrer på det overordnede orgnr-et**, som selv har tilgangspakken
`lonn-personopplysninger-saerlig-kategori` eller de fem ressursene, godkjenner.

**Vei 1: forespørsel via API, godkjenning i portalen (INN gjorde dette).**

```sh
docs/altinn/altinn.sh request-systemuser   # HTTP 201; noter id og confirmUrl
```

Send `confirmUrl` til tilgangsstyreren. Lenken er låst til det overordnede orgnr-et. Tilgangsstyreren logger
inn, ser over rettighetene og godkjenner. Mangler vedkommende rettighetene, kan forespørselen eskaleres i
portalen til en som har dem. Forespørselen utløper etter 180 dager. Sender du forespørselen på nytt mens den
venter, får du samme forespørsel tilbake; etter godkjenning svarer Altinn `SystemUser_AlreadyExists`.

**Vei 2: bare i portalen.** Tilgangsstyreren logger inn på altinn.no, velger det overordnede orgnr-et (ikke en
underenhet), går til **Systemtilganger** → **Lag ny systemtilgang**, velger systemet (navnet fra steg 6) →
**Gå videre**, kontrollerer ressursene og trykker **Opprett systemtilgang**. Finner vedkommende ikke systemet, er steg 6
ikke gjort i dette miljøet, eller `isVisible` er `false`.

Det tar opptil 5 minutter før systemtilgangen virker.

**Systembrukerens UUID trengs ikke.** Token-forespørselen har bare orgnr-et:

```json
"authorization_details": [{
  "type": "urn:altinn:systemuser",
  "systemuser_org": { "authority": "iso6523-actorid-upis", "ID": "0192:<overordnet orgnr>" }
}]
```

Maskinporten finner selv `systemuser_id` og `system_id` ut fra klienten og orgnr-et, og legger dem i tokenet.
`externalRef` trengs bare hvis én organisasjon har flere systembrukere for samme system. NAV-planen i steg 8
bygger dette claimet med orgnr-et som fast verdi. Appen sender `X-Org-Nr` per underenhet, men det brukes bare
mot gatewayens orgnr-liste og av NAV, ikke i tokenet.

**Hvor lang tid:** INN: forespørselen og godkjenningen samme dag. Det tar tid å finne riktig
tilgangsstyrer med riktige rettigheter; gjør det i forarbeidet.

**Sjekk:**

```sh
docs/altinn/altinn.sh get-request <id>   # status: Accepted
docs/altinn/altinn.sh list-systemusers   # én systembruker, reporteeOrgNo = overordnet orgnr, userType standard
```

Om den dekker underenhetene, ser du først i steg 11.

## 8. Gravitee

**Hvem:** IntArk/plattform. Tre deler: (a) endre det eksisterende `/maskinporten`, (b) importere NAV-API-et,
(c) gi appen en API-nøkkel. Referanse for filene, skriptene og rettelsene: [gravitee/README.md](gravitee/README.md).

**INN:** alt i dette steget ble gjort på én arbeidsdag, inkludert migrering til v4 og test. Skriptene og
eksportene var forberedt på forhånd.

### 8a. Endre `/maskinporten`

`/maskinporten` følger som regel Sikts oppskrift «Maskinporten som token-tjeneste i Gravitee» (docs.sikt.no),
og andre integrasjoner bruker det også. Endringene under holder abonnementene og API-nøklene
deres, men tre ting merkes for dem: et kall uten nøyaktig én `iss`- og én `scope`-header får 400 fra gatewayen
i stedet for en feil fra Maskinporten; GET virker (ga 405 før) og caches i 90 sekunder; POST er som før.

Først: finn ut hvilket format API-et har. Eksporter det (konsollet: API-et → eksport) og se i fila:

- `"gravitee": "2.0.0"` øverst: **v2-definisjon**, slik IntArks `/maskinporten` var hos INN før endringen. Du
  kan la skriptet gjøre endringene (vei A) eller gjøre dem for hånd (vei B).
- `"api": { "definitionVersion": "V4", … }`: **v4**. Skriptet leser ikke v4. Gjør endringene for hånd (vei B)
  og sammenlign med `docs/gravitee/eksempel/maskinporten-prod.json`, som er INNs `/maskinporten` etter
  endringen og migreringen, anonymisert.

Eksporten inneholder den private nøkkelen. Legg den utenfor git, med lesetilgang bare for deg, og slett den
etterpå.

**Vei A: med skriptet (v2-eksport).**

```sh
python3 -I docs/gravitee/build_maskinporten.py ~/mp-prod-eksport.json ~/mp-prod-oppdatering.json \
    --client-id <klient-ID fra steg 5> --systembruker-orgnr <overordnet orgnr> --id-seed <institusjon>-maskinporten-prod-
```

- Med ekte nøkkel nekter skriptet å skrive inn i et git-repo, og ut-fila blir 0600.
- `--id-seed` gir NAV-planen og flytene faste ID-er. Bruk samme verdi hver gang, så en ny bygging gir samme
  ID-er.
- Kjør skriptet **én gang per eksport**, alltid på en eksport *uten* NAV-plan. Det legger til NAV-planen uten
  å sjekke om den finnes, så en eksport som alt har den, gir to NAV-planer.
- En eksport fra `/test/maskinporten` (audience `test.maskinporten.no`) får rettelsene, men ingen NAV-plan.

Importer resultatet som **oppdatering** av det eksisterende API-et (API-et → import/oppdater fra fil), ikke som
nytt API. Planene beholder ID-ene sine, så abonnementene overlever. Fortsett med «Til slutt» under.

**Vei B: for hånd i konsollet.** Navnene på menyene kan variere med Gravitee-versjonen. Sammenlign hvert punkt
med `docs/gravitee/eksempel/maskinporten-prod.json` (v4) eller `maskinporten-prod-oppdatering.json` (v2).

1. **Egenskaper (properties):** legg til `nav_client_id` = klient-ID-en fra steg 5 og `systembruker_orgnr` =
   det overordnede orgnr-et.
2. **Hovedflyten** (INN kalte den «Hent token»), i denne rekkefølgen:
   1. IP-filteret som før. Listen må slippe inn gatewayen selv (NAV-API-ets token-kall kommer derfra) og
      maskinen du kjører `altinn.sh` fra, også IPv6-adressen hvis den har en.
   2. Ny **Request Validation**, status 400, regel `^true$` på
      `{#request.headers['iss'] != null && #request.headers['iss'].size() == 1 && #request.headers['scope'] != null && #request.headers['scope'].size() == 1}`.
   3. **Generate JWT**: `issuer` = `{#request.headers['iss'][0]}` (med anførselstegn og `[0]`). Under custom
      claims: behold `scope` = `{#request.headers['scope'][0]}` og legg til `authorization_details` =
      `{#context.attributes['mpRarList']}`. Nøkkel, `kid` og audience står som før.
   4. Ny **Override HTTP Method**: POST. Slett den separate flyten «Overwrite from get to post request»; med
      BEST_MATCH kjører den aldri, og GET gir 405 fra Maskinporten.
   5. Assign content og Transform Query Parameters som før.
   6. **Transform Headers**: fjern også `scope` (i tillegg til `iss` og `X-Gravitee-Api-Key`).
3. **Hver eksisterende plan:** legg inn **Assign Attributes** før Cache, med attributtet `mpCacheKey` =
   `<plannavn>|{#request.headers['iss']}|{#request.headers['scope']}`. Sett Cache-nøkkelen til
   `{#context.attributes['mpCacheKey']}`, levetid 90 sekunder, metoder bare GET.
4. **Ny plan «NAV inntektsmelding plan»** (API-nøkkel, manuell godkjenning). Flyten:
   1. Request Validation, status 400, regel `^true$` på
      `{#request.headers['scope'] != null && #request.headers['scope'].size() == 1 && #request.headers['scope'][0].matches('^(nav:helseytelser/sykepenger|nav:inntektsmelding/foreldrepenger|nav:inntektsmelding/sif)$')}`.
   2. Transform Headers: legg til `iss` = `{#properties['nav_client_id']}`. Den som kaller, kan ikke velge
      klient.
   3. Tre Assign Attributes etter hverandre. Gravitees uttrykksmotor tåler bare ett nivå med nøstede `{}`;
      skrevet som ett uttrykk blir claimet stille en streng, og tokenet mangler systembrukeren.
      - `mpSysOrg` = `{({'authority':'iso6523-actorid-upis','ID':'0192:' + #properties['systembruker_orgnr']})}`
      - `mpRar` = `{({'type':'urn:altinn:systemuser','systemuser_org':#context.attributes['mpSysOrg']})}`
      - `mpRarList` = `{({true ? #context.attributes['mpRar'] : null})}`
   4. Assign Attributes `mpCacheKey` = `NAV inntektsmelding plan|{#request.headers['iss']}|{#request.headers['scope']}`
      og Cache med nøkkel `{#context.attributes['mpCacheKey']}`, 90 sekunder, metoder GET og POST.

   Claimet legges på i hovedflyten (punkt 2.3), men attributtet settes bare i NAV-planen. For de andre planene
   er det tomt, og Generate JWT utelater da claimet.
5. **Endepunktet** mot `https://maskinporten.no/token`: slå på sjekk av vertsnavn (hostname verifier).
6. **Logging:** av.

**Til slutt (begge veier).** INN migrerte `/maskinporten` til native v4 etter oppdateringen: slå på
v4-emulering, test, og kjør «Migrate to V4» i konsollet. Lagre API-et én gang etter migreringen før du
eksporterer det: hos INN manglet hovedflyten (`flows: []`) i en eksport tatt rett etter migreringen. Deploy.

Lag så en applikasjon for NAV-API-et (for eksempel «NAV Inntektsmeldinger»), abonner den på «NAV inntektsmelding
plan», godkjenn, og ta vare på API-nøkkelen. Den skal inn i NAV-API-et i 8b.

**Sjekk:** med nøkkelen på NAV-planen, be om et token slik NAV-API-et gjør. Skriptet sender sin egen
`iss`-header (`MP_CLIENT_ID`), men NAV-planen overskriver den med `nav_client_id`:

```sh
GATEWAY_API_KEY=<nøkkel på NAV-planen> docs/altinn/altinn.sh token nav:helseytelser/sykepenger
```

Skriptet viser de dekodede claimene. Kontroller:

- `authorization_details` er en **liste**, med `systemuser_org.ID` = `0192:<overordnet orgnr>`, og
  `systemuser_id` og `system_id` er fylt inn av Maskinporten. Mangler de to, er systemtilgangen i steg 7 ikke
  aktiv ennå (vent 5 minutter). Er `authorization_details` en streng, er uttrykkene i punkt 4.3 slått sammen.
- `scope` har én verdi.
- Et annet scope enn de tre NAV-scopene gir 400.
- Med nøkkelen til en annen plan mangler `authorization_details`.

Lim aldri et prod-token inn i en dekoder på nettet.

### 8b. Importere NAV-API-et

Eksporten `docs/gravitee/eksempel/nav-inntektsmeldinger.json` er INNs NAV-API, anonymisert. Den er en
v2-definisjon som kjører med v4-emulering, kontekststi `/nav/`.

1. **Sett inn gateway-adressen** i token-kallene:

   ```sh
   python3 -I docs/gravitee/build_export.py docs/gravitee/eksempel/nav-inntektsmeldinger.json ~/nav-api.json \
       --gateway https://gw-<institusjon>.intark.uh-it.no
   ```

   Det eneste skriptet endrer i eksempelfila, er de seks callout-URL-ene (`…/maskinporten` og
   `…/test/maskinporten`). Du kan også rette dem i konsollet etter importen.
2. **Importer** fila som nytt API. (INN importerte som oppdatering fordi API-et fantes fra før.)
3. **Fyll inn egenskapene**, som står som `SETT_INN`:

   | Egenskap | Verdi |
   |---|---|
   | `maskinporten_prod_api_token` | API-nøkkelen fra abonnementet på «NAV inntektsmelding plan» (8a) |
   | `maskinporten_test_api_token` | La stå som `SETT_INN`, med mindre dere har satt opp test (under) |
   | `inntektsmelding_orgnr_prod` | Orgnr-ene fra steg 3, kommaseparert uten mellomrom |
   | `inntektsmelding_orgnr_test` | Orgnr for test, eller la stå |

   Nøkkelfeltene er merket krypterbare, så Gravitee krypterer dem når API-et lagres. En ny import overskriver
   egenskapene; lim inn nøklene på nytt etterpå. Har en nøkkel stått i klartekst i en eksport, bør den byttes.
4. **Deploy** API-et.

Det eksporten gjør:

| | |
|---|---|
| Ruter | `/nav/sykepenger`, `/nav/fp`, `/nav/k9` mot NAVs prod, `/nav/test/…` mot NAVs dev-miljø |
| Plan | «Lesetilgang» (API-nøkkel). Slipper bare gjennom de 28 kallene appen gjør; alle kall som sender inn data til NAV, gir 403 eller 405 |
| Orgnr | `X-Org-Nr` må være ett orgnr på listen for miljøet, ellers 403. Headeren går ikke videre til NAV |
| Token | Kall til `/maskinporten` med nøkkelen og ett scope per rute; feiler det, svarer gatewayen 502 «Kunne ikke hente Maskinporten-token» |
| Sti | Bare bokstaver, sifre, `/`, `-` og `_`; ellers 400 |
| Logging | Av |

**Test-rutene.** INN satte bare opp prod. Test krever en NAV-plan på `/test/maskinporten`, en test-klient med
egne scopes, og en systembruker i tt02 (Altinns testmiljø) for en syntetisk testorganisasjon. Uten det gir
`/nav/test/…` 502. Testdata hos NAV lages med Dolly (`https://dolly.ekstern.dev.nav.no`).

### 8c. API-nøkkel til appen

Lag en applikasjon for arkivappen, abonner den på planen «Lesetilgang» i NAV-API-et, og godkjenn. Nøkkelen går
i `GATEWAY_API_KEY` (steg 10). Den sendes som `X-Gravitee-Api-Key`, derfor må `GATEWAY_BASE_URL` være https.

**Sjekk:** røyktesten i steg 11.

## 9. Navne-endepunkt

Appen slår opp juridisk navn per fødselsnummer i et HTTP-endepunkt institusjonen selv lager, typisk foran
HR-systemet. Kontrakten, feilhåndteringen og et eksempel på oppsett i Gravitee står i
[navne-api.md](navne-api.md).

Uten navne-endepunkt stopper kjøringen. `NAMES_OPTIONAL=true` lar den kjøre, men da får alle filene navnet
`Ukjent_<kode>`, og det kan ikke rettes senere uten å flytte filene for hånd.

**Sjekk:** et kall med et kjent fødselsnummer gir navnet tilbake (se eksempelet i navne-api.md).

## 10. Server

### Programvare

- PHP 8.2 eller nyere (CLI) med `pdo_sqlite`, `mbstring`, `dom`, `iconv` og `json`; `curl` anbefales.
- Composer. Deploy-skriptet kjører `composer install --no-dev` på serveren, så den må nå Packagist.
- cron, logrotate, `flock` og `findmnt` (util-linux).
- `jq` og `curl` på maskinen du kjører `altinn.sh` fra.

Sjekk: `php -v` og `php -m`.

### Filressursen

Monter delingen PDF-ene skal ligge på, for eksempel CIFS i `/etc/fstab` med en credentials-fil, eller NFS.
Nattjobben nekter å kjøre hvis den ikke er montert, så appen aldri skriver til lokal disk ved en feil.

**State-databasen skal ligge på lokal disk, aldri på delingen.** SQLite på en nettverksdeling kan miste låser
og bli korrupt, og det er state-databasen som hindrer dubletter.

### Mapper på serveren

Deploy-skriptet bruker denne strukturen under `/opt/inntektsmelding`. Bruk den stien: nattjobben og
loggroteringen forutsetter den.

| Sti | Innhold |
|---|---|
| `releases/<sha>` | én utgave per deploy |
| `current` | lenke til utgaven som kjører |
| `shared/.env` | innstillinger og hemmeligheter (0600, root), lenket inn i hver utgave |
| `var/state.sqlite3` | state-databasen: cursorer og hva som er arkivert |
| `var/backup/` | kopi av state-databasen etter hver kjøring, de 14 nyeste |
| `var/log/run.log` | kjøringsloggen |

Lag `shared/.env` før første deploy; deploy stopper hvis den mangler:

```sh
install -d -m 0700 /opt/inntektsmelding/shared /opt/inntektsmelding/var
install -m 0600 /dev/null /opt/inntektsmelding/shared/.env
```

### `.env`

Fyll inn `/opt/inntektsmelding/shared/.env` (lenket inn som `.env` i hver utgave) etter malen
[`.env.example`](../.env.example). Appen leser innstillingene fra `.env` i utgavens mappe. Ikke stol på
miljøvariabler: om de når appen, avhenger av `variables_order` i php.ini, og en verdi i miljøet vinner da over
`.env`. Verdier med mellomrom må stå i anførselstegn.

| Innstilling | Påkrevd | Beskrivelse |
|---|---|---|
| `GATEWAY_BASE_URL` | ja | `https://gw-<institusjon>.intark.uh-it.no/nav` (prod) eller `…/nav/test`. Må være https. Appen legger på `/sykepenger`, `/fp` og `/k9` |
| `GATEWAY_API_KEY` | ja | Nøkkelen fra planen «Lesetilgang» (8c) |
| `ORG_NUMBERS` | i praksis | Orgnr-ene det arkiveres for, kommaseparert. Samme liste som `inntektsmelding_orgnr_prod` i gatewayen. Tom liste: ingenting hentes |
| `ORG_NAMES` | nei | Virksomhetsnavn i inntektsmelding-PDF-ene: `orgnr=Navn;orgnr=Navn`, i anførselstegn når navnene har mellomrom: `ORG_NAMES="999999999=UNIVERSITETET I EKSEMPEL;888888888=EKSEMPEL CAMPUS NORD"`. En feil oppføring (ikke 9 sifre, mangler `=`, dobbelt orgnr) stopper kjøringen med oppføringen i meldingen. Orgnr uten navn vises som bare orgnr, og kjøringen advarer om dem ved start |
| `STORAGE_ROOT` | ja | Mappen PDF-ene arkiveres i, på den monterte delingen |
| `STATE_DB_PATH` | ja | SQLite-fila, på lokal disk: `/opt/inntektsmelding/var/state.sqlite3` |
| `ARCHIVE_FROM` | ja | Første dato som arkiveres, `ÅÅÅÅ-MM-DD`. Ingen standardverdi. Se steg 11 |
| `NAME_API_URL` | ja* | Hele URL-en til navne-endepunktet, https |
| `NAME_API_TOKEN` | ja* | Bearer-tokenet til navne-endepunktet |
| `NAMES_OPTIONAL` | nei | `true` lar kjøringen gå uten navne-endepunkt; alle får `Ukjent_`-navn. Standard `false` |
| `SYKEPENGER_ENABLED` | nei | `false` slår av kilden. Standard `true` |
| `FORELDREPENGER_ENABLED` | nei | Som over, for foreldrepenger og svangerskapspenger |
| `K9_ENABLED` | nei | Som over, for pleie-, omsorgs- og opplæringspenger |

\* Påkrevd med mindre `NAMES_OPTIONAL=true`. `NAME_API_URL` er påkrevd når `NAME_API_TOKEN` er satt.

Eldre innstillinger: `MASKINPORTEN_*`, `K9_SCOPE`, `SYKEPENGER_BASE_URL`, `FORELDREPENGER_BASE_URL`,
`K9_BASE_URL` og `SYSTEMBRUKER_MAP` ignoreres med en advarsel. `INN_API_URL`, `INN_API_TOKEN` og `BAM_*`
stopper kjøringen (se [CHANGELOG.md](../CHANGELOG.md)).

### Deploy

Fra en maskin med repoet og ssh-tilgang til serveren som root:

```sh
deploy/deploy.sh --host root@<server> --ref v3.0.0 --dry-run   # viser kommandoene
deploy/deploy.sh --host root@<server> --ref v3.0.0
deploy/deploy.sh --host root@<server> rollback                 # tilbake til forrige utgave
```

`DEPLOY_HOST=root@<server>` i miljøet virker også; `--host` vinner. Det finnes ingen standardvert. Commiten
sendes som `git archive` over ssh, så serveren trenger ikke tilgang til GitHub. Skriptet installerer
avhengighetene, sjekker alle PHP-filer med `php -l`, og flytter `current` først når alt gikk bra. De fem
nyeste utgavene beholdes. Ikke deploy mens nattjobben går.

### Cron og logrotate

```sh
install -m 0644 deploy/cron.d/inntektsmelding /etc/cron.d/inntektsmelding
install -m 0644 deploy/logrotate.d/inntektsmelding /etc/logrotate.d/inntektsmelding
```

Rediger `/etc/cron.d/inntektsmelding`:

- `MAILTO`: adressen som skal få advarsler og feil. En vanlig natt skriver ingenting, så det kommer ingen
  e-post.
- `ARCHIVER_SHARE`: monteringspunktet til delingen (nøyaktig det `findmnt` viser). `STORAGE_ROOT` ligger på
  eller under det.
- `ARCHIVER_SHARE_FSTYPE`: filsystemtypen, hvis den ikke er `cifs` (for eksempel `nfs4`).

Jobben kjører kl. 01:00 som root. Vent med å installere cron-fila til første kjøring er gjort (steg 11).

### Nattjobben

`deploy/run-archiver.sh` stopper med en melding og en exit-kode:

| Exit | Betyr | Gjør |
|---|---|---|
| 0 | alt gikk bra | – |
| 1 | noe feilet (NAV, gatewayen, navne-endepunktet, en PDF) | les `[ERROR]`-linjene; cursorene står, neste natt tar resten |
| 3 | delingen er ikke montert, eller `ARCHIVER_SHARE` mangler | sjekk `findmnt <ARCHIVER_SHARE>`; neste natt prøver igjen |
| 4 | en kjøring går allerede, eller låsfila kan ikke åpnes | vent; sjekk `run.log` |
| 5 | state-databasen mangler, er tom eller kan ikke leses | gjenopprett (under). Bruk ikke `--allow-empty-state` på et arkiv som har filer |
| 6 | feil i konfigurasjonen: `.env` kan ikke leses (for eksempel en verdi med mellomrom uten anførselstegn), eller en innstilling mangler, er utgått eller ugyldig | les meldingen, som navngir innstillingen; rett `.env` og kjør for hånd |

**Kjøre for hånd.** `ARCHIVER_SHARE` (og eventuelt `ARCHIVER_SHARE_FSTYPE`) settes bare i cron-fila. Når du
kjører skriptet selv, må du sette dem på kommandolinjen, ellers stopper det med exit 3:

```sh
ARCHIVER_SHARE=<monteringspunkt> /opt/inntektsmelding/current/deploy/run-archiver.sh
ARCHIVER_SHARE=<monteringspunkt> ARCHIVER_SHARE_FSTYPE=nfs4 /opt/inntektsmelding/current/deploy/run-archiver.sh  # NFS
```

Pause: kommenter ut linjen i `/etc/cron.d/inntektsmelding`; neste kjøring henter det som kom i mellomtiden.

**Gjenopprette state-databasen.** Uten den henter neste kjøring alt fra `ARCHIVE_FROM` på nytt.

```sh
sed -i 's/^0 1/#0 1/' /etc/cron.d/inntektsmelding                     # pause
ls -1t /opt/inntektsmelding/var/backup | head -3                       # nyeste kopi
install -m 0600 /opt/inntektsmelding/var/backup/<nyeste> /opt/inntektsmelding/var/state.sqlite3
XDEBUG_MODE=off php /opt/inntektsmelding/current/bin/state-count.php   # > 0
ARCHIVER_SHARE=<monteringspunkt> /opt/inntektsmelding/current/deploy/run-archiver.sh   # henter det som kom etter kopien
sed -i 's/^#0 1/0 1/' /etc/cron.d/inntektsmelding                     # på igjen
```

Dokumenter arkivert etter kopien skrives på nytt til samme filnavn: samme innhold, ingen dublett.

## 11. Verifisere og første kjøring

### Røyktest

Gi beskjed til NAV først (steg 4, punkt 4). Så, på serveren:

```sh
cd /opt/inntektsmelding/current && XDEBUG_MODE=off php bin/smoke-gateway.php            # alle i ORG_NUMBERS
cd /opt/inntektsmelding/current && XDEBUG_MODE=off php bin/smoke-gateway.php <orgnr>    # bare ett
```

Ett listekall per orgnr og kilde. Skriptet viser HTTP-status og antall rader, aldri innholdet. Alle linjer skal
ha 200. Det er også den praktiske testen av at systembrukeren dekker hver underenhet.

| Status | Betyr |
|---|---|
| 200 | Alt virker |
| 401 | Feil `GATEWAY_API_KEY`, eller NAV avviste tokenet (mangler systembruker-claimet) |
| 401 for én underenhet, 200 for en annen | Systembrukeren dekker ikke den underenheten. Sjekk at den står rett under det overordnede orgnr-et |
| 403 | Orgnr-et står ikke på gatewayens liste, eller stien er ikke tillatt |
| 502 | Gatewayen fikk ikke token: feil `maskinporten_prod_api_token`, eller systemtilgangen er ikke aktiv. Mot `…/nav/test` er 502 ventet uten NAV-plan på `/test/maskinporten` |

INN fikk 200 for alle underenhetene og kildene samme dag som steg 6–8.

To kontroller av gatewayen til, med nøkkelen fra 8c:

```sh
KEY=<nøkkel>; GW=https://gw-<institusjon>.intark.uh-it.no/nav
# Innsending er sperret: 403 eller 405
curl -sS -o /dev/null -w '%{http_code}\n' -X POST -H "X-Gravitee-Api-Key: $KEY" -H "X-Org-Nr: <orgnr>" \
     -H 'Content-Type: application/json' -d '{}' "$GW/sykepenger/v1/inntektsmelding"
# Orgnr som ikke står på listen: 403
curl -sS -o /dev/null -w '%{http_code}\n' -X POST -H "X-Gravitee-Api-Key: $KEY" -H "X-Org-Nr: 999999999" \
     -H 'Content-Type: application/json' -d '{}' "$GW/sykepenger/v1/inntektsmeldinger"
```

### Velge `ARCHIVE_FROM`

`ARCHIVE_FROM` er første dag som arkiveres, målt på NAVs mottakstid (`mottatTid` for søknader, `innsendtTid`
for inntektsmeldinger). Eldre dokumenter hoppes over før PDF-en hentes. Dokumenter uten lesbar tid arkiveres
heller enn å forsvinne. NAVs API-er kan ha dokumenter flere år tilbake.

- **Dere hadde det gamle Altinn 2-skriptet:** velg en dato der det gamle arkivet er komplett før. Dokumenter
  fra og med datoen som alt ligger på delingen, føres inn som arkivert før første kjøring
  ([cutover.md](cutover.md)). INN valgte 1. januar i året det gamle skriptet stoppet.
- **Dere starter et nytt arkiv:** velg dagen arkivet skal begynne, for eksempel 1. januar i år.

Velg datoen før første kjøring. Cursorene går forbi dokumentene som hoppes over, så å flytte datoen bakover
senere henter dem ikke.

### Første kjøring

Gjør den for hånd, uten cron:

1. Kommer dere fra det gamle skriptet: gjør [cutover.md](cutover.md) først.
2. Nytt arkiv: state-databasen er tom, og nattjobben nekter å kjøre på en tom database (exit 5). Kjør første
   gang med flagget som tillater det:

   ```sh
   ARCHIVER_SHARE=<monteringspunkt> /opt/inntektsmelding/current/deploy/run-archiver.sh --allow-empty-state
   ```

   Bruk flagget bare denne ene gangen. Er delingen ikke CIFS, sett også `ARCHIVER_SHARE_FSTYPE` (steg 10,
   «Kjøre for hånd»).

   Arkiverte kjøringen ingenting (NAV har ennå ingen dokumenter fra og med `ARCHIVE_FROM`), er
   state-databasen fortsatt tom, og nattjobben stopper med exit 5 hver natt. Da er det riktig å kjøre med
   flagget igjen, for hånd, så lenge `run.log` viser `rc=0` og appen ikke har lagt filer på delingen. Vent med
   cron-fila til `bin/state-count.php` viser mer enn 0.
3. Se over resultatet:
   - `run.log` har en start- og sluttlinje, og `rc=0`.
   - PDF-ene ligger i `NAV <år>/00 Sykepenger`, `00 Foreldrepenger` og `00 Annet`, og importloggen i
     `NAV <år>/00 Altinn API/Importlogg.txt`.
   - Ingen filer heter `Ukjent_…` (da manglet navnet; se steg 9).
   - `XDEBUG_MODE=off php bin/state-count.php` viser antall arkiverte dokumenter.
   - La HR se gjennom et utvalg PDF-er.
4. Kjør én gang til. Den skal ikke gi nye filer.
5. Installer cron-fila (steg 10).

## 12. Fra det gamle Altinn 2-skriptet

Mappene og filnavnene er de samme som i det gamle skriptet, så det nye arkivet fortsetter det gamle. Det som
gjenstår, er å unngå dubletter av dokumenter fra perioden begge dekker. Fremgangsmåten (prøvekjøring, liste fra
NAV, matching mot det gamle arkivet, seed av state-databasen) står i [cutover.md](cutover.md).

Uten det gamle skriptet hopper du over dette og lar `ARCHIVE_FROM` avgjøre hvor arkivet starter.

## 13. Feilsøking

| Symptom | Sannsynlig årsak |
|---|---|
| Maskinporten-feil, ingen token, på NAV-planen | Systemtilgangen (steg 7) er ikke opprettet, eller de 5 minuttene har ikke gått |
| Maskinporten `invalid_scope` | Scopet mangler på klienten i dette miljøet (test og prod er separate) |
| Maskinporten `invalid_client` eller signaturfeil | Feil klient-ID for miljøet, eller nøkkelen i Generate JWT passer ikke med den offentlige nøkkelen på klienten |
| Token uten `systemuser_id` | `authorization_details` ble sendt som streng: uttrykkene i 8a punkt 4.3 er slått sammen |
| `/maskinporten` gir 405 | GET uten rettelsen i 8a punkt 2.4; bruk POST |
| `/maskinporten` gir 403 fra din maskin | IP-filteret: maskinen gikk ut på IPv6, eller adressen står ikke på listen |
| `/maskinporten` gir 400 | Ikke nøyaktig én `iss` og én `scope` (eller ikke et NAV-scope på NAV-planen) |
| Gateway 502 «Kunne ikke hente Maskinporten-token» | En av radene over, eller feil `maskinporten_prod_api_token` i NAV-API-et |
| NAV 401 | Tokenet mangler systembruker-claimet, eller har mer enn ett scope |
| NAV 401 `IKKE_TILGANG_ALTINN` / `IKKE_TILGANG_TIL_RESSURS` | Systembrukeren mangler ressursen for dette API-et; treffer det bare én underenhet, ligger den ikke rett under det overordnede orgnr-et |
| Gateway 403 «X-Org-Nr mangler eller er ikke tillatt» | Orgnr-et står ikke på `inntektsmelding_orgnr_*` for miljøet |
| Systemet finnes ikke i Altinn-portalen | Ikke registrert i dette miljøet, `isVisible` er `false`, eller feil miljø |
| Tilgangsstyreren kan ikke opprette systemtilgangen | Vedkommende har ikke selv rettighetene som deles ut (tilgangspakken eller ressursene) |
| Altinn 400 med `validationErrors` | Se [feilkodene](altinn/README.md#feilkoder-fra-altinn) |
| Import i Gravitee: «An error occurs while trying to JSON deserialize the API definition» | En endepunktgruppe og et endepunkt har samme navn |
| Eksport av v4-API mangler flytene | Tatt rett etter «Migrate to V4»; lagre API-et og eksporter på nytt |
| Kjøringen stopper: `name API refused the request (HTTP 401)` | Feil `NAME_API_TOKEN` eller `NAME_API_URL` ([navne-api.md](navne-api.md)) |
| Filer med `Ukjent_` i navnet | Navne-endepunktet svarte `null` for personen, eller `NAMES_OPTIONAL=true` uten endepunkt |
| `Missing required environment variable: …` | Innstillingen mangler i `.env` |
| `… is no longer used: renamed to …` | En gammel innstilling står i `.env`; se meldingen og [CHANGELOG.md](../CHANGELOG.md) |
| Nattjobben gir exit 3, 4, 5 eller 6 | Se tabellen i steg 10 |
