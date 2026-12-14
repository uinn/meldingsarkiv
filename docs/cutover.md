# Overgang fra det gamle Altinn 2-skriptet

For institusjoner som brukte det gamle Altinn 2-skriptet (grenen `altinn2` i dette repoet) til å laste ned
sykepengesøknader og inntektsmeldinger til en deling. Den nye appen bruker samme mapper og filnavn, så den
fortsetter i det gamle arkivet. Målet er å fylle hullet etter at det gamle skriptet stoppet, uten dubletter.

Starter dere et nytt arkiv, trenger dere ikke dette. Velg `ARCHIVE_FROM` ([oppsett.md](oppsett.md#velge-archive_from))
og kjør.

## Slik henger det sammen

- **`ARCHIVE_FROM`** (påkrevd, ingen standardverdi): dokumenter NAV mottok før denne datoen hoppes over før
  PDF-en hentes. Velg en dato der det gamle arkivet er komplett for alt som kom før. Mottakstid er `mottatTid`
  (søknad) og `innsendtTid` (inntektsmelding). Dokumenter uten lesbar tid arkiveres heller enn å forsvinne.
  INN valgte 1. januar i året det gamle skriptet stoppet.
- **Seed**: dokumenter fra og med `ARCHIVE_FROM` som alt ligger på delingen, føres som arkivert i den nye
  state-databasen før første kjøring (`bin/seed-archived.php`). Første kjøring arkiverer da bare resten.

Det gamle skriptets database (`altinn_msg.sqlite3`) kan ikke brukes direkte: den kjenner Altinn-meldings-ID-er,
mens NAVs API-er har egne ID-er. Koblingen går via filene på delingen, med `tools/cutover/match_legacy.py`.

| Dokument | Samme dokument som en gammel fil når |
|---|---|
| Søknad | samme periode i filnavnet og samme navn (eller to felles navneord). Ellers: samme periode og søknadens fødselsnummer i den gamle PDF-en (navnebytte). Én gammel fil per dokument: en søknad og korrigeringene har samme periode, og det gamle arkivet har én fil per versjon. |
| Inntektsmelding | den gamle PDF-en har fødselsnummeret og Altinns innsendingsstempel («dd.mm.åååå tt:mm:ss AR…») lik NAVs `innsendtTid`. Samme person og sak er ikke nok: det gamle arkivet har institusjonens egne innsendinger i Altinn, NAVs API de som er sendt i NAVs portal. |

## Det du trenger

- Den nye appen installert og verifisert ([oppsett.md](oppsett.md), til og med røyktesten i steg 11), men
  uten cron-jobben.
- En arbeidsmappe `<tmp>` med mode 0700 på serverens lokale disk, utenfor repoet. Alle mellomfilene
  inneholder personopplysninger; slett dem etterpå.
- Python 3.8 eller nyere og `pdftotext` (poppler-utils) på serveren. Er systemets `python3` eldre, bruk en
  nyere ved siden av (for eksempel `python3.11`).

`<deling>` under er monteringspunktet til delingen med det gamle arkivet. Alle stegene kjøres som root på
serveren, bortsett fra `deploy/deploy.sh` i steg 1, som kjøres fra maskinen med repoet. Utenom prøvekjøringens egen mappe skrives ingenting til delingen før steg 7.

## Fremgangsmåte

1. **Prøvekjøring** til en tom mappe, med samme `ARCHIVE_FROM` som i prod. Lag en egen utgave med egen `.env`, så
   prod-`.env` ikke endres. Først `.env`-en, fordi deploy stopper uten den:

   ```sh
   install -d -m 0700 <tmp>/trial/shared
   install -m 0600 /opt/inntektsmelding/shared/.env <tmp>/trial/shared/.env
   ```

   Sett `STORAGE_ROOT` til en tom mappe og `STATE_DB_PATH=<tmp>/trial.sqlite3` i den kopien. Deploy fra
   maskinen med repoet, og kjør:

   ```sh
   deploy/deploy.sh --host root@<server> --base <tmp>/trial
   cd <tmp>/trial/current && XDEBUG_MODE=off php bin/run.php
   ```

   State-databasen skal ligge på lokal disk, aldri på delingen. En sti med mellomrom må stå i anførselstegn i
   `.env` (`STORAGE_ROOT="<deling>/Prøvekjøring 2026"`), ellers stopper innlesingen.
2. **NAVs lister** (bare lesing). Skriptet leser samme `.env` som appen, også `ARCHIVE_FROM`:

   ```sh
   cd <tmp>/trial/current && XDEBUG_MODE=off php tools/cutover/dump-nav.php <tmp>/nav.json
   ```
3. **Fil-liste fra delingen** (bare lesing). Ta med alle års-mappene som kan ha dokumenter mottatt fra og med
   `ARCHIVE_FROM`, ikke bare året den starter. Års-mappen følger periodens slutt (`tom`), og en søknad eller en
   korrigering kan komme lenge etter perioden. Mangler mappen i listen, finner matchingen ikke den gamle fila,
   og dokumentet arkiveres en gang til. INN tok med to år før `ARCHIVE_FROM`; eksempelet er for
   `ARCHIVE_FROM=2026-01-01`.

   ```sh
   cd <deling> && find "NAV 2024" "NAV 2025" "NAV 2026" -type f -printf "%TY-%Tm-%Td\t%s\t%p\n" > <tmp>/share-files.tsv
   ```
4. **Kandidater**: de gamle PDF-ene matchingen må lese, kopiert ut (bare lesing).

   ```sh
   cd <tmp>/trial/current
   python3 -I tools/cutover/match_legacy.py candidates <tmp>/trial.sqlite3 <tmp>/share-files.tsv \
       <tmp>/nav.json > <tmp>/candidates.txt
   mkdir -m 0700 <tmp>/old
   (cd <deling> && tr '\n' '\0' < <tmp>/candidates.txt | xargs -0 tar cf - --) | tar xf - -C <tmp>/old
   ```
5. **Seed-fil**:

   ```sh
   python3 -I tools/cutover/match_legacy.py seed <tmp>/trial.sqlite3 <tmp>/share-files.tsv \
       <deling> <tmp>/old <tmp>/nav.json <tmp>/seed.tsv <tmp>/report.txt
   ```

   Les `report.txt`. Søknader som ikke er i det gamle arkivet, skal alle være mottatt etter at det gamle
   skriptet stoppet. Står det søknader fra før, finn ut hvorfor før du går videre. `match_legacy.py` skriver
   bare antall til skjermen; navnene blir i filene.
6. **La HR se over prøvekjøringen** (et utvalg PDF-er og antallet), og sammenlign volumet med det dere venter
   for perioden.
7. **Prod**: med tom `STATE_DB_PATH`, seed og kjør:

   ```sh
   cd /opt/inntektsmelding/current
   XDEBUG_MODE=off php bin/seed-archived.php <tmp>/seed.tsv
   ARCHIVER_SHARE=<monteringspunkt> /opt/inntektsmelding/current/deploy/run-archiver.sh
   ```

   `ARCHIVER_SHARE` (og eventuelt `ARCHIVER_SHARE_FSTYPE`) må settes når du kjører skriptet for hånd; ellers
   stopper det med exit 3 ([oppsett.md](oppsett.md#nattjobben)).

   `STORAGE_ROOT` peker nå på delingen. Dokumenter som kom etter prøvekjøringen, er ikke i seed og blir
   arkivert; de kan ikke ligge i det gamle arkivet. Kjør én gang til: den skal ikke gi nye filer. Installer så
   cron-fila ([oppsett.md](oppsett.md#cron-og-logrotate)).

   Er `seed.tsv` tom (ingen dokumenter fra og med `ARCHIVE_FROM` ligger i det gamle arkivet), er
   state-databasen fortsatt tom, og skriptet stopper med exit 5. Les `report.txt` igjen. Stemmer det, kjør
   denne ene gangen med `--allow-empty-state`. Arkiverte heller ikke den kjøringen noe, gjelder det samme som
   for et nytt arkiv ([oppsett.md](oppsett.md#første-kjøring)).
8. Slett `<tmp>` (også prøveutgaven der).

## Å vite

- En fp/k9-inntektsmelding som seedes med status `MOTTATT`, arkiveres på nytt når NAV endrer status (nøkkelen
  er status). Hos INN ble ingen inntektsmeldinger seedet: ingen av dem lå i det gamle arkivet.
- Når NAV endrer status på en fp/k9-inntektsmelding, skrives PDF-en på nytt med siste versjon. Endrer NAV
  samtidig `startdato`, havner ny versjon under nytt filnavn (og kanskje ny års-mappe), og den gamle filen blir
  liggende. Filen med nyest endringstid er gjeldende.
- Har noen lagret dokumenter for hånd i mappene etter at det gamle skriptet stoppet, kan noen av dem bli
  liggende dobbelt. Matchingen ser bare på filnavn og innhold slik det gamle skriptet skrev dem.
- En full side på 1000 som ikke er sortert stigende (k9-inntektsmeldinger), stopper kilden med en feilmelding
  i stedet for å miste rader. Følg med på første kjøring.

INN: prøvekjøringen, HRs gjennomgang og overgangen tok ti dager.
