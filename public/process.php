<?php

declare(strict_types=1);

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('Method not allowed', 405);
}

// ── Config ───────────────────────────────────────────────────────────────────

const MAX_FILES      = 20;
const MAX_FILE_BYTES = 15 * 1024 * 1024; // 15 MB per file
const ALLOWED_MIMES  = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

// ── Validate input ───────────────────────────────────────────────────────────

if (empty($_FILES['files'])) {
    jsonError('No files received.');
}

$files = normalizeFiles($_FILES['files']);

if (count($files) > MAX_FILES) {
    jsonError('Maximum ' . MAX_FILES . ' files allowed.');
}

$preset     = $_POST['preset']       ?? 'original'; // original|thumbnail|small|medium|large|custom
$format     = $_POST['format']       ?? 'keep';     // keep|jpg|png|webp
$quality    = min(100, max(10, (int) ($_POST['quality']      ?? 85)));
$customW    = min(8000, max(1, (int) ($_POST['custom_width'] ?? 800)));

// ── Process each file ────────────────────────────────────────────────────────

$zipPath = tempnam(sys_get_temp_dir(), 'resizer_');
$zip     = new ZipArchive();
$zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);

$processed = 0;
$errors    = [];

foreach ($files as $i => $file) {
    if ($file['error'] !== UPLOAD_ERR_OK) {
        $errors[] = $file['name'] . ': upload error ' . $file['error'];
        continue;
    }

    if ($file['size'] > MAX_FILE_BYTES) {
        $errors[] = $file['name'] . ': exceeds 15 MB limit';
        continue;
    }

    $mime = mime_content_type($file['tmp_name']);
    if (!in_array($mime, ALLOWED_MIMES, true)) {
        $errors[] = $file['name'] . ': unsupported type (' . $mime . ')';
        continue;
    }

    $data = processImage($file['tmp_name'], $mime, $preset, $format, $quality, $customW);
    if ($data === null) {
        $errors[] = $file['name'] . ': processing failed';
        continue;
    }

    $stem    = pathinfo($file['name'], PATHINFO_FILENAME);
    $ext     = outputExtension($format, $mime);
    $suffix  = buildSuffix($preset, $customW);
    $zipName = $stem . $suffix . '.' . $ext;

    $zip->addFromString($zipName, $data);
    $processed++;
}

$zip->close();

if ($processed === 0) {
    unlink($zipPath);
    jsonError('No images could be processed. ' . implode(' ', $errors));
}

// ── Stream ZIP ───────────────────────────────────────────────────────────────

$zipSize = filesize($zipPath);
header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="resized_images.zip"');
header('Content-Length: ' . $zipSize);
header('X-Processed-Count: ' . $processed);

readfile($zipPath);
unlink($zipPath); // immediate cleanup — no files left on server
exit;

// ── Helpers ──────────────────────────────────────────────────────────────────

function processImage(
    string $tmpPath,
    string $mime,
    string $preset,
    string $format,
    int    $quality,
    int    $customW
): ?string {
    $src = createFromMime($tmpPath, $mime);
    if (!$src) return null;

    $origW = imagesx($src);
    $origH = imagesy($src);

    // Resize / crop
    if ($preset === 'thumbnail') {
        $out = cropToSquare($src, 150);
        imagedestroy($src);
        $src = $out;
    } elseif ($preset !== 'original') {
        $targetW = match ($preset) {
            'small'  => 400,
            'medium' => 800,
            'large'  => 1920,
            'custom' => $customW,
            default  => $origW,
        };

        if ($targetW < $origW) {
            $targetH = (int) round($origH * $targetW / $origW);
            $dst     = createCanvas($targetW, $targetH, $format, $mime);
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $targetW, $targetH, $origW, $origH);
            imagedestroy($src);
            $src = $dst;
        }
    }

    // Render to string
    ob_start();
    $ok = renderImage($src, $mime, $format, $quality);
    $data = ob_get_clean();

    imagedestroy($src);
    return $ok ? $data : null;
}

function createFromMime(string $path, string $mime): mixed
{
    return match ($mime) {
        'image/jpeg' => imagecreatefromjpeg($path),
        'image/png'  => imagecreatefrompng($path),
        'image/webp' => imagecreatefromwebp($path),
        'image/gif'  => imagecreatefromgif($path),
        default      => null,
    };
}

function createCanvas(int $w, int $h, string $format, string $origMime): mixed
{
    $dst = imagecreatetruecolor($w, $h);

    $isPng = ($format === 'png') || ($format === 'keep' && $origMime === 'image/png');
    if ($isPng) {
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
        imagefilledrectangle($dst, 0, 0, $w, $h, $transparent);
        imagealphablending($dst, true);
    }

    return $dst;
}

function cropToSquare(mixed $src, int $size): mixed
{
    $w = imagesx($src);
    $h = imagesy($src);

    if ($w > $h) {
        $srcX = (int) (($w - $h) / 2);
        $srcY = 0;
        $side = $h;
    } else {
        $srcX = 0;
        $srcY = (int) (($h - $w) / 2);
        $side = $w;
    }

    $dst = imagecreatetruecolor($size, $size);
    imagecopyresampled($dst, $src, 0, 0, $srcX, $srcY, $size, $size, $side, $side);
    return $dst;
}

function renderImage(mixed $src, string $origMime, string $format, int $quality): bool
{
    return match ($format) {
        'jpg'   => imagejpeg($src, null, $quality),
        'png'   => imagepng($src, null, 6),
        'webp'  => imagewebp($src, null, $quality),
        default => match ($origMime) {
            'image/jpeg' => imagejpeg($src, null, $quality),
            'image/png'  => imagepng($src, null, 6),
            'image/webp' => imagewebp($src, null, $quality),
            'image/gif'  => imagegif($src),
            default      => imagejpeg($src, null, $quality),
        },
    };
}

function outputExtension(string $format, string $origMime): string
{
    return match ($format) {
        'jpg'   => 'jpg',
        'png'   => 'png',
        'webp'  => 'webp',
        default => match ($origMime) {
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
            'image/gif'  => 'gif',
            default      => 'jpg',
        },
    };
}

function buildSuffix(string $preset, int $customW): string
{
    return match ($preset) {
        'thumbnail' => '_thumb',
        'small'     => '_400w',
        'medium'    => '_800w',
        'large'     => '_1920w',
        'custom'    => '_' . $customW . 'w',
        default     => '',
    };
}

function normalizeFiles(array $files): array
{
    $result = [];
    if (is_array($files['name'])) {
        for ($i = 0, $n = count($files['name']); $i < $n; $i++) {
            $result[] = [
                'name'     => $files['name'][$i],
                'tmp_name' => $files['tmp_name'][$i],
                'error'    => $files['error'][$i],
                'size'     => $files['size'][$i],
            ];
        }
    } else {
        $result[] = $files;
    }
    return $result;
}

function jsonError(string $msg, int $code = 400): never
{
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode(['error' => $msg]);
    exit;
}
