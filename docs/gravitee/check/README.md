# Sjekk mot Gravitees egen kode

Leser en oppdatering bygget av `build_maskinporten.py` med Gravitees definisjons-mapper (4.10.31, siste publiserte
før IntArks 4.10.32) og kjører uttrykkene med uttrykksmotoren 4.4.1 og Nimbus 9.41.2, som Generate JWT 1.8.0 bruker.
Whitelisten i uttrykksmotoren lastes som gatewayen gjør ved oppstart. Mot en test-eksport uten NAV-plan hoppes NAV-sjekkene over.

```
cd docs/gravitee/check
mvn -q -B compile dependency:build-classpath -Dmdep.outputFile=cp.txt
java -cp "target/classes:$(cat cp.txt)" Check ../eksempel/maskinporten-prod-oppdatering.json \
     ../../../tests/fixtures/gravitee/Maskinporten-prod-1.sanitized.json "Maskinporten prod"
```

For en oppdatering av et testmiljø (uten NAV-plan), med den opprinnelige eksporten som kontroll. Navnet i siste argument er valgfritt:

```
java -cp "target/classes:$(cat cp.txt)" Check <test-oppdatering.json> <test-eksport.json>
```

Skal ende med `ALL OK`. Krever Java 21 og Maven.

Nimbus står med vilje på 9.41.2, versjonen gatewayen bruker, selv om Dependabot varsler om den (DoS ved dypt nøstet
JSON, rettet i 10.0.2). Sjekken leser bare din egen eksport på din egen maskin. Bouncy Castle er ikke låst til
gatewayens versjon og holdes oppdatert.
