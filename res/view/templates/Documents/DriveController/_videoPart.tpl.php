<?php
/**
 * DMS Drive — the parts of «Video zuordnen» (`_video`) that follow the assignment, each replaced by
 * its id on every change:
 *
 *   - `head`     the type (a line, or the select «Videotyp» when several types fit) and, for a new
 *                video, its name;
 *   - `sizes`    a select per size with its state, the small posters, and the screen «Poster ändern»
 *                with a tab per size that has a file;
 *   - `misfits`  the files that fit no size, with the reason.
 *
 * A stage (`data-video-stage`) stands only for a size that has a file. It has the shape of that file and
 * shows it whole: how the website shows the video is its CSS, unknown here (owner 2026-12-29). It
 * carries what the script plays there: the key of the file, for a stored one its address and its stored
 * poster. `data-w` = the width of the size, which limits the width of the poster.
 *
 * @var 'head'|'sizes'|'misfits' $part
 * @var array $video {@see \Z77\Module\Dms\Ui\VideoAssignTrait::videoVm()}
 */
$v     = $video;
$filled = array_values(array_filter($v['rows'], static fn (array $row): bool => $row['key'] !== null));
$stage  = static function (array $row, bool $large): string {
    $attrs = [
        'class'              => 'dms-video__stage' . ($large ? ' dms-video__stage--large' : ''),
        'style'              => '--video-w:' . (int) $row['fileW'] . ';--video-h:' . (int) $row['fileH'],
        'role'               => 'img',
        'aria-label'         => ($large ? 'Film in der Grösse ' : 'Poster ') . $row['label'],
        'data-video-stage'   => $row['name'],
        'data-key'           => (string) $row['key'],
        'data-w'             => (string) $row['w'],
    ] + ($row['duration'] !== null ? ['data-duration' => (string) $row['duration']] : [])
      + ($row['url'] !== null ? ['data-url' => $row['url']] : [])
      + ($row['poster'] !== null ? ['data-poster' => $row['poster']] : []);
    $html = '';
    foreach ($attrs as $name => $value) {
        $html .= ' ' . $name . '="' . e((string) $value) . '"';
    }

    return '<div' . $html . '></div>';
};
?>
<?php if ($part === 'head'): $several = count($v['types']) > 1; ?>
<div id="dms-video-head" data-video-only="assign" data-type-label="<?= e($v['typeLabel']) ?>">
    <?php if (!$several): ?>
    <p class="be-list__cell--muted dms-video__line"><?= e(($v['stored'] ? $v['name'] . ', ' : '') . 'Videotyp: ' . $v['typeLine']) ?></p>
    <input type="hidden" name="type" value="<?= e($v['type']) ?>">
    <?php endif; ?>
    <?php if ($several || !$v['stored']): ?>
    <div class="be-form__grid<?= $several && !$v['stored'] ? '' : ' be-form__grid--single' ?>">
        <?php if ($several): ?>
        <div class="be-form__field">
            <label for="dms-video-type">Videotyp</label>
            <select id="dms-video-type" name="type" data-help-key="video_type">
                <?php foreach ($v['types'] as $type): ?>
                <option value="<?= e($type['name']) ?>"<?= $type['name'] === $v['type'] ? ' selected' : '' ?>><?= e($type['line']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <?php if (!$v['stored']): ?>
        <div class="be-form__field">
            <label for="dms-video-name">Name</label>
            <input type="text" id="dms-video-name" name="name" value="<?= e($v['name']) ?>" maxlength="255" data-help-key="video_name">
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>
<?php elseif ($part === 'sizes'): ?>
<div id="dms-video-sizes" data-type="<?= e($v['type']) ?>">
    <div data-video-only="assign">
        <p class="be-form__section">Grössen</p>
        <div class="be-form__grid">
            <?php foreach ($v['rows'] as $row): $id = 'dms-video-size-' . $row['name']; ?>
            <div class="be-form__field">
                <label for="<?= e($id) ?>"><?= e($row['label'] . ' · ' . $row['w'] . ' × ' . $row['h']) ?></label>
                <select id="<?= e($id) ?>" name="assign[<?= e($row['name']) ?>]" data-video-size="<?= e($row['name']) ?>" data-help-key="video_size">
                    <?php foreach ($row['options'] as $key => $label): ?>
                    <option value="<?= e((string) $key) ?>"<?= $row['key'] === (string) $key ? ' selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                    <?php if (!$row['required']): ?>
                    <option value=""<?= $row['key'] === null ? ' selected' : '' ?>>keine Datei</option>
                    <?php endif; ?>
                </select>
                <p class="dms-video__state">
                    <?php if ($row['key'] === null): ?>
                    <span class="be-list__cell--muted"><?= e($row['missing']) ?></span>
                    <?php else: ?>
                    <?php if ($row['passes']): ?>
                    <span class="badge badge--success">passt</span>
                    <?php else: ?>
                    <span class="badge badge--warning">kleiner als Videotyp</span>
                    <?php endif; ?>
                    <span><?= e($row['facts']) ?></span>
                    <?php endif; ?>
                </p>
                <?php foreach ($row['hints'] as $hint): ?>
                <p class="be-form__hint"><?= e($hint) ?></p>
                <?php endforeach; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <?php if ($filled !== []): ?>
        <p class="be-form__section">Poster</p>
        <div class="be-form__grid">
            <?php // An empty size keeps its cell, so each poster stands below its size. ?>
            <?php foreach ($v['rows'] as $row): ?>
            <div><?= $row['key'] !== null ? $stage($row, false) : '' ?></div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>
    <div data-video-only="poster" hidden>
        <p class="be-list__cell--muted dms-video__line" data-video-caption></p>
        <?php if ($v['missing'] === []): ?>
        <p class="dms-video__line"><span class="badge badge--success">alle Grössen da</span></p>
        <?php else: foreach ($v['missing'] as $line): ?>
        <p class="be-list__cell--muted dms-video__line"><?= e($line) ?></p>
        <?php endforeach; endif; ?>
        <div class="dms-adjust__crop">
            <div>
                <?php foreach ($filled as $i => $row): ?>
                <div class="dms-adjust__mat" data-video-pane="<?= e($row['name']) ?>"<?= $i > 0 ? ' hidden' : '' ?>><?= $stage($row, true) ?></div>
                <?php endforeach; ?>
                <div class="be-viewtabs dms-video__tabs" role="group" aria-label="Grösse">
                    <?php foreach ($filled as $i => $row): ?>
                    <button type="button" class="be-viewtabs__tab<?= $i === 0 ? ' is-active' : '' ?>" data-video-tab="<?= e($row['name']) ?>" aria-pressed="<?= $i === 0 ? 'true' : 'false' ?>"><?= e($row['label']) ?></button>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="dms-adjust__panel">
                <div class="be-form__field">
                    <label for="dms-video-time">Zeitpunkt</label>
                    <input type="range" id="dms-video-time" class="dms-adjust__range" min="0" max="0" step="0.1" value="0" data-video-time data-help-key="video_time">
                    <span class="dms-adjust__ends" aria-hidden="true"><span>0:00</span><span data-video-end></span></span>
                    <span data-video-now></span>
                </div>
                <div><button type="button" class="be-btn be-btn--ghost" data-video-play>Abspielen</button></div>
            </div>
        </div>
    </div>
</div>
<?php elseif ($part === 'misfits'): ?>
<div id="dms-video-misfits">
    <?php if ($v['misfits'] !== []): ?>
    <ul class="z77-upload__list">
        <?php foreach ($v['misfits'] as $row): ?>
        <li class="z77-upload-row z77-upload-row--error">
            <span class="z77-upload-row__name"><?= e($row['name']) ?></span>
            <span class="z77-upload-row__status"><span class="z77-upload-row__icon" aria-hidden="true">!</span><span>nicht gespeichert</span></span>
            <span class="z77-upload-row__message"><?= e($row['reason']) ?></span>
        </li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>
</div>
<?php endif; ?>
