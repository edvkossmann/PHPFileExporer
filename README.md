Drive PHP Pro - Web File Explorer & OnlyOffice Integration

Drive PHP Pro ist ein leichtgewichtiger, webbasierter Datei-Explorer, der direkt auf dem Webserver läuft. Er ermöglicht eine intuitive Verwaltung von Dateien und Ordnern über eine moderne Weboberfläche und bietet eine nahtlose Integration von OnlyOffice zur Online-Bearbeitung von Dokumenten.

🚀 Hauptfunktionen

📂 Dateimanagement

Zentrale Verwaltung: Dateien hochladen, herunterladen, umbenennen und löschen.

Kopieren & Verschieben: Volle Unterstützung für "Ausschneiden", "Kopieren" und "Einfügen" von Dateien und ganzen Ordnerstrukturen.

Drag & Drop: Dateien können einfach per Drag & Drop vom Computer hochgeladen oder innerhalb der Ordnerstruktur verschoben werden.

ZIP-Unterstützung: Ganze Ordner können als ZIP heruntergeladen oder ZIP-Archive direkt auf dem Server entpackt werden.

📝 Bearbeitung & Vorschau

OnlyOffice Integration: Word- (.docx) und Excel-Dateien (.xlsx) können direkt im Browser über einen OnlyOffice Document Server bearbeitet werden. Änderungen werden automatisch per Callback auf den Server zurückgespeichert.

Text-Editor: Eingebauter Editor für Textdateien (.txt, .md, .js, .php etc.) mit Speicherkunktion (Strg+S).

Vorschau-Modus: Integrierte Vorschau für Bilder und PDF-Dokumente in einem modalen Fenster.

🔗 Freigaben & Sicherheit

Teilen-Funktion: Erstellung von Freigabe-Links für Ordner.

Sicherheits-Features: Freigaben können optional mit einem Passwort geschützt und mit einem Ablaufdatum versehen werden.

Berechtigungssteuerung: Gästen können gezielte Rechte (Upload, Löschen, Verschieben) zugewiesen werden.

JWT-Sicherheit: Die Kommunikation mit OnlyOffice ist über JSON Web Tokens (JWT) abgesichert.

💻 Benutzeroberfläche

Responsive Design: Optimiert für Desktop und mobile Endgeräte dank Tailwind CSS.

Ansichten: Wechsel zwischen Kachel- (Grid) und Listenansicht.

Navigation: Interaktive Seitenleiste (Baumstruktur) und Breadcrumbs für schnelle Orientierung.

Suche: Echtzeit-Suche über alle Dateien im aktuellen Verzeichnis.

🛠 Technische Details

Backend: PHP (Single-File Architektur für die Kernlogik).

Frontend: HTML5, Tailwind CSS, jQuery, jQuery UI.

Icons: Lucide-Icons.

Speicherung: Dateibasierte Speicherung der Freigabekonfiguration (conf/shares.json).

📦 Installation

Lade die index.php auf deinen Webserver hoch.

Erstelle einen Ordner conf/ im gleichen Verzeichnis und stelle sicher, dass der Webserver Schreibrechte besitzt.

OnlyOffice Konfiguration:
Öffne die index.php und passe die Variablen am Anfang der Datei an:

$onlyOfficeUrl = "[https://deine-onlyoffice-instanz.de](https://deine-onlyoffice-instanz.de)";
$onlyOfficeSecret = "dein_jwt_secret";


Optional: Erstelle eine conf/login_check.php, um den Zugriff auf den Explorer abzusichern.

⚠️ Voraussetzungen

Webserver mit PHP 7.4 oder höher.

PHP Erweiterungen: ZipArchive (für ZIP-Funktionen).

Für die OnlyOffice-Bearbeitung muss der Document Server öffentlich erreichbar sein, um mit dem Webserver kommunizieren zu können.

Entwickelt für eine effiziente und einfache Dateiverwaltung auf eigenen Servern.
