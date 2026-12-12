<?php
declare(strict_types=1);

namespace App\Services;

use RuntimeException;

/**
 * Private file storage service for Veterinary Clinic diagnostic reports.
 *
 * Security guarantees:
 * - Stores files outside public/ (default: APP_ROOT/storage/clinical_reports).
 * - Validates extension, real content MIME via finfo (never trusts client MIME header alone),
 *   and file size (1 byte .. 10 MB).
 * - Uses cryptographically random storage names to prevent path traversal or collisions.
 * - Never deletes superseded files on disk so clinical version history remains intact.
 */
final class DiagnosticReportStorageService
{
    public const MAX_FILE_SIZE_BYTES = 10485760; // 10 MB

    /** @var array<string, string[]> */
    public const ALLOWED_MIME_EXTENSIONS = [
        'application/pdf' => ['pdf'],
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png' => ['png'],
    ];

    private string $baseDir;

    public function __construct(?string $baseDir = null)
    {
        if ($baseDir !== null && trim($baseDir) !== '') {
            $root = $baseDir;
        } else {
            $envOverride = getenv('PAWCARINO_CLINICAL_REPORT_DIR');
            if (is_string($envOverride) && trim($envOverride) !== '') {
                $root = trim($envOverride);
            } else {
                $root = (defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 2)) . '/storage/clinical_reports';
            }
        }
        $this->baseDir = rtrim(str_replace('\\', '/', $root), '/');
    }

    public function getBaseDir(): string
    {
        return $this->baseDir;
    }

    /**
     * Validate and store an uploaded or local temp file into private storage.
     *
     * Accepts a standard PHP $_FILES entry or an equivalent array:
     *   ['tmp_name' => string, 'name' => string, 'size' => int, 'error' => int]
     *
     * @param array{tmp_name:string, name:string, size?:int, error?:int} $file
     * @return array{ok:bool, error:?string, file_path?:string, original_filename?:string, mime_type?:string, file_size_bytes?:int}
     */
    public function store(int $medicalRecordId, array $file): array
    {
        if ($medicalRecordId <= 0) {
            return ['ok' => false, 'error' => 'Invalid medical record reference for report upload.'];
        }

        $uploadError = (int)($file['error'] ?? UPLOAD_ERR_OK);
        if ($uploadError !== UPLOAD_ERR_OK) {
            return ['ok' => false, 'error' => 'File upload failed (error code ' . $uploadError . ').'];
        }

        $tmpPath = (string)($file['tmp_name'] ?? '');
        if ($tmpPath === '' || !is_file($tmpPath) || !is_readable($tmpPath)) {
            return ['ok' => false, 'error' => 'Uploaded file could not be read.'];
        }

        $actualSize = filesize($tmpPath);
        if ($actualSize === false || $actualSize <= 0) {
            return ['ok' => false, 'error' => 'Uploaded file is empty.'];
        }
        if ($actualSize > self::MAX_FILE_SIZE_BYTES) {
            return ['ok' => false, 'error' => 'File exceeds maximum allowed size of 10 MB.'];
        }

        $rawName = trim((string)($file['name'] ?? ''));
        $originalName = basename(str_replace('\\', '/', $rawName));
        if ($originalName === '' || $originalName === '.' || $originalName === '..') {
            return ['ok' => false, 'error' => 'Original filename is required.'];
        }
        if (mb_strlen($originalName) > 255) {
            $originalName = mb_substr($originalName, 0, 255);
        }

        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $detectedMime = $this->detectMimeType($tmpPath);
        if ($detectedMime === null || !isset(self::ALLOWED_MIME_EXTENSIONS[$detectedMime])) {
            return ['ok' => false, 'error' => 'Only PDF, JPEG, and PNG diagnostic report files are permitted.'];
        }

        if (!in_array($ext, self::ALLOWED_MIME_EXTENSIONS[$detectedMime], true)) {
            return ['ok' => false, 'error' => 'File extension does not match its detected content type.'];
        }

        $subDir = 'record_' . $medicalRecordId;
        $targetDir = $this->baseDir . '/' . $subDir;
        if (!is_dir($targetDir) && !@mkdir($targetDir, 0770, true) && !is_dir($targetDir)) {
            throw new RuntimeException('Failed to initialize private clinical report storage directory.');
        }

        $storedFilename = gmdate('YmdHis') . '_' . bin2hex(random_bytes(12)) . '.' . $ext;
        $relativePath = $subDir . '/' . $storedFilename;
        $absolutePath = $targetDir . '/' . $storedFilename;

        $moved = is_uploaded_file($tmpPath)
            ? @move_uploaded_file($tmpPath, $absolutePath)
            : @copy($tmpPath, $absolutePath);

        if (!$moved || !is_file($absolutePath)) {
            throw new RuntimeException('Failed to persist diagnostic report file to private storage.');
        }

        return [
            'ok' => true,
            'error' => null,
            'file_path' => $relativePath,
            'original_filename' => $originalName,
            'mime_type' => $detectedMime,
            'file_size_bytes' => (int)$actualSize,
        ];
    }

    /**
     * Resolve a stored relative path to an absolute path strictly inside $this->baseDir.
     */
    public function resolveSafePath(string $relativePath): ?string
    {
        $clean = ltrim(str_replace('\\', '/', trim($relativePath)), '/');
        if ($clean === '' || str_contains($clean, '..')) {
            return null;
        }

        $baseReal = realpath($this->baseDir);
        if ($baseReal === false) {
            return null;
        }
        $candidate = realpath($baseReal . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $clean));
        if ($candidate === false || !is_file($candidate)) {
            return null;
        }

        $normBase = rtrim(str_replace('\\', '/', $baseReal), '/') . '/';
        $normCand = str_replace('\\', '/', $candidate);
        if (!str_starts_with($normCand, $normBase)) {
            return null;
        }

        return $candidate;
    }

    private function detectMimeType(string $path): ?string
    {
        if (function_exists('finfo_open')) {
            $finfo = @finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $mime = @finfo_file($finfo, $path);
                @finfo_close($finfo);
                if (is_string($mime) && $mime !== '') {
                    return strtolower(trim($mime));
                }
            }
        }

        // Magic-byte fallback
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return null;
        }
        $bytes = fread($fh, 8);
        fclose($fh);
        if (!is_string($bytes)) {
            return null;
        }
        if (str_starts_with($bytes, '%PDF-')) {
            return 'application/pdf';
        }
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return 'image/png';
        }
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }

        return null;
    }
}
