<?php
declare(strict_types=1);

// One persistent private key, shared by all DMS mobile endpoints. No IIS environment setup.
function dmsMobileLogError(Throwable $error): void {
    // FastCGI can replace JSON responses when PHP writes to stderr.
    @error_log(date('c') . ' ' . $error->getMessage() . PHP_EOL, 3, __DIR__ . '/private/api-errors.log');
}

function dmsMobileSigningKey(): string {
    static $key = null;
    if ($key !== null) return $key;
    $directory = __DIR__ . '/private';
    $path = $directory . '/signing-key.php';
    if (!is_file($path)) {
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create the mobile private configuration directory.');
        }
        $lock = fopen($directory . '/setup.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock the mobile private configuration.');
        }
        try {
            if (!is_file($path)) {
                $value = base64_encode(random_bytes(48));
                $temporary = tempnam($directory, 'key-');
                if ($temporary === false) throw new RuntimeException('Cannot create the mobile signing key.');
                $contents = '<?php return ' . var_export($value, true) . ';' . PHP_EOL;
                if (file_put_contents($temporary, $contents) !== strlen($contents) || !rename($temporary, $path)) {
                    if (is_file($temporary)) unlink($temporary);
                    throw new RuntimeException('Cannot save the mobile signing key.');
                }
                chmod($path, 0600);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
    $value = require $path;
    if (!is_string($value) || strlen($value) < 32) {
        throw new RuntimeException('The mobile signing key file is invalid.');
    }
    $key = $value;
    return $key;
}
