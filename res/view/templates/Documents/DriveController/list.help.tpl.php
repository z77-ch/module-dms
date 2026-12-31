<?php
/**
 * Help of the Drive — Drive › Dokumente (ADR-048, HELP-003: attached by
 * `DriveControllerTrait::listAction()` with `toolbar: true`). What the three panes are for,
 * the toolbar, the row menu (⋮), upload, bulk select, delete and trash, delivery modes.
 * The combined edit window has its own help (`edit.help`). Also prompt material of the
 * KI-Assistent (ADR-055) — the first paragraph routes the question.
 */
?>
<h3>Dokumentablage (Drive)</h3>
<p>Alle Dateien der Installation in Ordnern (Bilder der Website, PDFs, Videos): hochladen, Ordner anlegen, umbenennen, verschieben, löschen, aus dem Papierkorb zurückholen, öffentlich oder nur mit Login ausliefern.</p>
<p>Links steht der <strong>Ordnerbaum</strong>, in der Mitte die <strong>Dateien</strong> des gewählten Ordners, rechts die <strong>Vorschau</strong> der gewählten Datei (Typ, Grösse, Bildmasse, Modus, Aktiv, mit Öffnen, Download, Bearbeiten, Verschieben, Löschen). Die Trennlinien zwischen den Spalten lassen sich ziehen. Auf dem Handy öffnet <strong>Ordner</strong> den Baum, die Vorschau legt sich über die Liste.</p>

<h3>Ordner und Bereiche</h3>
<p>Dokumente liegen immer in einem Ordner. Ganz oben steht der <strong>Drive</strong> selbst, die Wurzel: er speichert keine Dateien und lässt sich weder verschieben noch löschen; darum hat sein <strong>⋮</strong> keinen Schalter. Seine Unterordner sind die <strong>Bereiche</strong> (z.B. der Bereich der Website oder der Bereich eines Moduls). Einen Bereich anlegen, umbenennen, verschieben oder löschen und Rechte auf einem Bereich vergeben darf nur der <strong>Super-User</strong>; Bereiche, die ein Modul angelegt hat, sind gesperrt. Ein durchgestrichener Ordner ist <strong>inaktiv</strong>: was darin liegt, wird nicht ausgeliefert.</p>
<p>Du siehst nur, was dir freigegeben ist: auch ein Admin braucht ein Recht (Lesen, Schreiben, Verwalten) auf dem Ordner, nur der Super-User sieht alles. Ein Ordner, in dem du nichts lesen darfst, erscheint nur als Weg zu einem freigegebenen Unterordner.</p>

<h3>Werkzeuge über der Liste</h3>
<ul>
    <li><strong>Hochladen</strong> öffnet «Dateien hochladen» (siehe unten).</li>
    <li><strong>Neuer Ordner</strong> legt einen Ordner im geöffneten Ordner an.</li>
    <li><strong>Bearbeiten</strong>, <strong>Verschieben</strong> und <strong>Löschen …</strong> wirken auf den geöffneten Ordner. Ein Ordner lässt sich nur löschen, wenn er leer ist. Umbenennen und Verschieben weist die Ablage ab, wenn ein Ordner mit Dateien dadurch andere Bild- oder Videotypen bekäme.</li>
    <li><strong>Papierkorb</strong> (Reiter rechts) öffnet die Liste der gelöschten Dateien (siehe unten).</li>
</ul>

<h3>Menü einer Zeile (⋮)</h3>
<p>Jeder Ordner und jede Datei hat ein <strong>⋮</strong>: der Schalter <strong>Aktiv</strong> (ausgeliefert / sichtbar), die geltende Auslieferung (eine öffentliche gilt geerbt für alles darunter, solange kein Unterordner es enger setzt), <strong>Bearbeiten</strong>, <strong>Verschieben</strong>, <strong>Löschen</strong>. Bei einem Ordner zusätzlich <strong>Neuer Unterordner</strong> (beim Drive selbst: <strong>Neuer Bereich</strong>, nur Super-User) und <strong>Datei hochladen</strong>, bei einer Datei <strong>Öffnen</strong>, <strong>Download</strong> und, nur wenn sie öffentlich ist, <strong>Pfad kopieren</strong> (die Web-Adresse unter <code>/media/…</code>, z.B. für einen Link auf der Website).</p>
<p>Die Reihenfolge der Dateien in einem Ordner ist von Hand: eine Zeile an die gewünschte Stelle ziehen. Diese Reihenfolge gilt auch auf der Website (z.B. für einen Slider oder eine Galerie).</p>

<h3>Dateien hochladen</h3>
<p>Im Fenster «Dateien hochladen» den <strong>Zielordner</strong> wählen und eine oder mehrere Dateien hineinziehen oder auswählen. Gibt es noch keinen Ordner, zuerst einen anlegen. Grosse Dateien werden automatisch in Stücken übertragen. Erlaubt sind Bilder, Videos, Audio, PDF, Word, Excel, Text und ZIP-Archive (dazu, was die Installation zusätzlich freigegeben hat); was der Server am Inhalt nicht als erlaubte Art erkennt, wird abgewiesen. Liefert der Zielordner öffentlich aus, steht das als Warnung im Fenster: Die Datei ist dann sofort im Web abrufbar.</p>
<section data-help-field="folder_id">
<h4>Zielordner</h4>
<p>Der Ordner, in den die Dateien kommen; vorgewählt ist der geöffnete. Seine Auslieferung und sein Bildprofil gelten für die neuen Dateien. Steht darunter «Bildtyp», «Videotyp» oder «Unverändert», nimmt der Ordner nur, was diese Zeilen nennen (siehe unten).</p>
<p>Ein Klick ins Feld öffnet die Ordner: einen Teil des Namens tippen sucht in allen Stufen, <strong>›</strong> öffnet die Unterordner. Dasselbe Feld wählt das Ziel beim <strong>Verschieben</strong> einer Datei, mehrerer Dateien und eines Ordners. Ein Ordner lässt sich nicht in sich selbst oder in einen seiner Unterordner verschieben; diese stehen darum nicht zur Wahl.</p>
</section>
<section data-help-field="show_original">
<h4>Originalbild unverändert ausliefern</h4>
<p>Für Bilder, die genau so gezeigt werden müssen (z.B. ein Logo): es werden keine verkleinerten Fassungen erstellt, nur das Vorschaubild (Thumbnail). In einem Ordner mit Typen gibt es den Schalter nicht.</p>
</section>
<ul>
    <li><strong>Gleiche Datei nochmals</strong> (gleicher Name, gleicher Inhalt): wird übersprungen, nichts doppelt.</li>
    <li><strong>Gleicher Name, anderer Inhalt</strong>: das Fenster fragt, ob überschrieben werden soll. Überschreiben ersetzt den Inhalt, Adresse, Rechte und Modus bleiben. Eine versiegelte oder noch aufzubewahrende Datei lässt sich nicht überschreiben.</li>
</ul>
<p>Von einem Bild erstellt die Ablage beim Hochladen die verkleinerten Fassungen des <strong>Bildprofils</strong> des Ordners. Ändert sich ein gewöhnliches Profil später, gilt es nur für neue Uploads; bei einem <strong>Bildtyp</strong> siehe unten.</p>

<h3>Bildtypen, Videotypen und «Bild anpassen»</h3>
<p>Ein Ordner kann <strong>Bildtypen</strong> und <strong>Videotypen</strong> haben, einen oder mehrere (z.B. «Kachel · 1100 × 1600 · WebP»). Der Entwickler legt sie in der Konfiguration fest; im Fenster «Dateien hochladen» stehen sie unter dem Zielordner, beim Ordner unter <strong>Bearbeiten</strong>. Jedes Bild bekommt genau die Fassungen seines Typs, in dessen Form, Format und Qualität. Hat der Ordner mehrere Bildtypen, wählt die Ablage nach der Form des Bildes: Hochformat, Querformat, dann das ähnlichste Seitenverhältnis. Was zu keinem Typ passt, weist sie ab: «Dieser Ordner nimmt: …». PDF, SVG und andere Dateien gehören darum in einen Ordner ohne Typen, ein GIF auch, ausser der Ordner nennt es unter «Unverändert». Ist ein Bild zu klein für den Typ oder hat es Transparenz und der Typ ist JPG, sagt das Fenster es vor dem Hochladen.</p>
<p><strong>Unverändert:</strong> Nennt diese Zeile Dateiarten (z.B. «Animation · GIF, WEBP · bis 3 MB»), speichert die Ablage solche Dateien, wie sie sind: kein Ausschnitt, keine Fassungen, kein «Neu rechnen». Hat der Ordner auch einen Bildtyp, gilt das nur für Bilder, die sich bewegen; hat er einen Videotyp, prüft dieser jedes MP4.</p>
<section data-help-field="adjust_each">
<h4>Bilder einzeln anpassen</h4>
<p>Eingeschaltet öffnet sich nach dem Hochladen «Bild anpassen» für jedes Bild des Laufs, eines nach dem anderen («1 von 3», <strong>Nächstes Bild</strong>). Ausgeschaltet schneidet die Ablage selbst zu: sie nimmt die Mitte in der Form des Typs. Das lässt sich jederzeit nachholen: in der Vorschau oder im <strong>⋮</strong> der Datei <strong>Bild anpassen …</strong>. Ein Bild mit Transparenz in einem JPG-Typ wartet auf «Bild anpassen» (dort ist WebP vorgewählt); bis dahin steht <strong>Fassungen fehlen</strong> an der Zeile.</p>
</section>
<p>«Bild anpassen» hat zwei Schritte. <strong>Ausschnitt wählen</strong>: Was im Rahmen liegt, sieht man auf der Website. Den Rahmen verschieben oder an den Ecken ziehen, dann <strong>Zuschneiden</strong>. Hat das Bild schon die Form des Typs, beginnt das Fenster gleich mit der Vorschau. <strong>Vorschau</strong>: links das Original, rechts unsere Fassung, mit ihrem Gewicht; die Trennlinie lässt sich ziehen. <strong>Übernehmen</strong> rechnet die Fassungen mit diesem Ausschnitt und diesen Einstellungen, <strong>Ausschnitt ändern</strong> geht zurück zum ersten Schritt. Schliessen ohne Übernehmen ändert nichts.</p>
<section data-help-field="adjust_type">
<h4>Bildtyp</h4>
<p>Nur in einem Ordner mit mehreren Bildtypen: nach welchem Typ das Bild gerechnet wird. Vorgewählt ist der bisherige. Ein anderer Typ hat meist eine andere Form; der Rahmen springt darum in die Mitte, so gross wie möglich. Erst <strong>Übernehmen</strong> rechnet das Bild nach dem neuen Typ.</p>
</section>
<section data-help-field="adjust_zoom">
<h4>Motiv heranholen</h4>
<p>Macht den Rahmen kleiner (näher heran) oder grösser (weiter weg); die Form bleibt die des Typs. <strong>Möglichst viel zeigen</strong> nimmt den grössten Rahmen, der ins Bild passt, <strong>In die Mitte</strong> setzt ihn in die Mitte. Mit der Tastatur: Pfeiltasten verschieben, Plus holt näher heran, Minus weiter weg.</p>
</section>
<section data-help-field="adjust_reserve">
<h4>Schärfe-Reserve</h4>
<p>Wie viel näher du noch heran kannst, bevor das Bild für die grösste Fassung des Typs zu wenige Bildpunkte hat und unscharf würde. Ist keine Reserve mehr da, lässt sich der Rahmen nicht kleiner ziehen.</p>
</section>
<section data-help-field="adjust_crop">
<h4>Links, Oben, Breite, Höhe</h4>
<p>Der Ausschnitt in Bildpunkten des Originals. Die Zahlen folgen dem Rahmen; ohne JavaScript stehen nur sie da. Der Server prüft sie: der Ausschnitt muss im Bild liegen und die Form des Typs haben.</p>
</section>
<section data-help-field="adjust_scale">
<h4>Ganzes Bild, 100 %, 200 %</h4>
<p><strong>Ganzes Bild</strong> zeigt die Fassung ganz im Fenster. 100 % heisst: ein Bildpunkt des Bildes auf einem Punkt deines Bildschirms. 200 % vergrössert das Doppelte, um Kanten und Rauschen zu beurteilen. Das Bild lässt sich verschieben.</p>
</section>
<section data-help-field="adjust_format">
<h4>Format</h4>
<p><strong>Vorgabe</strong> ist das Format des Bildtyps. WebP ist bei gleicher Qualität leichter als JPG. PNG verliert nichts, ist bei Fotos aber schwer. JPG kennt keine Transparenz und steht darum für ein Bild mit durchsichtigen Stellen nicht zur Wahl.</p>
</section>
<section data-help-field="adjust_sharpen">
<h4>Nachschärfen</h4>
<p>Beim Verkleinern wird ein Bild weicher; Nachschärfen gleicht das aus. <strong>Vorgabe</strong> ist die Stufe des Bildtyps. Zu stark geschärft zeigt helle Säume an Kanten: in der Vorschau bei 100 % prüfen.</p>
</section>
<section data-help-field="adjust_quality">
<h4>Qualität (JPG-Stufe, WebP-Stufe)</h4>
<p>Eine höhere Stufe sieht besser aus und wiegt mehr. <strong>Vorgabe</strong> ist die Stufe des Bildtyps für dieses Format. PNG hat keine Stufe.</p>
</section>
<p><strong>Neu rechnen:</strong> Wird ein Bild in einen Ordner mit anderem Bildtyp verschoben, rechnet die Ablage seine Fassungen neu, bei mehreren Bildern eines nach dem anderen in einem Fenster («12 von 200»). Das <strong>×</strong> hält an; die übrigen Bilder behalten die Markierung <strong>Typ passt nicht zum Ordner</strong>, und über der Liste steht «… Bilder warten auf neue Fassungen» mit <strong>Neu rechnen</strong>. Dasselbe steht da, wenn der Entwickler die Typen eines Ordners geändert hat. Fehlt die Zeile trotz Markierung, hat der Entwickler das Neurechnen wartender Bilder für diese Installation ausgeschaltet oder dir fehlt das Recht «verwalten». Ausgeschaltet rechnet auch ein verschobener Ordner oder ein anderes Bildprofil nichts neu; ein verschobenes Bild schon. In einen Ordner mit Typen lässt sich nur verschieben, was er nimmt.</p>
<p><strong>Alter Stand:</strong> Dieses Bild wurde von der bisherigen Website übernommen, wie es war. Es wartet nicht auf <strong>Neu rechnen</strong> und bleibt auch beim Verschieben unverändert. Neu gerechnet wird es erst, wenn es jemand im Bildfeld einer Seite wählt, deren Ordner einen Bildtyp hat, wenn du in <strong>Bild anpassen</strong> etwas übernimmst oder wenn du die Datei ersetzt. Danach ist die Markierung weg. Ein übernommenes Video trägt sie auch; seine Dateien rechnet die Ablage nie um.</p>
<p>Gibt es im Zielordner mit Bildtyp schon ein Bild mit derselben Adresse (z.B. <code>foto.jpg</code> und <code>foto.png</code>), bekommt das verschobene eine neue: <code>foto-2</code>, wie beim Hochladen. Seine Adresse ändert sich durch das Verschieben ohnehin.</p>

<?= $this->partial('Documents/DriveController/video.help', [], 'Z77\\Module\\Dms') ?>

<h3>Mehrere Dateien auf einmal</h3>
<p>Das Kästchen an einer Zeile wählt die Datei aus; darauf erscheint eine Leiste mit Anzahl, <strong>Alle</strong>, <strong>Keine</strong>, <strong>Verschieben</strong> und <strong>Löschen</strong> (höchstens 500 Dateien, nur Dateien, keine Ordner). Dateien, für die dir das Recht fehlt, werden übersprungen und in der Meldung genannt.</p>

<h3>Löschen und Papierkorb</h3>
<p><strong>Löschen</strong> legt eine Datei in den <strong>Papierkorb</strong>. Sie wird ab sofort nicht mehr ausgeliefert, bleibt aber erhalten (Aufbewahrung).</p>
<p>Der <strong>Papierkorb</strong> ist eine Liste in einem Fenster: Name, Ordner, Datum der Löschung, Grösse; zuletzt Gelöschtes steht oben. Ein Klick auf einen Wert sucht in dieser Spalte (beim Datum ein Tag, ein Monat oder ein Jahr: <code>20.12.2026</code>, <code>12.2026</code>, <code>2026</code>), ein Klick auf den Titel sortiert, <strong>Zurücksetzen</strong> hebt beides auf. Ein Strich beim Ordner heisst: den Ordner gibt es nicht mehr, oder du darfst ihn nicht sehen.</p>
<p>Das <strong>⋮</strong> links in der Zeile: <strong>Wiederherstellen</strong> legt die Datei in ihren Ordner zurück (gibt es den Ordner nicht mehr, geht das nicht), <strong>Endgültig löschen</strong> entfernt Datei und Eintrag unwiderruflich. <strong>Papierkorb leeren …</strong> löscht nach einer Bestätigung alles endgültig, was du löschen darfst, immer den ganzen Papierkorb, auch wenn die Liste gerade nur gesuchte Dateien zeigt.</p>
<p>Eine Datei mit laufender <strong>Aufbewahrungsfrist</strong> bleibt im Papierkorb, bis die Frist abgelaufen ist (die Frist gilt bis und mit ihrem letzten Tag; die Meldung nennt das Datum). So eine Frist setzt ein Modul, zum Beispiel für das Foto eines verbuchten Belegs: 10 Jahre ab Ende des Geschäftsjahrs. Löschen in den Papierkorb und Wiederherstellen gehen auch während der Frist.</p>

<h3>Öffentlich, geschützt, versiegelt</h3>
<ul>
    <li><strong>Öffentlich</strong>: für alle ohne Login abrufbar unter <code>/media/…</code> (Bilder der Website). Gilt für alles darunter, solange ein Unterordner nichts anderes sagt.</li>
    <li><strong>Geschützt</strong>: nur mit Login und Leserecht. Das ist der Normalfall.</li>
    <li><strong>Versiegelt</strong>: nie öffentlich; auch kein Unterordner darunter kann öffentlich werden.</li>
</ul>
<p>Ohne eigene Einstellung erbt ein Ordner oder eine Datei den Modus vom Ordner darüber; das Menü ⋮ zeigt, was tatsächlich gilt. Den Modus und die Rechte änderst du mit <strong>Bearbeiten</strong>.</p>
<p><strong>Bilder im Web ohne Metadaten:</strong> Ein öffentliches Bild geht ohne die versteckten Angaben der Kamera ins Web (Aufnahmeort, Gerät, Datum, Copyright). Ein Handyfoto steht dabei richtig herum, die Farben bleiben. In der Ablage selbst bleibt das Original unverändert: Öffnen und Download mit Login liefern es mit allen Angaben.</p>
<p>Bilder in den Formaten HEIC, AVIF und TIFF lassen sich nicht ohne Metadaten ausliefern, ebenso beschädigte Bilddateien. Ihr Original ist darum auch in einem öffentlichen Ordner nicht im Web abrufbar; die Zeile und die Vorschau zeigen <strong>Original nicht öffentlich abrufbar</strong>, ein Bildfeld der Website nimmt so ein Bild nicht an. Abhilfe: das Bild als JPEG, PNG oder WebP speichern und neu hochladen.</p>

<h3>Grosse Videos und Downloads</h3>
<p><strong>Öffnen</strong> spielt Video und Audio im Browser ab. Formate, die ein Browser nicht abspielen kann (z.B. WMV, AVI, MKV), zeigen einen Hinweis und einen Download. Grosse Dateien kommen beim <strong>Download</strong> in Stücken herunter; der Fortschritt steht im Meldungsbereich.</p>

<h3>Noch nicht verfügbar</h3>
<p>Mehrere Dateien als <strong>ZIP herunterladen</strong> gibt es in der Ablage noch nicht, ebenso <strong>Freigabe-Links</strong> für Personen ohne Login und das Senden einer Datei <strong>per E-Mail</strong> aus der Ablage. Das folgt.</p>
