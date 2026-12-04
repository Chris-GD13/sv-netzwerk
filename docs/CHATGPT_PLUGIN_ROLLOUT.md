# Persönliche ChatGPT-Schadenberichte

## Zielbild

Christian und Marc verbinden das Workspace-Plugin **SV-Netzwerk Fallbearbeitung** mit dem jeweils eigenen ChatGPT- und Prüfportal-Konto. Die Fallberechtigungen ergeben sich aus dem persönlichen Portalprofil.

Katja und Susanne verwenden die gemeinsame Google-Drive-Verbindung in ihren eigenen Portal-Konten. Die Google-Autorisierung erfolgt zentral über die Portalverwaltung. Für diese beiden Konten ist die persönliche ChatGPT-Einrichtung ausgeblendet.

Es werden keine ZIP-Dateien, Programme oder ausführbaren Dateien an die Sachverständigen verteilt.

## Technischer Ablauf

1. Das Plugin wird im administrierten ChatGPT-Workspace veröffentlicht und für die vorgesehenen Mitglieder freigegeben.
2. Die dabei entstehende direkte Installationsadresse wird auf dem Webserver als `SV_CHATGPT_PLUGIN_INSTALL_URL` gesetzt.
   Die Adresse zum anschließenden Öffnen des installierten Plugins kann zusätzlich als `SV_CHATGPT_PLUGIN_LAUNCH_URL` gesetzt werden.
3. Unter **Portal 2.0 → Verbindungen** öffnet die Schaltfläche **Plugin in ChatGPT öffnen** den Workspace-Eintrag. Dort startet die persönliche Autorisierung unter **Einstellungen**.
4. Die OAuth-Freigabe verbindet ChatGPT mit dem persönlichen Portalbenutzer. Zugriffs- und Aktualisierungstoken werden nur gehasht gespeichert.
5. Sobald die Verbindung erkannt wurde, erscheint der Einrichtungsdialog nicht mehr.
6. Bei Berichtsausgaben öffnet das Portal den persönlichen ChatGPT-Zugang und legt den fallbezogenen Arbeitsauftrag in die Zwischenablage. Formulare und Kalkulationen verbleiben in der Portalverarbeitung.

Die Standardadresse verweist auf den Workspace-Eintrag **SV-Netzwerk Fallbearbeitung**. Bei einem Wechsel des Workspace-Plugins müssen auch `SV_CHATGPT_PLUGIN_CLIENT_ID` und der registrierte OAuth-Callback zum neuen Plugin passen.

## Berechtigungen und Datenschutz

- `cases:read`: eigene Falldaten und eigene Fallunterlagen lesen.
- `cases:drafts.write`: nur auf ausdrückliche Anweisung einen neuen ungeprüften Textentwurf ablegen.
- Jede Fall- und Dateiabfrage wird serverseitig gegen den angemeldeten Portalbenutzer geprüft.
- Originalunterlagen, Falldaten, Freigaben und bereits versendete Dokumente werden nicht verändert.
- Binärdateien werden nur für die konkrete Auswertung und höchstens bis 15 MB ausgeliefert.

## Pilot und Freigabe

Vor der allgemeinen Freigabe mit einem normalen Schaden und einem SV-GF-Schaden testen:

- normaler Schaden: feste ClaimsForce-Reihenfolge und kopierfertiger Text;
- SV-GF: unveränderte Engel-/Originalvorlage;
- fremde Schaden-Nr.: kein Zugriff;
- Christian und Marc: persönlicher Status nach der jeweiligen OAuth-Autorisierung.
- Katja und Susanne: gemeinsamer Google-Drive-Status im Portal ohne ChatGPT-Einrichtungsdialog.
