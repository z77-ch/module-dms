<?php
/**
 * Help of the media picker of one folder (ADR-048; attached by `MediaSlotTrait::pickSlotWindow()`).
 * Why a picture is missing under «Aus dem Drive», and what happens to the original — both kept off
 * the screen (owner 2026-12-29). Also prompt material of the KI-Assistent (ADR-055).
 */
?>
<h3>Bild oder Video auswählen</h3>
<p>Das Feld gehört zu einem festen Ordner im Drive. Dieser Ordner bestimmt, was möglich ist. Du musst weder einen Ordner noch einen Typ wählen. Steht im Fenster keine Zeile «Bildtyp», «Videotyp» oder «Unverändert», ist der Ordner an keinen Typ gebunden: Eine Datei wird gespeichert, wie sie ist, ein Bild in den üblichen Grössen.</p>

<p><strong>Das Feld nimmt eine Datei.</strong> Sobald du eine hochgeladen oder aus dem Drive übernommen hast, steht sie im Feld, und das Fenster schliesst sich.</p>

<h3>Hochladen</h3>
<p>Unter der Ablage steht, was schon im Ordner liegt. <strong>Ein Klick auf ein Bild oder ein Video wählt es</strong>, das Fenster schliesst sich. Was jetzt im Feld steht, ist umrandet.</p>
<p>Mit <strong>Dateien hierher ziehen</strong> oder <strong>auswählen</strong> lädst du neue Dateien in den Ordner. Gibt es den Ordner noch nicht, entsteht er mit der ersten Datei. Eine einzelne neue Datei steht danach gleich im Feld. Bei mehreren wählst du mit einem Klick.</p>
<p><strong>Das Bild liegt schon im Ordner</strong> (gleicher Name, gleicher Inhalt): Es gibt keine zweite Kopie, das vorhandene Bild kommt ins Feld. Mit <strong>Bilder einzeln anpassen</strong> öffnet sich vorher «Bild anpassen» für das vorhandene Bild. <strong>Eine Änderung daran gilt überall, wo dieses Bild verwendet wird.</strong> Anpassen darf es nur, wer es hochgeladen hat oder verwalten darf.</p>
<p><strong>Alter Stand: wird beim Wählen neu berechnet</strong> steht bei einem Bild, das von der bisherigen Website übernommen wurde. Dein Klick rechnet es auf den Bildtyp dieses Ordners, mit dem Ausschnitt in der Mitte. Darfst du es anpassen, öffnet sich gleich «Bild anpassen». <strong>Der neue Ausschnitt gilt sofort überall, wo dieses Bild verwendet wird</strong>, auch wenn du das Formular danach nicht speicherst. Steht nur «Alter Stand», wird nichts gerechnet, zum Beispiel bei einem animierten GIF.</p>
<ul>
    <li>Der Bildtyp ergibt sich aus der Form: hoch oder quer.</li>
    <li>Ein zu kleines Bild wird gespeichert, mit einem Hinweis. Es wird nicht vergrössert.</li>
</ul>

<section data-help-field="adjust_each">
<h3>Bilder einzeln anpassen</h3>
<p>Der Schalter steht auf beiden Reitern und gilt für beide.</p>
<ul>
    <li><strong>Eingeschaltet:</strong> Nach dem Hochladen oder dem Übernehmen aus dem Drive öffnet sich «Bild anpassen» mit Ausschnitt und Schärfe. Nach dem <strong>Übernehmen</strong> dort steht das Bild im Feld.</li>
    <li><strong>Ausgeschaltet:</strong> Das Bild steht gleich im Feld. Der Bildtyp ergibt sich aus der Form, der Ausschnitt liegt in der Mitte.</li>
</ul>
</section>

<h3>Videos</h3>
<p>Nimmt der Ordner Videos (Zeile «Videotyp»), ziehst du die MP4-Dateien <strong>eines</strong> Videos zusammen in die Ablage, eine je Grösse. Danach öffnet sich «Video zuordnen»; erst <strong>Übernehmen</strong> speichert das Video. Kam es allein, steht es danach gleich im Feld.</p>
<ul>
    <li><strong>Das Feld ist leer oder enthält ein Bild:</strong> Es entsteht ein neues Video.</li>
    <li><strong>Das Feld enthält schon ein Video dieses Ordners:</strong> Neue MP4 ergänzen dieses Video, zum Beispiel um die Grösse für das Handy. Auch das Poster lässt sich ändern. Die Änderung gilt überall, wo das Video verwendet wird.</li>
    <li><strong>Ein ganz anderes Video:</strong> zuerst im Formular <strong>Entfernen</strong>, dann hochladen.</li>
    <li><strong>Ergänzen, das Poster ändern, eine vorhandene Grösse ersetzen oder wegnehmen</strong> darf jeder, der in diesen Ordner hochladen darf, auch beim Video einer anderen Person. <strong>Eine ersetzte oder weggenommene Datei ist danach gelöscht.</strong> Die führende Datei des Videos lässt sich nur ersetzen, nicht wegnehmen.</li>
    <li><strong>Ein neues Video mit dem Namen eines vorhandenen:</strong> Überschreiben darf es nur, wer das vorhandene Video hochgeladen hat oder verwalten darf.</li>
</ul>

<h3>Unverändert</h3>
<p>Steht im Fenster die Zeile «Unverändert», nimmt der Ordner die genannten Dateien, wie sie sind, zum Beispiel ein animiertes GIF oder eine Lottie-Animation (JSON). Es gibt dafür weder «Bild anpassen» noch «Video zuordnen»; die Datei muss vorher fertig sein.</p>
<ul>
    <li>Hat der Ordner auch einen Bildtyp, gilt das nur für Bilder, die sich bewegen. Ein Bild ohne Bewegung (JPG, PNG, WebP) bekommt den Bildtyp. Ein GIF ohne Bewegung wird abgelehnt: als JPG, PNG oder WebP hochladen.</li>
    <li>Hat der Ordner einen Videotyp, wird jedes MP4 von ihm geprüft.</li>
    <li>Eine Lottie-Animation darf höchstens 2 MB gross sein. Abgelehnt wird sie, wenn sie Skript (Expressions), HTML oder Adressen enthält. Abhilfe beim Exportieren: Expressions umwandeln, Bilder einbetten, Schriften als Formen speichern.</li>
</ul>

<h3>Aus dem Drive</h3>
<p>Diesen Reiter gibt es nur, wenn das Feld und sein Ordner Bilder nehmen. Videos kommen immer über das Hochladen.</p>
<p>Zeigt die Bilder aus allen Ordnern, die du lesen darfst, die neusten zuerst. <strong>Ordner</strong> grenzt auf einen Ordner und seine Unterordner ein.</p>
<p>Fahre mit der Maus über ein Bild oder klicke darauf (am Handy geht auch der Info-Knopf): Die Vergrösserung zeigt das ganze Bild, seinen Ordner und seine Masse. <strong>Übernehmen</strong> legt eine Kopie in den Ordner des Feldes und wählt sie. Mit <strong>Bilder einzeln anpassen</strong> öffnet sich vorher «Bild anpassen».</p>
<p><strong>Das Original bleibt, wo es ist, und wie es ist.</strong> Die Kopie hat ihren eigenen Ausschnitt; Alternativtext und Bildlegende kommen mit. Wird das Original später geändert oder gelöscht, bleibt die Kopie. Liegt dasselbe Bild schon im Ordner, gibt es keine zweite Kopie: Das vorhandene kommt ins Feld. <strong>Passt du es an, gilt die Änderung überall, wo es verwendet wird.</strong> Darfst du es nicht anpassen, wird es gewählt, wie es ist.</p>
<p>Schliesst du «Bild anpassen» ohne Übernehmen, bleibt das Feld, wie es war, und es entsteht keine Kopie.</p>

<h3>Warum fehlt ein Bild?</h3>
<ul>
    <li>Es ist <strong>zu klein</strong> für alle Bildtypen dieses Ordners. Hochladen geht trotzdem.</li>
    <li>Es ist durchsichtig, und der Ordner speichert nur JPG.</li>
    <li>Es ist kein JPG, PNG oder WebP, oder es ist eine Animation. Videos und Animationen kommen nur über das Hochladen.</li>
    <li>Es ist inaktiv oder versiegelt.</li>
    <li>Du darfst den Ordner nicht lesen.</li>
</ul>
