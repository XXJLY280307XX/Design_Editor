<?php
declare(strict_types=1);

final class Storage {
    const TYPES = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];

    /** Validates the real file content (not the client MIME) and stores it under uploads/<uid>/. */
    public static function saveUpload(int $uid, array $f): string {
        if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new HttpError(400, ($f['error'] ?? 0) === UPLOAD_ERR_INI_SIZE ? 'File is larger than 30 MB' : 'Upload failed');
        }
        if ($f['size'] > MAX_UPLOAD_BYTES) { throw new HttpError(400, 'File is larger than 30 MB'); }
        $info = @getimagesize($f['tmp_name']);
        if (!$info || !isset(self::TYPES[$info[2]])) { throw new HttpError(400, 'Only JPG, PNG and WEBP images are supported'); }
        if ($info[0] * $info[1] > MAX_PIXELS) { throw new HttpError(400, 'Image is larger than 100 megapixels'); }
        $rel = "uploads/$uid/" . bin2hex(random_bytes(16)) . '.' . self::TYPES[$info[2]];
        $abs = storage_dir() . '/' . $rel;
        if (!is_dir(dirname($abs)) && !@mkdir(dirname($abs), 0775, true) && !is_dir(dirname($abs))) {
            throw new RuntimeException('Cannot create storage directory');
        }
        if (!move_uploaded_file($f['tmp_name'], $abs)) { throw new RuntimeException('Cannot store upload'); }
        return $rel;
    }

    private static function mac(string $rel, int $exp): string {
        return hash_hmac('sha256', "$rel.$exp", env('FILE_SIGNING_SECRET'));
    }

    public static function signedUrl(string $rel, int $ttl = 21600): string {
        $exp = time() + $ttl;
        $enc = implode('/', array_map('rawurlencode', explode('/', $rel)));
        return "files/$enc?exp=$exp&sig=" . self::mac($rel, $exp);   // relative to the api folder; the router prefixes it
    }

    public static function verify(string $rel, int $exp, string $sig): bool {
        return $exp >= time() && hash_equals(self::mac($rel, $exp), $sig);
    }

    /** Absolute path inside storage or null (blocks traversal and symlink escapes). */
    public static function resolve(string $rel): ?string {
        $root = realpath(storage_dir());
        $abs  = $root ? realpath($root . '/' . $rel) : false;
        return ($root && $abs && str_starts_with($abs, $root . DIRECTORY_SEPARATOR) && is_file($abs)) ? $abs : null;
    }
}
