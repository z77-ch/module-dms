<?php
/**
 * Help of the Drive's combined edit dialog — «Ordner bearbeiten» / «Dokument bearbeiten»
 * (ADR-048). A general part and a section per field (`name`, `display_name`, `key`, `profile`,
 * `alt`, `caption` — the per-language image texts' `data-help-key` —, `mode`, and the ACL capture
 * `subject`). The dialog shows labels only (backend-screen.md §5); its explanations are here.
 *
 * NOT attached to the dialog: the Drive opens its dialogs through the popup channel
 * (`data-fetch-get`), which has no help trigger — only a window (ADR-047) shows one. Until the
 * Drive dialogs become windows this file is knowledge of the KI-Assistent (ADR-055 — every
 * `*.help.tpl.php` is indexed) and its sections are ready for `combinedEdit()` to attach.
 */
?>
<h3>Ordner oder Datei bearbeiten</h3>
<p>Ordner oder Datei umbenennen, öffentlich, geschützt oder versiegelt ausliefern, Alt-Text und Bildunterschrift eines Bildes, <strong>Zugriffsrechte</strong> vergeben (wer lesen, schreiben, verwalten darf).</p>
<p>Den Dialog öffnet nur, wer das Recht <strong>Verwalten</strong> hat.</p>
<p><strong>Speichern</strong> übernimmt nur, was du geändert hast. Rechte werden sofort mit <strong>Recht hinzufügen</strong> bzw. <strong>Entfernen</strong> gespeichert, dafür braucht es kein Speichern.</p>

<section data-help-field="name">
<h3>Ordnername</h3>
<p>Der Name im Ordnerbaum. Er ist auch Teil der Web-Adresse (<code>/media/…</code>) der öffentlichen Dateien darin: ein umbenannter Ordner ändert diese Adressen. Gesperrt ist der Name beim Drive selbst, bei Bereichen, die ein Modul angelegt hat, und bei einem Bereich, wenn du nicht Super-User bist.</p>
<p>Welche Typen ein Ordner nimmt, hängt an seinem Weg im Baum. Darum weist die Ablage einen neuen Namen ab, wenn der Ordner oder einer darunter dadurch andere Typen bekäme und Dateien darin liegen; die Meldung nennt den Ordner und eine Datei. Dasselbe gilt beim Verschieben eines Ordners. Frei sind leere Ordner und jede Änderung, bei der die Typen gleich bleiben. Dateien im Papierkorb zählen nicht.</p>
</section>

<section data-help-field="display_name">
<h3>Anzeigename</h3>
<p>Der Name der Datei in der Ablage. Darunter steht der Name der hochgeladenen <strong>Originaldatei</strong>; er bleibt unverändert. Die Web-Adresse einer öffentlichen Datei bleibt beim Umbenennen gleich.</p>
</section>

<section data-help-field="key">
<h3>Key</h3>
<p>Nur für den Super-User, nur bei einem von Hand angelegten Bereich: eine stabile Adresse (nur Kleinbuchstaben, Ziffern und Bindestrich, eindeutig), über die ein Modul oder ein Navigationseintrag den Drive direkt in diesem Bereich öffnet. Leer = kein Key. Bereiche eines Moduls haben einen festen Key (Modul-Adresse); er steht dann nur zur Ansicht da. Die Konfiguration der Bild- und Videotypen nennt den Bereich bei seinem Key (ohne Key bei seinem Namen): Ein neuer Key wird abgewiesen, wenn ein Ordner mit Dateien dadurch andere Typen bekäme.</p>
</section>

<section data-help-field="profile">
<h3>Dieser Ordner nimmt, Bildprofil</h3>
<p>Steht im Dialog <strong>Dieser Ordner nimmt: …</strong>, hat der Entwickler dem Ordner in der Konfiguration Typen gegeben: Bildtypen, Videotypen oder solche, die eine Datei unverändert nehmen; dahinter steht der Weg, für den die Zeile gilt (<code>*</code> = ein beliebiger Ordner). Das lässt sich hier nur ansehen, nicht ändern. Der Ordner nimmt dann nur Dateien dieser Typen, und das Feld «Bildprofil» fehlt.</p>
<p><strong>Bildprofil</strong> gibt es in den übrigen Ordnern: welche Bildgrössen beim Hochladen in diesen Ordner erstellt werden (z.B. für Slider, Galerie, Vorschaubild). Gilt auch für die Unterordner, solange sie kein eigenes Profil haben. «Geerbt / keines» nimmt das Profil des Ordners darüber, sonst das Profil «default» des Bereichs (falls definiert), sonst nur die Standard-Grössen. Die Profile legt der Entwickler pro Bereich fest; das Feld erscheint nur, wenn es welche gibt. Ein geändertes Profil gilt nur für neue Uploads; schon vorhandene Bilder bleiben, wie sie sind.</p>
</section>

<h3>Bildtexte</h3>
<p>Nur bei Bildern, je Sprache ein Feld (Alt-Text DE, Alt-Text EN …). Leer = in dieser Sprache gilt der Text der Standardsprache.</p>
<section data-help-field="alt">
<h4>Alt-Text</h4>
<p>Beschreibt das Bild für Screenreader (Barrierefreiheit) und Suchmaschinen (SEO).</p>
</section>
<section data-help-field="caption">
<h4>Bildunterschrift</h4>
<p>Steht auf der Website unter dem Bild, wo die Seite eine vorsieht.</p>
</section>

<section data-help-field="mode">
<h3>Auslieferungs-Modus</h3>
<ul>
    <li><strong>Geerbt</strong>: Es gilt der Modus des Ordners darüber («Effektiv aktuell» zeigt, welcher).</li>
    <li><strong>Geschützt</strong>: nur mit Login und Leserecht abrufbar.</li>
    <li><strong>Öffentlich</strong>: für alle ohne Login unter <code>/media/…</code> abrufbar, auch alles darunter, was erbt. Nur für Inhalte der Website wählen.</li>
    <li><strong>Versiegelt</strong>: wird nie öffentlich ausgeliefert, auch kein Unterordner. Ist ein Ordner darüber versiegelt, sind die offeneren Modi gesperrt.</li>
</ul>
<p>Der Drive selbst hat keinen eigenen Modus; ohne Einstellung ist alles geschützt.</p>
</section>

<section data-help-field="subject">
<h3>Zugriffsrechte</h3>
<p>Ein Recht gilt für diesen Ordner und alles darin. Eine Regel nennt eine <strong>Rolle</strong> (z.B. <code>editor</code>, <code>member</code>) oder eine <strong>Benutzer-ID</strong> und ein Recht:</p>
<ul>
    <li><strong>Lesen</strong>: sehen, öffnen, herunterladen.</li>
    <li><strong>Schreiben</strong>: dazu hochladen, Unterordner anlegen, Dateien hineinverschieben und die Reihenfolge ändern.</li>
    <li><strong>Verwalten</strong>: dazu umbenennen, verschieben, löschen, aktiv schalten, Modus ändern und Rechte vergeben.</li>
</ul>
<p>Es gilt das höchste Recht aus allen passenden Regeln auf dem Ordner und den Ordnern darüber. Wer eine Datei hochgeladen hat, darf sie immer verwalten; der Super-User darf alles. Ein Admin hat ohne Regel <strong>kein</strong> Recht in der Ablage. Rechte auf dem Drive selbst und auf einem Bereich vergibt nur der Super-User. Das gilt in jedem Modus: <strong>Öffentlich</strong> heisst nur, dass jeder die Dateien über ihre Web-Adresse <code>/media/…</code> abrufen kann. In der Ablage sieht und ändert sie trotzdem nur, wer hier ein Recht hat.</p>
</section>
