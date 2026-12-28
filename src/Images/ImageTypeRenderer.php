<?php

namespace Z77\Module\Dms\Images;

use Z77\Imaging\Engines;
use Z77\Imaging\Format;
use Z77\Imaging\FormatNotSupported;
use Z77\Imaging\Imaging;
use Z77\Imaging\Job;
use Z77\Imaging\Output;
use Z77\Imaging\Rect;
use Z77\Imaging\Sharpen;
use Z77\Module\Dms\Images\Metadata\ImageMetadataStripper;
use Z77\Module\Dms\Images\Metadata\StripOutcome;

/**
 * The adapter between the image-type config of module-dms and the computing core `z77/imaging`
 * (DMS-IMAGE-OUT-001, image-tool-bauplan §8) — the ONE place that knows both sides: the config's
 * strings (`webp`, `strong`) become the package's `Format` / `Sharpen`, the three levels are
 * resolved ({@see ImageOutputSettings::resolve()}), a size that is not smaller than the crop gets
 * `Sharpen::None` (the package sharpens exactly what it is told), and every output passes the
 * module's own {@see ImageMetadataStripper} before it is handed back — `Cleaned` required, anything
 * else fails the computation. That pass is the metadata GUARANTEE; the package only promises to
 * ask its engines for none.
 *
 * It computes; it stores nothing and knows no `Document`: {@see \Z77\Module\Dms\Services\SaveService}
 * writes the blobs and the `image` record. The source is read from its PATH (the stored original),
 * never from bytes in PHP memory.
 *
 * The sizes of a type with `h` share the type's aspect, and the crop has that aspect; each output is
 * therefore handed to the package with its width only (the height follows the crop), so a size
 * whose `h` deviates up to the config's 1 % tolerance cannot fail the package's 1-px aspect check.
 * {@see plan()} predicts every row exactly as the package computes it, so the rebuild can decide
 * «unchanged» by the record without computing (§8).
 */
final class ImageTypeRenderer
{
    /** The sources an image type computes (still pictures; animated ones are refused by the probe). */
    public const ELIGIBLE_MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    /** Tolerance of a stored crop's aspect against the type's (relative), as the config's. */
    private const ASPECT_TOLERANCE = 0.01;

    /** The step the package sharpens a Drive preview with when it stands in for GD (§15 Q6). */
    private const PREVIEW_SHARPEN = Sharpen::Light;

    /**
     * @param string      $workBase directory under which each computation gets its own work
     *                              directory (removed afterwards); created when missing
     * @param string|null $engine   one engine by name (`vips`, `imagick`, `gd`); null = the best
     *                              this machine has — the tests pin one
     */
    public function __construct(
        private ImageTypeDefaults $defaults,
        private string $workBase,
        private ?string $engine = null,
        private ImageMetadataStripper $stripper = new ImageMetadataStripper(),
    ) {}

    /** Level 1 from the project's `dmsConfig`, work directories under `var/lib/dms/imaging`. */
    public static function fromConfig(): self
    {
        return new self(
            ImageTypeDefaults::fromConfig(),
            rtrim(str_replace('\\', '/', ABS_BASE_PATH), '/') . '/var/lib/dms/imaging',
        );
    }

    /** Whether a stored MIME is a source an image type computes (JPEG, PNG, WebP; TIFF / HEIC later, §15 Q7). */
    public static function isEligibleMime(string $mime): bool
    {
        return in_array(strtolower(trim(explode(';', $mime, 2)[0])), self::ELIGIBLE_MIMES, true);
    }

    /** The values of one image: the three levels, the lower wins. */
    public function settings(ImageProfile $type, ?ImageChoice $choice): ImageOutputSettings
    {
        return ImageOutputSettings::resolve($this->defaults, $type, $choice);
    }

    /**
     * The centre crop of a picture (display size) to an aspect (width / height); null when there is
     * no aspect (a width-only type is free) or the picture already has it to the pixel.
     *
     * @return array{x: int, y: int, w: int, h: int}|null
     */
    public static function centreCrop(int $width, int $height, ?float $aspect): ?array
    {
        if ($aspect === null || $width < 1 || $height < 1) {
            return null;
        }
        if ($width / $height > $aspect) {
            $w = min($width, max(1, (int) round($height * $aspect)));
            $h = $height;
        } else {
            $w = $width;
            $h = min($height, max(1, (int) round($width / $aspect)));
        }
        if ($w === $width && $h === $height) {
            return null;
        }

        return ['x' => intdiv($width - $w, 2), 'y' => intdiv($height - $h, 2), 'w' => $w, 'h' => $h];
    }

    /**
     * Whether a stored crop still holds for the picture and the type: four integers, inside the
     * picture, at least 1 × 1, and — for a type with an aspect — that aspect within 1 %.
     */
    public static function fitsCrop(mixed $crop, int $width, int $height, ?float $aspect): bool
    {
        if (!is_array($crop)) {
            return false;
        }
        foreach (['x', 'y', 'w', 'h'] as $key) {
            if (!is_int($crop[$key] ?? null)) {
                return false;
            }
        }
        if ($crop['x'] < 0 || $crop['y'] < 0 || $crop['w'] < 1 || $crop['h'] < 1
            || $crop['x'] + $crop['w'] > $width || $crop['y'] + $crop['h'] > $height) {
            return false;
        }

        return $aspect === null || abs(($crop['w'] / $crop['h']) / $aspect - 1) <= self::ASPECT_TOLERANCE;
    }

    /**
     * The variant rows the type gives for a crop of this size, as the package will compute them:
     * a size at least as wide as the crop is the crop's size and unsharpened (never enlarged),
     * a smaller one keeps the crop's aspect and gets the resolved step.
     *
     * @return array<string, array{w: int, h: int, ext: string, q: ?int, sharpen: string}>
     */
    public function plan(ImageProfile $type, ImageOutputSettings $settings, int $cropWidth, int $cropHeight): array
    {
        $rows = [];
        foreach ($type->variants as $name => $spec) {
            $smaller = $spec->width < $cropWidth;
            $rows[(string) $name] = [
                'w'       => $smaller ? $spec->width : $cropWidth,
                'h'       => $smaller ? max(1, (int) round($cropHeight * $spec->width / $cropWidth)) : $cropHeight,
                'ext'     => $settings->format,
                'q'       => $settings->quality,
                'sharpen' => $smaller ? $settings->sharpen : 'none',
            ];
        }

        return $rows;
    }

    /**
     * The NAME of the engine a computation in this format would use here — what the record stores
     * and the rebuild compares (a better engine recomputes, another version does not).
     *
     * @throws FormatNotSupported when no engine of this machine writes the format
     */
    public function engineFor(ImageOutputSettings $settings): string
    {
        return $this->engine ?? Engines::best(Format::from($settings->format))->name();
    }

    /**
     * Whether this machine writes an output format (with the pinned engine, or any good one) —
     * what «Bild anpassen» offers and the server accepts.
     */
    public function writes(string $format): bool
    {
        $wanted = Format::tryFrom($format);
        if ($wanted === null) {
            return false;
        }
        try {
            if ($this->engine !== null) {
                $engine = Engines::named($this->engine);

                return $engine->available() && $engine->writes($wanted);
            }
            Engines::best($wanted);

            return true;
        } catch (FormatNotSupported|\Z77\Imaging\InvalidJob) {
            return false;
        }
    }

    /**
     * Computes the type's sizes of one picture. All or nothing: either every size is returned,
     * cleaned of metadata, or it throws and nothing is left in the work directory.
     *
     * @param array{x: int, y: int, w: int, h: int}|null $crop display orientation; null = whole picture
     * @return array{variants: array<string, ProcessedVariant>, engine: string, engineVersion: string, colourConverted: bool}
     * @throws \Z77\Imaging\ImagingException|\RuntimeException
     */
    public function render(string $source, int $orientation, ?array $crop, int $width, int $height, ImageProfile $type, ImageOutputSettings $settings): array
    {
        $format = Format::from($settings->format);
        $plan   = $this->plan($type, $settings, $crop['w'] ?? $width, $crop['h'] ?? $height);
        $outputs = [];
        foreach ($type->variants as $name => $spec) {
            $outputs[] = new Output((string) $name, $spec->width, null, $format, $settings->quality, Sharpen::from($plan[$name]['sharpen']));
        }

        $result = $this->compute($source, $orientation, $crop, $outputs, $this->engine);
        $variants = [];
        foreach ($result['files'] as $name => $file) {
            $variants[$name] = new ProcessedVariant($name, $file['bytes'], $file['w'], $file['h'], $format->value, $settings->quality, $plan[$name]['sharpen']);
        }

        return ['variants' => $variants] + $result['engine'];
    }

    /**
     * The master of the adjustment's preview (stage 5, image-tool-bauplan §8): the crop at the
     * type's largest size (never enlarged), sRGB, UNSHARPENED, lossless PNG. Computed once per
     * picture and crop; a change of format, quality or sharpening only encodes it again
     * ({@see renderFromMaster()}). It is also the «Original (zugeschnitten)» of the comparison,
     * as in the lab.
     *
     * @param array{x: int, y: int, w: int, h: int}|null $crop display orientation; null = whole picture
     * @return array{bytes: string, w: int, h: int}
     * @throws \Z77\Imaging\ImagingException|\RuntimeException
     */
    public function renderMaster(string $source, int $orientation, ?array $crop, int $width, int $height, ImageProfile $type): array
    {
        $largest = max(array_map(static fn (VariantSpec $spec): int => $spec->width, $type->variants));
        $output  = new Output('master', min($largest, $crop['w'] ?? $width), null, Format::Png, null, Sharpen::None);

        return $this->compute($source, $orientation, $crop, [$output], $this->engine)['files']['master'];
    }

    /**
     * One encoding of a master in the values of the dialog: the type's largest size as the
     * computation would write it — sharpened with the resolved step only when that size is
     * smaller than the crop (`$smaller`, as {@see plan()} decides).
     *
     * @return array{bytes: string, w: int, h: int}
     * @throws \Z77\Imaging\ImagingException|\RuntimeException
     */
    public function renderFromMaster(string $master, ImageOutputSettings $settings, bool $smaller): array
    {
        $size = @getimagesize($master);
        if ($size === false) {
            throw new \RuntimeException('ImageTypeRenderer: the preview master is not readable.');
        }
        $output = new Output(
            'preview',
            (int) $size[0],
            null,
            Format::from($settings->format),
            $settings->quality,
            $smaller ? Sharpen::from($settings->sharpen) : Sharpen::None,
        );

        return $this->compute($master, 1, null, [$output], $this->engine)['files']['preview'];
    }

    /**
     * The picture of step 1 «Ausschnitt wählen»: the whole picture turned upright, inside a box
     * of `$box` px, WebP (JPG where no engine of this machine writes WebP), light compression.
     * Larger than the Drive's 480 px preview, so the frame is placed on what will be seen.
     *
     * @return array{bytes: string, w: int, h: int, ext: string}
     * @throws \Z77\Imaging\ImagingException|\RuntimeException
     */
    public function renderStage(string $source, int $orientation, int $width, int $height, int $box = 1600): array
    {
        $scale  = min(1, $box / max($width, $height));
        $format = $this->writes('webp') ? Format::Webp : Format::Jpeg;
        $output = new Output('stage', max(1, (int) round($width * $scale)), null, $format, 85, Sharpen::None);

        return $this->compute($source, $orientation, null, [$output], $this->engine)['files']['stage'] + ['ext' => $format->value];
    }

    /**
     * Whether a better engine than GD (vips or colour-capable Imagick) writes this source format
     * here — the condition for {@see renderPreviews()}.
     */
    public function previewsWithoutGd(string $mime): bool
    {
        $format = self::formatOfMime($mime);
        if ($format === null || $this->engine === 'gd') {
            return false;
        }
        try {
            return ($this->engine ?? Engines::best($format)->name()) !== 'gd';
        } catch (FormatNotSupported) {
            return false;
        }
    }

    /**
     * The Drive previews (`admin` `s` / `m`) of a picture GD's memory guard refused, computed by the
     * package (plan §15 Q6): the source format, the whole picture, the `admin` quality, a light
     * sharpening. Decision 5 stands — this is only the fallback where GD gives nothing.
     *
     * @param list<VariantSpec> $specs
     * @return array<string, ProcessedVariant>
     * @throws \Z77\Imaging\ImagingException|\RuntimeException
     */
    public function renderPreviews(string $source, int $orientation, string $mime, array $specs, int $quality): array
    {
        $format = self::formatOfMime($mime);
        if ($format === null) {
            return [];
        }
        $outputs = [];
        foreach ($specs as $spec) {
            $outputs[] = new Output($spec->name, $spec->width, null, $format, $format->isLossy() ? $quality : null, self::PREVIEW_SHARPEN);
        }
        $result = $this->compute($source, $orientation, null, $outputs, $this->engine);
        $variants = [];
        foreach ($result['files'] as $name => $file) {
            $variants[$name] = new ProcessedVariant($name, $file['bytes'], $file['w'], $file['h'], $format->value);
        }

        return $variants;
    }

    /**
     * One job in its own work directory; every output through the stripper.
     *
     * @param list<Output> $outputs
     * @return array{files: array<string, array{bytes: string, w: int, h: int}>, engine: array{engine: string, engineVersion: string, colourConverted: bool}}
     */
    private function compute(string $source, int $orientation, ?array $crop, array $outputs, ?string $engine): array
    {
        $work = $this->workDir();
        try {
            $result = Imaging::render(new Job(
                source: $source,
                orientation: $orientation,
                crop: $crop !== null ? new Rect($crop['x'], $crop['y'], $crop['w'], $crop['h']) : null,
                outputs: $outputs,
                workDir: $work,
                engine: $engine,
            ));
            $files = [];
            foreach ($result->outputs as $name => $rendered) {
                $files[(string) $name] = [
                    'bytes' => $this->cleaned($rendered->path, $rendered->format, (string) $name),
                    'w'     => $rendered->width,
                    'h'     => $rendered->height,
                ];
            }

            return ['files' => $files, 'engine' => [
                'engine'          => $result->engine,
                'engineVersion'   => $result->engineVersion,
                'colourConverted' => $result->colourConverted,
            ]];
        } finally {
            self::removeDir($work);
        }
    }

    /** The output's bytes after the metadata pass; anything but `Cleaned` fails the computation. */
    private function cleaned(string $path, Format $format, string $name): string
    {
        $target  = $path . '.clean';
        $outcome = $this->stripper->strip($path, $target, $format->mime());
        if ($outcome !== StripOutcome::Cleaned) {
            throw new \RuntimeException("ImageTypeRenderer: output '{$name}' did not pass the metadata pass ({$outcome->value}).");
        }
        $bytes = file_get_contents($target);
        if ($bytes === false || $bytes === '') {
            throw new \RuntimeException("ImageTypeRenderer: output '{$name}' could not be read after the metadata pass.");
        }

        return $bytes;
    }

    private static function formatOfMime(string $mime): ?Format
    {
        return match (strtolower(trim(explode(';', $mime, 2)[0]))) {
            'image/jpeg' => Format::Jpeg,
            'image/png'  => Format::Png,
            'image/webp' => Format::Webp,
            default      => null,
        };
    }

    private function workDir(): string
    {
        $dir = rtrim(str_replace('\\', '/', $this->workBase), '/') . '/' . bin2hex(random_bytes(8));
        if (!mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException("ImageTypeRenderer: cannot create the work directory {$dir}.");
        }

        return $dir;
    }

    /** The work directory and whatever an engine left in it (vips intermediates, Imagick's pixel cache). */
    private static function removeDir(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) && !is_link($path) ? self::removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
