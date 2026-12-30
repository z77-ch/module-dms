<?php

declare(strict_types=1);

namespace Z77\Module\Dms\Videos;

/**
 * What {@see Mp4Probe} read from the header of a video file: accepted with its facts, or refused
 * with a typed reason. Everything here is what the file DECLARES; no picture was decoded.
 *
 * `width` / `height` are the DISPLAY size (pixel aspect included, turned as the file says) — the
 * size a page shows and the size the check against a configured size uses. `codedWidth` /
 * `codedHeight` are the stored size BEFORE the turn. Of a refused file only `refusal`, `detail`
 * and, for a codec refusal, `codec` / `profile` mean something.
 */
final class VideoInfo
{
    /** Sample-entry names → what a person knows the codec by. */
    private const CODEC_NAMES = [
        'avc1' => 'H.264', 'avc3' => 'H.264',
        'hvc1' => 'HEVC (H.265)', 'hev1' => 'HEVC (H.265)',
        'dvh1' => 'Dolby Vision', 'dvhe' => 'Dolby Vision', 'dva1' => 'Dolby Vision', 'dvav' => 'Dolby Vision',
        'av01' => 'AV1', 'vp08' => 'VP8', 'vp09' => 'VP9', 'mp4v' => 'MPEG-4 Visual',
    ];

    /**
     * @param ?float          $duration seconds; null when the header states none (0 or «unknown»)
     * @param int             $rotation clockwise turn at display: 0, 90, 180 or 270
     * @param string          $codec    the sample entry's four-letter name, printable characters only
     * @param int             $profile  H.264 profile_idc (66, 77, 88, 100 when accepted)
     * @param int             $level    H.264 level_idc (41 = level 4.1)
     * @param list<VideoHint> $hints
     * @param string          $detail   English, for a log: what exactly did not fit
     */
    private function __construct(
        public readonly ?VideoRefusal $refusal,
        public readonly string $detail = '',
        public readonly int $width = 0,
        public readonly int $height = 0,
        public readonly int $codedWidth = 0,
        public readonly int $codedHeight = 0,
        public readonly int $rotation = 0,
        public readonly ?float $duration = null,
        public readonly string $codec = '',
        public readonly int $profile = 0,
        public readonly int $level = 0,
        public readonly array $hints = [],
    ) {
    }

    /** @param list<VideoHint> $hints */
    public static function accepted(
        int $width,
        int $height,
        int $codedWidth,
        int $codedHeight,
        int $rotation,
        ?float $duration,
        string $codec,
        int $profile,
        int $level,
        array $hints,
    ): self {
        return new self(null, '', $width, $height, $codedWidth, $codedHeight, $rotation, $duration, $codec, $profile, $level, $hints);
    }

    public static function refused(VideoRefusal $reason, string $detail, string $codec = '', int $profile = 0): self
    {
        return new self($reason, $detail, codec: $codec, profile: $profile);
    }

    /**
     * The facts of an accepted file as plain values, for the server's own record of a staged upload;
     * {@see fromFacts()} reads them back.
     *
     * @return array<string, mixed>
     */
    public function facts(): array
    {
        return [
            'width'       => $this->width,
            'height'      => $this->height,
            'codedWidth'  => $this->codedWidth,
            'codedHeight' => $this->codedHeight,
            'rotation'    => $this->rotation,
            'duration'    => $this->duration,
            'codec'       => $this->codec,
            'profile'     => $this->profile,
            'level'       => $this->level,
            'hints'       => array_map(static fn (VideoHint $hint): string => $hint->value, $this->hints),
        ];
    }

    /** @param array<string, mixed> $facts what {@see facts()} wrote */
    public static function fromFacts(array $facts): self
    {
        return self::accepted(
            (int) $facts['width'],
            (int) $facts['height'],
            (int) $facts['codedWidth'],
            (int) $facts['codedHeight'],
            (int) $facts['rotation'],
            $facts['duration'] === null ? null : (float) $facts['duration'],
            (string) $facts['codec'],
            (int) $facts['profile'],
            (int) $facts['level'],
            array_map(static fn (string $hint): VideoHint => VideoHint::from($hint), $facts['hints']),
        );
    }

    public function isAccepted(): bool
    {
        return $this->refusal === null;
    }

    public function hasHint(VideoHint $hint): bool
    {
        return in_array($hint, $this->hints, true);
    }

    /** The codec as a person knows it; an unknown one by its four-letter name. */
    public function codecName(): string
    {
        return self::CODEC_NAMES[$this->codec] ?? "«{$this->codec}»";
    }

    /** The German line for the person: why the file is refused and what helps; '' when accepted. */
    public function message(): string
    {
        $export = 'Bitte als MP4 mit H.264 exportieren.';

        return match ($this->refusal) {
            null                             => '',
            VideoRefusal::Unreadable         => 'Die Datei lässt sich nicht lesen.',
            VideoRefusal::NotMp4             => "Das ist keine MP4-Datei. {$export}",
            VideoRefusal::QuickTime          => "Das ist eine QuickTime-Datei (MOV). {$export}",
            VideoRefusal::Truncated          => 'Die Datei ist unvollständig. Bitte neu exportieren oder nochmals kopieren.',
            VideoRefusal::NoHeader           => 'Der Datei fehlt der Kopf mit den Videoangaben. Bitte neu exportieren.',
            VideoRefusal::Malformed,
            VideoRefusal::TooComplex         => "Der Aufbau der Datei ist fehlerhaft oder zu verschachtelt. {$export}",
            VideoRefusal::CompressedHeader   => "Der Kopf der Datei ist komprimiert. {$export}",
            VideoRefusal::Encrypted          => 'Das Video ist verschlüsselt (Kopierschutz).',
            VideoRefusal::NoVideoTrack       => 'Die Datei enthält keine aktive Bildspur.',
            VideoRefusal::SeveralVideoTracks => 'Die Datei enthält mehrere Bildspuren. Bitte mit nur einer exportieren.',
            VideoRefusal::Codec              => "Das Video ist mit {$this->codecName()} kodiert; das spielen nicht alle Browser. {$export}",
            VideoRefusal::CodecProfile       => "Das Video ist H.264 mit einem Profil, das nicht alle Browser spielen ({$this->profile}). Bitte als H.264 High, 8 Bit, 4:2:0 exportieren.",
            VideoRefusal::Matrix             => 'Das Video ist gespiegelt oder verzerrt gespeichert. Bitte neu exportieren.',
            VideoRefusal::NoDimensions       => 'Die Datei nennt keine Bildgrösse. Bitte neu exportieren.',
            VideoRefusal::Platform           => 'Dieser Server verarbeitet keine Videos über 2 GB (32-Bit-PHP).',
        };
    }

    /** The German line for one hint of this file. */
    public function hintMessage(VideoHint $hint): string
    {
        if ($hint === VideoHint::Anamorphic) {
            // The shown size as stored, before the turn: both numbers in the same direction.
            [$w, $h] = $this->rotation % 180 === 0 ? [$this->width, $this->height] : [$this->height, $this->width];

            return "anamorph: {$this->codedWidth} × {$this->codedHeight} gespeichert, {$w} × {$h} gezeigt";
        }

        return match ($hint) {
            VideoHint::HeaderAtEnd => 'Startet auf der Seite später: der Kopf liegt am Ende der Datei («für Web optimieren» beim Export behebt es)',
            VideoHint::Fragmented  => 'Fragmentiertes MP4: die Dauer fehlt oft',
            VideoHint::Sound       => 'Ton spielt nicht überall',
        };
    }
}
