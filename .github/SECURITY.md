# Sikkerhet

## Melde fra om en sårbarhet

Meld ikke sikkerhetsfeil som en vanlig sak på GitHub.

- **GitHub:** fanen «Security» i repoet → «Report a vulnerability». Det lager en privat sak som bare
  vedlikeholderne ser.
- **E-post:** abuse@inn.no

Ta med hva feilen gjelder (fil, innstilling eller kall), hvordan den kan utnyttes, og hvordan den kan
gjenskapes. Send aldri ekte fødselsnumre, navn, tokens eller API-nøkler; bruk oppdiktede verdier.

Vi svarer så snart vi kan. Prosjektet har ingen avtale om support eller svartid.

## Versjoner

Bare siste versjon på `main` får sikkerhetsrettinger. Grenen `altinn2` (den gamle Altinn 2-løsningen) vedlikeholdes
ikke.

## For dere som drifter appen

- `.env` har API-nøkkelen til gatewayen og tokenet til navne-API-et: mode 0600, eid av brukeren som kjører
  appen.
- State-databasen og PDF-ene inneholder personopplysninger (fødselsnummer og navn). Gi bare dem som trenger det
  tilgang til delingen og til serveren.
- Bytt nøkler som har stått i klartekst i en eksport, en logg eller en sak.
