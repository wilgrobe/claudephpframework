<?php
// core/Services/FileUploadService.php
namespace Core\Services;

use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnixVisibility\PortableVisibilityConverter;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use Aws\S3\S3Client;

/**
 * FileUploadService — secure file upload handler.
 *
 * SECURITY:
 *  - Validates MIME type by inspecting file contents (not extension or client header)
 *  - Regenerates filename with a random prefix — no user-supplied filenames stored
 *  - Enforces maximum file size (configurable)
 *  - For images: re-encodes with GD to strip any embedded metadata or polyglot payloads
 *
 * STORAGE BACKENDS:
 *  Controlled by config/storage.php (driven by STORAGE_DRIVER env var).
 *    local — writes to STORAGE_PATH/uploads/, served via UploadsController@serve
 *    s3    — writes to an S3-compatible bucket (AWS S3, MinIO, Cloudflare R2, ...)
 *
 * The caller interface is identical regardless of backend:
 *   $rel = $uploader->uploadImage($_FILES['avatar'], 'avatars');
 *   $url = $uploader->url($rel);
 *   $uploader->delete($rel);
 *
 * Stored values are RELATIVE paths (e.g. 'avatars/abc123.jpg'). Historical
 * rows in the DB may have full URLs baked in (that was the previous
 * behavior) — those still render correctly so long as the backing file
 * hasn't been deleted.
 */
class FileUploadService
{
    private const DEFAULT_MAX_BYTES = 5_242_880; // 5 MB
    private const ALLOWED_IMAGE_TYPES = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/gif'  => 'gif',
        'image/webp' => 'webp',
    ];

    private Filesystem $fs;
    private string     $driver;
    private array      $cfg;

    public function __construct(?string $driverOverride = null)
    {
        $config       = config('storage');
        $this->driver = $driverOverride ?? ($config['driver'] ?? 'local');
        $this->cfg    = $config[$this->driver] ?? [];
        $this->fs     = $this->buildFilesystem();
    }

    private function buildFilesystem(): Filesystem
    {
        if ($this->driver === 's3') {
            if (!class_exists(S3Client::class)) {
                throw new \RuntimeException(
                    'aws/aws-sdk-php is not installed. Run: composer require league/flysystem-aws-s3-v3'
                );
            }
            $client = new S3Client([
                'version'                 => 'latest',
                'region'                  => $this->cfg['region'] ?? 'us-east-1',
                'endpoint'                => $this->cfg['endpoint'] ?: null,
                'use_path_style_endpoint' => !empty($this->cfg['use_path_style']),
                'credentials' => [
                    'key'    => $this->cfg['access_key'] ?? '',
                    'secret' => $this->cfg['secret_key'] ?? '',
                ],
            ]);
            return new Filesystem(
                new AwsS3V3Adapter($client, $this->cfg['bucket'] ?? '')
            );
        }

        // Local disk (default)
        $root = $this->cfg['root_path'] ?? (BASE_PATH . '/storage/uploads');
        if (!is_dir($root)) mkdir($root, 0750, true);
        // Folders it creates (avatars/, group_images/, …) are group-accessible. Flysystem's default is 0700, so the
        // first avatar upload on StoriesDen (23 Oct) made uploads/avatars owner-only: the deploy user, in the web
        // group, could no longer read into storage and the next deploy failed half-way. Others still get nothing.
        return new Filesystem(new LocalFilesystemAdapter($root, PortableVisibilityConverter::fromArray([
            'file' => ['public' => 0644, 'private' => 0640],
            'dir'  => ['public' => 0775, 'private' => 0770],
        ])));
    }

    /**
     * The storage subfolder, trimmed of slashes and refused when it could leave the storage root (3 Dec 2026):
     * no "..", no backslash, no control characters, not empty. Callers pass fixed names today; this keeps a future
     * caller that passes user input from writing anywhere else. Pure.
     */
    public static function safeSubfolder(string $subfolder): string
    {
        $clean = trim($subfolder, '/');
        if ($clean === ''
            || str_contains($clean, '\\')
            || preg_match('/[\x00-\x1f\x7f]/', $clean)
            || in_array('..', explode('/', $clean), true)) {
            throw new \InvalidArgumentException('Invalid upload folder.');
        }
        return $clean;
    }

    /**
     * Upload and validate an image file.
     * Returns the stored path relative to storage root (e.g. 'avatars/abc123.jpg').
     */
    public function uploadImage(array $file, string $subfolder = 'uploads', int $maxBytes = self::DEFAULT_MAX_BYTES): string
    {
        $this->validateUploadError($file['error'] ?? UPLOAD_ERR_NO_FILE);
        $this->validateSize($file['size'] ?? 0, $maxBytes);

        $tmpPath  = $file['tmp_name'];
        $mimeType = $this->detectMimeType($tmpPath);

        if (!isset(self::ALLOWED_IMAGE_TYPES[$mimeType])) {
            throw new \RuntimeException(
                "File type '$mimeType' is not allowed. Only JPEG, PNG, GIF, and WebP images are accepted."
            );
        }

        $ext      = self::ALLOWED_IMAGE_TYPES[$mimeType];
        $filename = bin2hex(random_bytes(16)) . '.' . $ext;
        $relKey   = self::safeSubfolder($subfolder) . '/' . $filename;

        // Re-encode via GD to a temp file, then stream it into the filesystem.
        // This keeps the sensitive metadata-stripping logic identical across
        // storage drivers — GD always works on a local temp path.
        if (!extension_loaded('gd')) {
            // No GD: move the raw upload. This is a soft fallback; logs warn.
            // Phase 43.202c M4 — pass ['visibility' => 'public'] like the
            // GD-success path below; without it the S3 driver writes the
            // file at default (private) → 403 to public readers. Also
            // explicit fopen-then-fclose since Flysystem driver-by-driver
            // ownership of passed streams varies.
            // FileUpload no-GD — refuse in production rather than store a
            // non-re-encoded image (re-encoding strips a PHP-in-JPEG polyglot
            // payload). MIME is validated upstream + the name randomized, so
            // dev soft-falls-back; production should install ext-gd.
            $env = strtolower((string) ($_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: ''));
            if ($env === 'production' || $env === 'prod') {
                throw new \RuntimeException('Image upload unavailable: server is missing the GD extension required to safely process images. Install ext-gd.');
            }
            error_log('[FileUploadService] GD extension not available; image not re-encoded. Install ext-gd for full security.');
            $stream = fopen($tmpPath, 'rb');
            if ($stream === false) {
                throw new \RuntimeException('Failed to open raw upload for streaming.');
            }
            try {
                $this->fs->writeStream($relKey, $stream, ['visibility' => 'public']);
            } finally {
                if (is_resource($stream)) fclose($stream);
            }
            return $relKey;
        }

        $tmpOut = tempnam(sys_get_temp_dir(), 'cphpfw_img_');
        try {
            $this->reEncodeImage($tmpPath, $tmpOut, $mimeType);
            $stream = fopen($tmpOut, 'rb');
            if ($stream === false) {
                throw new \RuntimeException('Failed to open re-encoded image for streaming.');
            }
            $this->fs->writeStream($relKey, $stream, ['visibility' => 'public']);
            if (is_resource($stream)) fclose($stream);
        } finally {
            if (is_file($tmpOut)) @unlink($tmpOut);
        }

        return $relKey;
    }

    /**
     * Upload a file with caller-supplied MIME whitelist. Used for
     * non-image uploads (fonts, documents) where the image-specific
     * uploadImage() — which rejects everything outside the JPEG/PNG/
     * GIF/WebP set and re-encodes via GD — doesn't apply.
     *
     * Mime detection is performed on file CONTENT (finfo) — not the
     * client-supplied Content-Type header — same as uploadImage().
     *
     * @param array  $file          \$_FILES[\$key] entry
     * @param string $subfolder     subdir under the storage root (no leading slash)
     * @param array  $allowedMimes  ['mime/type' => 'extension', ...]
     * @param int    $maxBytes      hard size cap
     * @param string $visibility    'public' (default) or 'private'. A private file is never linked: read it
     *                             back with read() and stream it to someone allowed to see it.
     * @return string  relative storage key (e.g. 'fonts/abc123.woff2')
     */
    public function uploadFile(array $file, string $subfolder, array $allowedMimes, int $maxBytes = self::DEFAULT_MAX_BYTES, string $visibility = 'public'): string
    {
        $this->validateUploadError($file['error'] ?? UPLOAD_ERR_NO_FILE);
        $this->validateSize($file['size'] ?? 0, $maxBytes);

        $tmpPath  = $file['tmp_name'];
        $mimeType = $this->detectMimeType($tmpPath);

        if (!isset($allowedMimes[$mimeType])) {
            // Ambiguous MIMEs we accept by client extension when the file
            // is otherwise allowed:
            //   application/octet-stream — finfo gave up entirely
            //   font/sfnt                — RFC 8081 type shared by TTF + OTF
            //                              (same SFNT container — must
            //                              disambiguate by extension or
            //                              magic bytes)
            $ambiguousMimes = ['application/octet-stream', 'font/sfnt'];
            $clientExt   = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
            $allowedExts = array_values($allowedMimes);
            if (in_array($mimeType, $ambiguousMimes, true) && in_array($clientExt, $allowedExts, true)) {
                $ext = $clientExt;
            } else {
                throw new \RuntimeException("File type '$mimeType' is not allowed for this upload.");
            }
        } else {
            $ext = $allowedMimes[$mimeType];
        }

        // Phase 43.195c M4 — refuse empty extension. The ThemeEditor
        // font-upload caller registers `'application/octet-stream' => ''`
        // (empty ext) in its allowedMimes map; combined with a request
        // whose `name` has no dot, $clientExt resolves to '' and the
        // ambiguous-mime branch above happily uses it — producing a
        // saved filename ending in a trailing dot (`<hex>.`). Some
        // server configs (IIS, certain Apache handler chains) treat
        // trailing-dot files inconsistently; explicit refusal is the
        // right shape. Callers should declare a real extension per
        // allowed MIME or extend the ambiguousMimes-with-empty-ext
        // policy deliberately.
        if ($ext === '') {
            throw new \RuntimeException('Upload refused: file extension required.');
        }

        $filename = bin2hex(random_bytes(16)) . '.' . $ext;
        $relKey   = self::safeSubfolder($subfolder) . '/' . $filename;

        $stream = fopen($tmpPath, 'rb');
        if ($stream === false) throw new \RuntimeException('Failed to open uploaded file.');
        try {
            $this->fs->writeStream($relKey, $stream, ['visibility' => $visibility === 'private' ? 'private' : 'public']);
        } finally {
            if (is_resource($stream)) fclose($stream);
        }
        return $relKey;
    }

    /**
     * Write raw in-memory bytes to storage and return their public URL.
     *
     * Unlike uploadImage()/uploadFile() (which take a $_FILES-shaped upload
     * and re-encode), this persists exact bytes a caller already holds —
     * generated derivatives (resized/transcoded media), exports, etc. The
     * caller owns validation; this is a thin storage primitive.
     *
     * @param string  $relativePath  storage key, e.g. 'media/42/thumb.webp'
     * @param string  $bytes         raw file contents
     * @param ?string $contentType   optional MIME for the stored object
     */
    public function putBytes(string $relativePath, string $bytes, ?string $contentType = null): string
    {
        $relKey = ltrim($this->pathFromUrl($relativePath) ?: ltrim($relativePath, '/'), '/');
        if ($relKey === '') {
            throw new \InvalidArgumentException('putBytes: relativePath required');
        }
        $opts = ['visibility' => 'public'];
        if ($contentType !== null && $contentType !== '') {
            $opts['ContentType'] = $contentType;
        }
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new \RuntimeException('putBytes: could not open temp stream');
        }
        try {
            fwrite($stream, $bytes);
            rewind($stream);
            $this->fs->writeStream($relKey, $stream, $opts);
        } finally {
            if (is_resource($stream)) fclose($stream);
        }
        // Storage-accounting hook: announce the write so a host (e.g. a
        // multi-tenant deployment metering per-tenant storage) can record it.
        // Fire-and-forget — no listener on a bare framework install.
        if (strlen($bytes) > 0 && class_exists(\Core\Events\EventBus::class)) {
            \Core\Events\EventBus::emit('storage.bytes_written', ['bytes' => strlen($bytes), 'path' => $relKey]);
        }
        return $this->url($relKey);
    }

        /**
     * Delete a stored file. No-op if path is empty or missing.
     */
    /**
     * The bytes of a stored file, by its storage key — for streaming a PRIVATE file (uploadFile(..., 'private'))
     * to someone allowed to see it. Refuses keys with "..", a backslash or a control character. Throws when the
     * file is missing.
     */
    public function read(string $relKey): string
    {
        $relKey = ltrim($relKey, '/');
        if ($relKey === '' || str_contains($relKey, '..') || str_contains($relKey, '\\') || preg_match('/[\x00-\x1f]/', $relKey)) {
            throw new \InvalidArgumentException('read: bad storage key');
        }
        return $this->fs->read($relKey);
    }

    public function delete(string $relativePath): void
    {
        if (!$relativePath) return;

        // Historical rows may have a full URL in the DB. Strip the URL prefix
        // so we end up with a key like 'avatars/abc.jpg' before calling delete.
        $relativePath = $this->pathFromUrl($relativePath);
        if (!$relativePath) return;

        try {
            if ($this->fs->fileExists($relativePath)) {
                $this->fs->delete($relativePath);
            }
        } catch (\Throwable $e) {
            error_log('[FileUploadService] delete failed for ' . $relativePath . ': ' . $e->getMessage());
        }
    }

    /**
     * Return a public URL for a stored file.
     *
     * For the local driver this goes through the app's /uploads/ route.
     * For s3 it's the configured public_url_base + key — typically a direct
     * bucket URL for MinIO/dev, and either a direct bucket URL or a CDN URL
     * in production.
     */
    public function url(string $relativePath, array $transforms = []): string
    {
        if ($relativePath === '') return '';

        // Already a full URL (historical rows stored the absolute URL).
        $url = preg_match('#^https?://#i', $relativePath)
            ? $relativePath
            : rtrim((string) ($this->cfg['public_url_base'] ?? ''), '/') . '/' . ltrim($relativePath, '/');

        // Rewrite through the configured Media CDN for on-the-fly
        // resize/format conversion. No-op when MEDIA_CDN_PROVIDER=none;
        // pass-through for non-image file types.
        return MediaCdnService::rewrite($url, $transforms);
    }

    /**
     * Translate a stored value (either a relative key OR a historical full
     * URL) back to a bare relative key so delete()/url() can operate on it.
     * Returns empty string if the URL doesn't look like one of ours.
     */
    private function pathFromUrl(string $value): string
    {
        if (!preg_match('#^https?://#i', $value)) {
            return ltrim($value, '/');
        }
        // Strip any known public base.
        foreach (['local', 's3'] as $d) {
            $base = config("storage.$d.public_url_base");
            if ($base && str_starts_with($value, (string)$base)) {
                return ltrim(substr($value, strlen((string)$base)), '/');
            }
        }
        // Old-style /uploads/ URLs under APP_URL.
        $appBase = rtrim((string) config('app.url'), '/') . '/uploads/';
        if (str_starts_with($value, $appBase)) {
            return ltrim(substr($value, strlen($appBase)), '/');
        }
        return '';
    }

    // ── Internal ──────────────────────────────────────────────────────────────

    private function validateUploadError(int $error): void
    {
        $messages = [
            UPLOAD_ERR_INI_SIZE   => 'File exceeds the server upload limit.',
            UPLOAD_ERR_FORM_SIZE  => 'File exceeds the form upload limit.',
            UPLOAD_ERR_PARTIAL    => 'File was only partially uploaded.',
            UPLOAD_ERR_NO_FILE    => 'No file was uploaded.',
            UPLOAD_ERR_NO_TMP_DIR => 'Server temporary directory is missing.',
            UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk.',
            UPLOAD_ERR_EXTENSION  => 'Upload blocked by server extension.',
        ];
        if ($error !== UPLOAD_ERR_OK) {
            throw new \RuntimeException($messages[$error] ?? "Upload error code $error.");
        }
    }

    private function validateSize(int $size, int $maxBytes): void
    {
        if ($size === 0) {
            throw new \RuntimeException('Uploaded file is empty.');
        }
        if ($size > $maxBytes) {
            $mb = round($maxBytes / 1_048_576, 1);
            throw new \RuntimeException("File too large. Maximum size is {$mb} MB.");
        }
    }

    /**
     * Detect MIME type by inspecting file bytes — never trust the client-supplied
     * Content-Type or the filename extension.
     */
    private function detectMimeType(string $path): string
    {
        if (function_exists('mime_content_type')) {
            $mime = mime_content_type($path);
            if ($mime) return $mime;
        }
        if (class_exists('\finfo')) {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $mime  = $finfo->file($path);
            if ($mime) return $mime;
        }
        $info = @getimagesize($path);
        if (!empty($info['mime'])) return $info['mime'];

        return 'application/octet-stream';
    }

    /**
     * Re-encode the image through GD to strip metadata and validate it is
     * actually a valid image (not a disguised script or polyglot).
     */
    private function reEncodeImage(string $src, string $dest, string $mimeType): void
    {
        // Phase 43.198b H3 — pixel-flood DoS guard BEFORE imagecreatefrom*
        // allocates the full RGBA buffer. Pre-fix the dimension check
        // fired AFTER decode — a 20000×20000 PNG that's 200 KB on disk
        // (highly compressed solid color) expanded to 1.6 GB in memory
        // before the throw fired. PHP `memory_limit` tripped OOM +
        // killed the request (and potentially the worker).
        //
        // Now: getimagesize() reads only the header (cheap — no pixel
        // alloc); we reject before decode if either dimension exceeds
        // 8000 OR the estimated decoded size exceeds 200 MB (4 bytes/
        // pixel × W × H × 1.25 overhead).
        $info = @getimagesize($src);
        if ($info === false) {
            throw new \RuntimeException('File could not be decoded as a valid image (header unreadable).');
        }
        [$preW, $preH] = $info;
        $preW = (int) $preW; $preH = (int) $preH;
        if ($preW > 8000 || $preH > 8000) {
            throw new \RuntimeException("Image dimensions ({$preW}×{$preH}) exceed the maximum allowed (8000×8000).");
        }
        $estimatedBytes = (int) ($preW * $preH * 4 * 1.25);
        if ($estimatedBytes > 200 * 1024 * 1024) {
            throw new \RuntimeException(
                "Image too large to safely decode (estimated " . (int) round($estimatedBytes / 1024 / 1024) . " MB)."
            );
        }

        $image = match ($mimeType) {
            'image/jpeg' => @imagecreatefromjpeg($src),
            'image/png'  => @imagecreatefrompng($src),
            'image/gif'  => @imagecreatefromgif($src),
            'image/webp' => @imagecreatefromwebp($src),
            default      => false,
        };

        if ($image === false) {
            throw new \RuntimeException('File could not be decoded as a valid image.');
        }

        $w = imagesx($image);
        $h = imagesy($image);
        if ($w > 8000 || $h > 8000) {
            throw new \RuntimeException("Image dimensions ({$w}×{$h}) exceed the maximum allowed (8000×8000).");
        }

        $saved = match ($mimeType) {
            'image/jpeg' => imagejpeg($image, $dest, 85),
            'image/png'  => imagepng($image, $dest, 7),
            'image/gif'  => imagegif($image, $dest),
            'image/webp' => imagewebp($image, $dest, 85),
            default      => false,
        };


        if (!$saved) {
            throw new \RuntimeException('Failed to save re-encoded image.');
        }
    }
}
