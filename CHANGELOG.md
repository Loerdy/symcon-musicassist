# Changelog

## Unreleased

- Neues Modul `MusicAssistant Room Button` (Raumtaster): Eine Instanz verbindet einen Taster oder eine Fernbedienung mit 2, 4, 6 oder 8 Tasten mit dem Player eines Raums; ein eigenes Skript oder Ereignis ist nicht nötig. Jede Taste spielt Musik (übernimmt die laufende Wiedergabe eines Quell-Players oder startet eine Playlist), Radio (startet einen Sender) oder bedient den Player (Wiedergabe/Pause, Stopp, Lauter, Leiser, nächster bzw. vorheriger Titel). Der nächste Druck derselben Taste gibt übernommene Musik zurück bzw. stoppt die Wiedergabe; eine andere Musik- oder Radiotaste ersetzt sie. Optional startet ein langer Druck (eigene Variable) einer Musik- oder Radiotaste sofort eine zweite Playlist bzw. einen zweiten Sender. Jede Taste kann eine LED haben: Es leuchtet die LED der Taste, die die Wiedergabe gestartet hat; bei anderswo gestarteter Wiedergabe die LEDs aller Tasten ihrer Art (Musik oder Radio), bei Bedientasten, solange im Raum etwas läuft. Per Skript `MASS_PressButton($InstanceID, $Button)` bzw. `MASS_PressButtonLong($InstanceID, $Button)`. Bereits angelegte Raumtaster mit einer Taste werden beim Update übernommen; ihre Einstellungen stehen danach in Taste 1.
- Der Player merkt sich den von Music Assistant gemeldeten Medientyp des aktuellen Elements; `MASS_GetMediaType()` liefert ihn, etwa `track` oder `radio`.
- Behoben: Ein Player zeigte nach einer langsamen oder fehlgeschlagenen Abfrage seiner Warteschlange (etwa direkt nach einem Neustart von Music Assistant) bis zum nächsten Verbindungsaufbau keinen Titel, kein Cover und keinen Wiedergabestatus mehr an; nur Lautstärke und Stummschaltung wurden aktualisiert. Die Connection fragt die fehlende Warteschlange jetzt nach, sobald Music Assistant eine Änderung meldet oder der Player sich erneut anmeldet. Eine verspätete Antwort löscht keine bestehende Zuordnung mehr, und auf Antworten wird 30 statt 15 Sekunden gewartet.
- Behoben: Bei mehreren Player-Instanzen zeigten Player Wiedergabestatus, Titel und Cover teils erst bis zu 30 Sekunden nach dem Start oder Stopp an. Jedes Ereignis von Music Assistant wurde an alle Player-Instanzen zugestellt, auch wenn es einen anderen Player betraf; bei vielen Ereignissen staute sich die Verarbeitung. Jeder Player empfängt jetzt nur noch die Ereignisse seines eigenen Players, eine Gruppe mit eingeschalteten Lautstärken der Gruppenmitglieder zusätzlich die ihrer aktuellen Mitglieder.
- Die große Querformat-Kachel des Players blendet die Scrollleiste der Bedienelemente aus (sie war in Edge, Chrome und Brave sichtbar); Scrollen bleibt möglich.
- Der Schnellzugriff registriert den gewählten Player und eigene Bilder als Referenz; die Referenzsuche von IP-Symcon findet damit die Instanz.

## v2.6.0 — 2026-12-18

- Die eigene HTML-Kachel des Players erscheint ab IP-Symcon 9.1 auch beim Maximieren, statt der Variablenliste der Instanz. Große Kacheln im Querformat zeigen links das Cover und rechts die Bedienelemente mit größeren Schaltflächen sowie zusätzlich dem Album; die Aufteilung passt sich dem Seitenverhältnis an (z. B. PC und iPad); normale und hochkant gestellte Kacheln bleiben unverändert. Unter IP-Symcon 9.1 bleibt das bisherige Verhalten erhalten.
- Der Player kann die Wiedergabe auf einen anderen Player derselben Connection übertragen: optional über die neue Auswahl „Wiedergabe übertragen nach“ (Checkbox im Player-Formular) oder per Skript mit `MASS_TransferPlayback($InstanceID, $TargetInstanceID)`. Das Ziel übernimmt Warteschlange, Position und Wiedergabeeinstellungen und spielt weiter, wenn die Quelle gerade spielte; die Quelle wird angehalten und geleert. Neu angelegte Player erscheinen sofort in der Auswahl der übrigen Player, umbenannte nach dem nächsten Übernehmen einer Player-Konfiguration oder Neustart. Bestehende Instanzen bleiben unverändert, bis die Option eingeschaltet wird.
- Ist die Bewertung eingeschaltet, bietet die eigene HTML-Kachel im Vollbild neben dem Herz einen Button „Gefällt mir nicht“; erneutes Tippen auf den aktiven Button hebt die Bewertung auf. Die normale Kachel zeigt weiterhin nur das Herz, das dann als „Gefällt mir“ schaltet; auch mit nur eingeschalteter Bewertung erscheint das Herz in der Kachel. Ohne Bewertung bleibt die Kachel unverändert.
- Ohne Cover, etwa wenn der Player gestoppt ist, zeigt die eigene HTML-Kachel des Players statt einer leeren dunklen Fläche das Music-Assistant-Symbol.
- Mit eingeschalteter Übertragung bietet die eigene HTML-Kachel im Vollbild neben Playlist und Radio eine dritte Auswahl „Übertragen nach“ mit den übrigen Playern derselben Connection; die normale Kachel bleibt unverändert.
- Im Vollbild bietet die eigene HTML-Kachel neben dem Stumm-Button zusätzlich Buttons für Leiser und Lauter; sie wirken wie die bisherigen Variablen „Lautstärke -“ und „Lautstärke +“. Die normale Kachel bleibt unverändert.
- Im Vollbild haben auch die Lautstärken der Gruppenmitglieder Buttons für Leiser und Lauter; die Schrittweite bestimmt Music Assistant. Das Stopp-Symbol der Kachel ist jetzt eine Grafik und wächst im Vollbild wie die übrigen Symbole mit.
- Im Vollbild lässt sich jedes Gruppenmitglied einzeln stummschalten; der Button zeigt den von Music Assistant gemeldeten Zustand, auch wenn er in der App geändert wird. Dafür werden keine zusätzlichen Variablen angelegt. Der Stumm-Button der Gruppe folgt dabei den Mitgliedern: Er zeigt stumm, sobald alle Mitglieder stumm sind, und nicht mehr stumm, sobald eines wieder laut ist. Die Buttons stehen dicht neben dem Namen; in einem schmaleren Vollbild (z. B. iPad quer) erhält der Regler jedes Mitglieds eine eigene Zeile über die volle Breite.

## v2.5.0 — 2026-12-18

- Die Connection zeigt im neuen Bereich „Diagnose“ einen kopierbaren Bericht mit den Versionen von Library, IP-Symcon, PHP und Music Assistant, dem Verbindungsstatus und den verbundenen Player-Instanzen. Token, Adressen, Player-Namen und Player-IDs sind nicht enthalten, sodass der Bericht gefahrlos im Forum geteilt werden kann.
- Die Schnellzugriff-Kachel kann optional eine Leiste mit den Buttons Leiser, Stopp und Lauter für den gewählten Player anzeigen. Die Option wird im Formular per Checkbox eingeschaltet; bestehende Instanzen bleiben unverändert.
- Der Favorit des aktuellen Titels lässt sich mit Music Assistant 2.11 wieder schalten. Seit dieser Version speichert Music Assistant Favoriten je Benutzer und meldet einen Titel ohne Angabe nicht mehr als „kein Favorit“, sondern ohne Wert; der Player brach die Ermittlung deshalb ab und meldete „Der aktuelle Titel konnte nicht eindeutig ermittelt werden“. Ein in Music Assistant als „Gefällt mir nicht“ markierter Titel wird als kein Favorit angezeigt. Favoriten gelten für den Benutzer, zu dem das Token der Connection gehört. Ein in der Music-Assistant-App gesetzter oder entfernter Favorit erscheint sofort und nicht erst beim nächsten Titelwechsel; Änderungen anderer Benutzer ändern den angezeigten Favoriten nicht.
- Der Configurator bietet Geräte ohne Audiowiedergabe, die Music Assistant ab 2.11 ebenfalls als Player meldet (Lichtsteuerungen wie WLED Sync, Displays, Visualizer und Bedienelemente), nicht mehr zum Anlegen an. Bereits angelegte Instanzen solcher Geräte bleiben in der Liste, damit sie geöffnet oder gelöscht werden können.
- Lehnt Music Assistant einen Befehl ab, nennt die Fehlermeldung im Meldungsfenster jetzt den Grund, den Music Assistant angibt (z. B. dass ein Player ausgeschaltet ist), statt nur „Music-Assistant-Anfrage fehlgeschlagen“. Ein abgelehntes Token (HTTP 401) und fehlende Steuerrechte des Token-Benutzers (HTTP 403, etwa bei einem Gast-Konto ab Music Assistant 2.11) werden mit einem eigenen Hinweis gemeldet. Der Debug enthält die Begründung weiterhin nicht.
- Der Sleep-Timer bietet zusätzlich „Ende des Titels“ (ab Music Assistant 2.11): Die Wiedergabe stoppt am Ende des aktuellen Titels. Als Endzeit erscheint die von Music Assistant geschätzte Uhrzeit mit „ca.“, während einer Pause „-“. Auch ein in der Music-Assistant-App gesetzter Timer bis zum Titel- oder Kapitelende wird so angezeigt, statt wie bisher als geschätzte Minutenstufe oder während einer Pause als ausgeschaltet. Bestehende Instanzen erhalten die neue Auswahl beim nächsten Übernehmen der Konfiguration oder Neustart; die übrigen Stufen und der gespeicherte Wert bleiben unverändert.
- Der Player kann optional eine Variable „Bewertung“ mit „Keine“, „Gefällt mir“ und „Gefällt mir nicht“ für den aktuellen Titel anlegen (ab Music Assistant 2.11, Checkbox im Player-Formular). Sie funktioniert allein oder zusammen mit dem bisherigen Favoriten-Schalter, der unverändert bleibt; beide zeigen denselben Stand und folgen Änderungen in der Music-Assistant-App. Die eigene HTML-Kachel bleibt unverändert. Bestehende Instanzen bleiben unverändert, bis die Option eingeschaltet wird.
- Das Modul ist mit Music Assistant 2.11.0 getestet; der Diagnosebericht der Connection nennt diese Version unter „Getestet mit Music Assistant“.

## v2.4.0 — 2026-10-30

- Der Player bietet optional einen Sleep-Timer (15 bis 120 Minuten) mit Anzeige der Endzeit sowie Schalter für Crossfade und Autoplay der aktuellen Warteschlange. Beides wird im Player-Formular per Checkbox eingeschaltet; bestehende Instanzen bleiben unverändert, bis die Option aktiviert wird. Ein in der Music-Assistant-App gesetzter Sleep-Timer wird ebenfalls angezeigt. Die Endzeit wird mit Sekunden angezeigt (z. B. „13:04:32 Uhr“) und nach dem Ablauf automatisch zurückgesetzt. Die eigene HTML-Kachel zeigt die aktivierten Optionen in einer zweiten Schalterzeile und die Endzeit hinter dem Wiedergabestatus.

## v2.3.0 — 2026-10-30

- Neues Modul `MusicAssistant Shortcut` (Schnellzugriff): Eine Kachel mit einem oder mehreren Buttons startet hinterlegte Radiosender oder Playlists auf einem gewählten Player. Die Einträge stammen aus den Playlist- und Radio-Profilen des Players. Jeder Button zeigt ein eigenes Bild, das Bild aus der Music-Assistant-Bibliothek oder ein neutrales Symbol; Bilder aus Music Assistant werden einmalig geladen und dauerhaft gespeichert. Die Beschriftung lässt sich je Eintrag ausblenden, etwa wenn der Name bereits im Logo steht; die Buttons verteilen sich so auf die Kachel, dass sie möglichst groß und quadratisch werden. Ohne Beschriftung füllt das Bild den Button bis zum abgerundeten Rand.
- Die internen Timer von Connection und Player rufen ihre Aufgaben jetzt über `IPS_RequestAction` auf, wie es die Symcon-Vorlage vorsieht. Bestehende Instanzen übernehmen das automatisch, spätestens beim nächsten Neustart von IP-Symcon. Die bisherigen öffentlichen Funktionen (`MASS_CheckConnection`, `MASS_ResetPlaylistSelection`, `MASS_ResetRadioSelection`, `MASS_ProcessFavoriteResolution`, `MASS_ProcessCoverDownload`, `MASS_ProcessGroupMemberVolumeRefresh`) bleiben für eigene Skripte erhalten.
- Beim Start von IP-Symcon meldet die Connection keinen Fehler „InstanceInterface is not available“ mehr. Sie prüft die Konfiguration des WebSocket-Clients erst, wenn IP-Symcon vollständig gestartet ist, und bestimmt ihren Status danach neu.

## v2.2.1 — 2026-10-29

- Die HTML-Kachel zeigt das Standardcover jetzt auch dann sofort, wenn auf einen Titel oder Sender mit JPEG-Cover einer ohne Cover folgt; bisher blieb das vorherige Bild bis zum Neuladen der Seite stehen.
- Den Gruppen-Mute nutzt der Player als Ersatz nur noch, wenn Music Assistant ihn als Gruppe meldet (Player-Typ `group`); die nicht dokumentierte Erkennung am Präfix `syncgroup_` der Player-ID entfällt.
- Der Configurator wird nicht mehr bei jedem Player- und Queue-Ereignis der Connection aufgerufen, da er diese Ereignisse nicht auswertet; das spart unnötige PHP-Aufrufe.
- Beim Start von IP-Symcon übernimmt der Configurator fehlende Profilnamen und Playlist-/Radio-Zuordnungen nicht mehr, bevor alle Instanzen geladen sind; die Übernahme erfolgt bei der ersten Verwendung, sodass ein noch unvollständiger Instanzbestand keine falschen Werte dauerhaft speichern kann.
- Neu angelegte Cover-Medien erhalten die Position 150 statt 140 und teilen sie sich damit nicht mehr mit der Favoriten-Variable; bestehende Cover und vom Benutzer gewählte Positionen bleiben unverändert.
- Die Library verweist auf das GitHub-Repository statt auf die Music-Assistant-API-Dokumentation. Die Mindestversion bleibt IP-Symcon 8.2, mit der das Modul entwickelt und getestet wird.
- Intern wurde der Player in mehrere Teilbereiche aufgeteilt und die Bibliothek mit automatisierten Tests abgesichert; am Verhalten ändert sich dadurch nichts.

## v2.2.0 — 2026-10-28

- Das Configurator-Formular bleibt bei fehlerhaften Profilnamen oder Playlist-/Radio-Zuordnungen nutzbar; vorhandene Player werden weiter angezeigt, die Neuerstellung ist bis zur Behebung deaktiviert und der Grund wird im Formular angezeigt.
- Schlägt die Einrichtung eines neu erstellten Players fehl, entfernt der Configurator auch dessen bereits angelegtes Cover-Medium, sodass keine unvollständige Instanz zurückbleibt.
- Numerische Music-Assistant-Player-IDs werden im internen Zustand der Connection zuverlässig verarbeitet und beschädigen die Registrierung und Resynchronisierung nicht mehr.
- Muss der WebSocket-Client nach dem Anlegen der Connection oder einer Änderung von Server oder Port die neue Konfiguration noch übernehmen oder ist er nicht aktiv, zeigt die Connection dies mit einem eigenen Status und einem Hinweis im Formular an, statt dauerhaft „Warte auf Verbindung“ zu melden. Der Benutzer bestätigt die Änderung mit einem Klick auf „WebSocket-Client einrichten und aktivieren“ in der Connection oder wie bisher im WebSocket-Client.
- Ist der WebSocket-Client nicht aktiv oder nicht verbunden, meldet die Connection dies einmalig im Debug.
- Der Configurator listet auch Player-Instanzen seiner Connection, die Music Assistant nicht (mehr) meldet, nicht erreichbar ist oder die doppelt angelegt wurden, damit sie geöffnet oder gelöscht werden können.
- Das Cover-Medium wird nicht mehr abhängig vom Wiedergabestatus ein- und ausgeblendet; ohne Wiedergabe wird nur sein Inhalt geleert, sodass Mediaplayer-Kachel und Player-Kachel kein Bild zeigen. Über die Sichtbarkeit bestimmt nach dem Anlegen allein der Benutzer. Ein durch frühere Versionen ausgeblendetes Cover wird nach dem Update einmalig wieder eingeblendet.
- Die Lautstärkeregler der Gruppenmitglieder werden nach dem Anlegen nicht mehr umbenannt, wenn sich der Name in Music Assistant ändert; benutzerdefinierte Namen bleiben damit unangetastet. Die Player-Kachel zeigt weiterhin den aktuellen Namen.
- Beim Laden von Playlists und Radios ändert der Configurator keine Eigenschaften bestehender Player mehr. Er meldet die Aktualisierung über die Connection; die Player übernehmen neue Einträge aus dem Profil, aktualisieren ihre Kachel und ermitteln die Playlist bzw. den Sender beim Abspielen selbst.
- Ein Configurator ohne verbundene Connection meldet beim Anlegen keine Fehler mehr; Profilnamen und Zuordnungen werden nach dem Verbinden bei der ersten Verwendung übernommen.
- Fehler- und Statusmeldungen von Configurator und Connection sind vollständig übersetzbar; bei englischer Oberfläche erscheinen sie auf Englisch, bei deutscher Oberfläche unverändert auf Deutsch.
- Die Dokumentationslinks der Module verweisen auf die jeweiligen Abschnitte der README; die Einrichtungsanleitung beschreibt den Schritt im WebSocket-Client und die Auswahl der Zielkategorie beim Erstellen.
- Shuffle und Repeat werden direkt an den Player gesendet und kommen ohne vorherige Queue-Abfrage schneller an; sie wirken damit auf die aktuell laufende Wiedergabe des Players.
- Kann ein Gruppen-Player nicht direkt stummgeschaltet werden, wird der dokumentierte Gruppen-Mute von Music Assistant verwendet, statt die Mitglieder einzeln anzusprechen.
- Die HTML-Kachel erhält das Cover nur noch, wenn es sich geändert hat; Lautstärke-, Status- und andere Aktualisierungen übertragen damit deutlich weniger Daten. Neu geöffnete Kacheln zeigen das Cover weiterhin sofort.
- Bedienbefehle wie Wiedergabe, Lautstärke und Mute warten nicht mehr auf die interne Sperre der Gruppenlautstärken.
- Ein vorübergehend gesperrter interner Zustand der Connection führt im Verbindungs-Timer nicht mehr zu Skriptfehlern; die betroffene Prüfung wird im nächsten Lauf wiederholt. Bei inaktivem WebSocket-Client wird der Zustand nur noch einmal zurückgesetzt statt alle fünf Sekunden.
- Fehler beim Erhöhen oder Verringern der Lautstärke werden wie bei den übrigen Aktionen im Meldungsfenster protokolliert.
- Fehler beim Initialisieren einer HTTP-Anfrage und beim Speichern der Radio-Zuordnung werden kontrolliert gemeldet; die unter PHP 8.5 veraltete Funktion `curl_close()` wird nicht mehr verwendet.
- Belegt ein inkompatibles Objekt den Ident `Playlist` oder `Radio`, wird es nicht mehr gelöscht; der Player meldet den Konflikt und überspringt die Auswahlvariable. Die Migration der früheren String-Variable `Playlist` bleibt erhalten.

## v2.1.2 — 2026-10-27

- Kurzzeitige Verkleinerungen von Playergruppen werden vor dem Entfernen ihrer Lautstärkeregler durch einen verzögerten zweiten Snapshot bestätigt.
- Fehler bei Transport-, Shuffle- und Repeat-Aktionen werden kontrolliert protokolliert, ohne den bisherigen Variablenwert zu verändern.
- Die WebSocket-Datenkonvertierung verwendet keine unter PHP 8.2 veraltete Funktion mehr.
- Ungeklammerte IPv6-Adressen werden auch für HTTP-API-Aufrufe korrekt als URL-Host formatiert.
- Playlist- und Radio-Auswahl schließen sich in der HTML-Player-Kachel bereits während des Wiedergabestarts gegenseitig aus.
- Playlist- und Radio-Auswahlen bleiben in der HTML-Player-Kachel bereits während des Wiedergabestarts sichtbar und werden gegen ausbleibende Bestätigungen abgesichert.
- Die HTML-Player-Kachel zeigt eine erfolgreich gestartete Playlist- oder Radio-Auswahl bis zur bestehenden zeitgesteuerten Rücksetzung an.
- Ungültige Playlist- und Radio-Auswahlwerte werden nach Konfigurationsänderungen auf den Neutralwert zurückgesetzt, ohne die Wiedergabe zu beeinflussen.
- Playlist- und Radio-Synchronisierungen prüfen Profiländerungen, verhindern parallele Läufe und aktualisieren weitere Player auch dann, wenn einzelne Player fehlschlagen.
- Neue Player werden über die native Configurator-Erstellung direkt in der dort ausgewählten Zielkategorie angelegt; die separate Zielkategorie und nachträgliche Platzierung entfallen.
- `CreatePlayer()` erstellt ohne explizite Kategorie in der Wurzel und unterstützt optional weiterhin eine validierte konkrete Kategorie-ID.
- Rein numerische Music-Assistant-Player-IDs bleiben in der Gruppenlautstärkeverarbeitung einschließlich Update-Puffer als Strings erhalten.
- Playlist- und Radio-Zuordnungen des Configurators werden persistent gespeichert und bei bestehenden Installationen konfliktgeprüft aus verbundenen Playern übernommen.
- Der Configurator bricht die Playlist- oder Radio-Synchronisierung bei einem gleichnamigen Variablenprofil mit falschem Datentyp ab, ohne das vorhandene Profil zu löschen oder zu verändern.
- Die Favoritenauflösung des aktuellen Titels erfolgt ereignisgesteuert außerhalb der WebSocket-Ereignisverarbeitung und verwirft veraltete Ergebnisse nach Titel- oder Konfigurationswechseln.
- Cover-Downloads erfolgen ereignisgesteuert außerhalb der WebSocket-Ereignisverarbeitung und übernehmen keine veralteten Ergebnisse nach Titel- oder Konfigurationswechseln.
- Gruppen-Snapshots für dynamische Lautstärkeregler werden ereignisgesteuert außerhalb der WebSocket-Ereignisverarbeitung geladen; neuere Lautstärkeereignisse bleiben dabei erhalten.

## v2.1.1 — 2026-10-23

- Die Mindestversion wurde aufgrund der Verwendung moderner Variablenpräsentationen auf IP-Symcon 8.0 angehoben.
- Gegenüber v2.1.0 gibt es keine funktionalen Änderungen.

## v2.1.0 — 2026-10-23

- Player können optional eine responsive HTML-Kachel mit Cover, Titel, Interpret, Wiedergabestatus und Bedienelementen für Transport, Lautstärke, Mute, Shuffle, Repeat und Favoriten verwenden.
- Die HTML-Kachel unterstützt kompakte und erweiterte Layouts, Playlist- und Radio-Auswahl sowie individuelle Lautstärkeregler für aktuelle Mitglieder einer Playergruppe.
- Coverabhängige Hintergründe, ein optimiertes Standardcover und die Farben des aktiven IP-Symcon-Themes sorgen für eine konsistente Darstellung in hellen und dunklen Designs.
- Monochrome SVG-Symbole und aktive Bedienelemente verwenden die IP-Symcon-Akzentfarbe und werden auch unter iOS einheitlich dargestellt.
- Player können den Favoritenstatus des aktuellen Titels anzeigen und ändern; die native Schalterdarstellung verwendet ein Herzsymbol.
- Aktualisierte Playlist- und Radio-Zuordnungen werden an bestehende Player derselben Music-Assistant-Verbindung übertragen und bei ungültigen API-Antworten nicht verworfen.
- Die Builtin-Zufallsplaylists für Tracks, Alben und Künstler werden innerhalb der Connection aktualisiert und gestartet, ohne vollständige Trackdaten an den Player zu übertragen.
- Player- und Queue-Zustände sowie Gruppenlautstärken werden bei Ereignissen und nach einer Wiederverbindung zuverlässig synchronisiert.
- Authentifizierungs- und Snapshot-Anfragen werden bei vorübergehenden Fehlern begrenzt wiederholt; Generationen-, Message-ID- und Semaphore-Prüfungen schützen die Wiederverbindung und Resynchronisierung vor konkurrierenden Antworten.
- Visualisierungsaktualisierungen und Lautstärkeregler wurden gegen unnötige Aktualisierungen und springende Werte stabilisiert.
- Explizite API-Antworten mit `result: null` werden korrekt als Null-Ergebnis verarbeitet.

## 2.0.2 — 2026-10-21

- Persistente Konfiguration wird validiert und bei ungültigen Daten unverändert erhalten.
- WebSocket-Zustand, konkurrierende Zugriffe und die Resynchronisierung der Player wurden abgesichert.
- JSON-State-Buffer werden validiert, ohne beschädigte Daten stillschweigend als leeren Zustand zu behandeln.
- Die Cover-Verarbeitung unterstützt JPEG und PNG, verwendet ein Standard-Cover und bereinigt das Cover im Queue-Zustand `idle`.
- Benutzerdefinierte Variablenprofile und Icons bleiben bei Aktualisierungen erhalten.
- Konflikte mit vorhandenen Variablenprofilen werden behandelt, ohne diese Profile zu löschen.
- Die Bezeichnung der Variable `VolumeDown` wurde auf `Volume -` korrigiert.
- Die API-Debug-Protokollierung schützt Request-Parameter und protokolliert Response-Daten nur bei expliziter Aktivierung.
- Repeat-Modi und Lautstärkewerte werden vor dem API-Aufruf validiert.
