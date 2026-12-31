<?php
/**
 * Help of the window «Video zuordnen» / «Video anpassen» (ADR-048). It is rendered inside the Drive's help
 * (`list.help`), which the «?» of the dialog opens; the sections belong to its fields (`data-help-key`).
 * On its own it is a topic of the KI-Assistent (ADR-055).
 */
?>
<h3>Videos für die Website: «Video zuordnen»</h3>
<p>Ein Video der Website (Slider, Kachel) hochladen, seine Dateien den Grössen zuordnen, das Poster wählen, später eine Grösse ergänzen oder ersetzen.</p>
<p>Ein Ordner kann einen <strong>Videotyp</strong> haben (z.B. «Slider · 1920 × 800, 768 × 1024 · MP4»): Ein Video besteht dann aus einer MP4-Datei je Grösse, zum Beispiel eine für den Computer und eine fürs Handy. Die Ablage rechnet Videos nicht um, sie prüft sie. Steht beim Ordner statt eines Videotyps eine Zeile «Unverändert» mit MP4, nimmt er einen Film jeder Grösse, wie er ist, ohne «Video zuordnen».</p>
<p>Lade alle Dateien <strong>eines</strong> Videos zusammen hoch. Danach öffnet sich «Video zuordnen». Gespeichert ist bis dahin nichts, erst <strong>Übernehmen</strong> speichert; schliessen verwirft die Dateien. Eine vergessene Datei ziehst du einfach in dieses Fenster.</p>
<p>Eine Datei wird abgelehnt, wenn sie zu klein ist, die falsche Form hat oder nicht als <strong>H.264</strong> gespeichert ist (Handys speichern oft HEVC). Der Grund steht bei der Datei. Abhilfe: das Video mit H.264 und den verlangten Massen neu exportieren.</p>
<section data-help-field="video_type">
<h4>Videotyp</h4>
<p>Erscheint nur, wenn mehrere Videotypen des Ordners zu den Dateien passen. Titel, Grössen und Poster folgen der Wahl.</p>
</section>
<section data-help-field="video_name">
<h4>Name</h4>
<p>Der Name des Videos in der Ablage; vorgeschlagen ist der Name der grössten Datei. Gibt es im Ordner schon ein Video mit diesem Namen, fragt das Fenster: <strong>Überschreiben</strong> ersetzt alle Grössen und das Poster des alten, seine Adresse und seine Verwendungen bleiben. <strong>Abbrechen</strong> führt zurück, dort lässt sich der Name ändern.</p>
</section>
<section data-help-field="video_size">
<h4>Grössen</h4>
<p>Jede Grösse nimmt eine Datei. Vorgewählt ist sie nach ihren Massen; die Auswahl zeigt nur Dateien, die dort passen. Eine Datei füllt nur eine Grösse: wählst du sie an einer anderen Stelle, wird die bisherige frei.</p>
<p>Eine Grösse darf leer bleiben. Ergänzen lässt sie sich später: <strong>Video anpassen …</strong> im <strong>⋮</strong> oder in der Vorschau des Videos, die Datei ins Fenster ziehen, <strong>Übernehmen</strong>. Dort ersetzt du auch eine Grösse oder nimmst sie weg. Die führende Datei des Videos lässt sich nur ersetzen, nicht wegnehmen.</p>
</section>
<section data-help-field="video_time">
<h4>Poster ändern: Zeitpunkt</h4>
<p>Das <strong>Poster</strong> ist das Bild, das vor dem Abspielen steht. Der Browser nimmt es selbst aus dem Film. <strong>Poster ändern</strong> zeigt jede Datei ganz, mit einem Reiter je Grösse, die eine Datei hat. Was der Regler zeigt, ist das Poster; der Zeitpunkt gilt für alle Dateien, jede bekommt ihr eigenes Bild. <strong>Zurück</strong> führt zu den Grössen, <strong>Übernehmen</strong> speichert alles.</p>
<p>Kann dein Browser den Film nicht zeigen, speichert «Übernehmen» das Video ohne Poster; in der Liste steht dann <strong>Poster fehlt</strong>.</p>
</section>
<p>An der Zeile eines Videos kann stehen: <strong>Grösse Mobile fehlt</strong> (für diese Grösse gibt es keine Datei), <strong>Poster fehlt</strong> (kein Standbild, bis das Video läuft), <strong>Kleiner als Videotyp</strong> (der Entwickler hat die Masse erhöht) oder <strong>Typ passt nicht zum Ordner</strong> (das Video wurde verschoben, oder der Entwickler hat die Typen des Ordners geändert). Das Video bleibt, wie es ist, bis jemand es ersetzt.</p>
