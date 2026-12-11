<?php
require_once __DIR__ . '/../core/Response.php';

/** A file that can't be accepted (HTTP 422 on the field). */
class UploadException extends InvalidArgumentException
{
}

/**
 * UploadService — files sent by the users (courier documents, photos).
 *
 * Files go to public_html/uploads/ (outside Git) with a random name.
 * The type is checked from the first bytes of the file, never from its
 * name. Folders with personal documents get an .htaccess that denies
 * direct access: the browser only receives them through PHP, after
 * the endpoint checked who is asking (send()).
 */
class UploadService
{
    public const DOCUMENT_TYPES = ['pdf', 'jpg', 'png'];
    public const PHOTO_TYPES = ['jpg', 'png', 'webp'];

    public const MAX_DOCUMENT_BYTES = 5 * 1024 * 1024;   // 5 MB
    public const MAX_PHOTO_BYTES = 2 * 1024 * 1024;      // 2 MB

    private const MIME = [
        'pdf'  => 'application/pdf',
        'jpg'  => 'image/jpeg',
        'png'  => 'image/png',
        'webp' => 'image/webp',
    ];

    /**
     * Checks one entry of $_FILES and moves it to uploads/<folder>/.
     *
     * @param array|null $file    $_FILES['…']
     * @param string     $folder  e.g. 'courier-documents'
     * @param string[]   $types   allowed types (keys of MIME)
     * @param bool       $private true: deny direct access to the folder
     * @return string path relative to public_html, e.g. uploads/photos/u7_3f9a….jpg
     * @throws UploadException when the file is missing, too big or of another type
     */
    public static function store(?array $file, string $folder, array $types, int $maxBytes,
                                 string $prefix, bool $private = false): string
    {
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($file === null || $error === UPLOAD_ERR_NO_FILE) {
            throw new UploadException('Upload a file before submitting.');
        }
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE || ($file['size'] ?? 0) > $maxBytes) {
            throw new UploadException('The file is too big (maximum ' . round($maxBytes / 1048576) . ' MB).');
        }
        if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            throw new UploadException('The file could not be uploaded. Try again.');
        }

        $type = self::detectType($file['tmp_name']);
        if ($type === null || !in_array($type, $types, true)) {
            throw new UploadException('Use a ' . self::typesText($types) . ' file.');
        }

        $dir = self::root() . '/uploads/' . $folder;
        self::prepareFolder($dir, $private);

        $name = $prefix . '_' . bin2hex(random_bytes(8)) . '.' . $type;
        if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) {
            throw new RuntimeException('Could not save the uploaded file in ' . $dir . '.');
        }
        return 'uploads/' . $folder . '/' . $name;
    }

    /** Deletes a file saved by store() (e.g. when the database insert failed). */
    public static function delete(?string $relative): void
    {
        if ($relative === null || strpos($relative, 'uploads/') !== 0) {
            return;   // only files that came from an upload
        }
        $path = self::safePath($relative);
        if ($path !== null) {
            @unlink($path);
        }
    }

    /**
     * Sends a file to the browser and stops. Only paths inside
     * public_html are accepted (no "../" tricks).
     */
    public static function send(string $relative, string $downloadName): void
    {
        $path = self::safePath($relative);
        if ($path === null) {
            Response::error('The file is not on the server any more.', 404);
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $ext = $ext === 'jpeg' ? 'jpg' : $ext;
        $mime = self::MIME[$ext] ?? 'application/octet-stream';
        $safeName = preg_replace('/[^A-Za-z0-9._-]+/', '_', $downloadName) . '.' . ($ext ?: 'bin');

        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: inline; filename="' . $safeName . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        readfile($path);
        exit;
    }

    /* =================== helpers =================== */

    /** public_html/ */
    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /** Absolute path of a file inside public_html, or null. */
    private static function safePath(string $relative): ?string
    {
        $root = realpath(self::root());
        $path = realpath(self::root() . '/' . ltrim($relative, '/\\'));
        if ($root === false || $path === false || !is_file($path)
            || strpos($path, $root . DIRECTORY_SEPARATOR) !== 0) {
            return null;
        }
        return $path;
    }

    /** The real type, from the first bytes ("magic numbers") of the file. */
    private static function detectType(string $tmp): ?string
    {
        $head = (string) @file_get_contents($tmp, false, null, 0, 12);
        if (strncmp($head, '%PDF-', 5) === 0) {
            return 'pdf';
        }
        if (strncmp($head, "\xFF\xD8\xFF", 3) === 0) {
            return 'jpg';
        }
        if (strncmp($head, "\x89PNG\r\n\x1A\n", 8) === 0) {
            return 'png';
        }
        if (strncmp($head, 'RIFF', 4) === 0 && substr($head, 8, 4) === 'WEBP') {
            return 'webp';
        }
        return null;
    }

    private static function prepareFolder(string $dir, bool $private): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not create the folder ' . $dir . '.');
        }
        if ($private && !is_file($dir . '/.htaccess')) {
            file_put_contents($dir . '/.htaccess',
                "# Personal documents: only sent through PHP, after checking who asks.\nRequire all denied\n");
        }
    }

    private static function typesText(array $types): string
    {
        $names = array_map('strtoupper', $types);
        $last = array_pop($names);
        return $names ? implode(', ', $names) . ' or ' . $last : $last;
    }
}
